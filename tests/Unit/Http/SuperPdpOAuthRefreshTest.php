<?php

use App\Http\Controllers\SuperPdpController;
use App\Models\SuperPdpConnection;
use App\Models\SupplierInvoice;
use App\Models\User;
use App\Services\SuperPdp\SandboxDatabaseIsolation;
use App\Services\SuperPdp\SandboxOAuthTokenRefresh;
use App\Services\SuperPdp\SandboxOAuthUnavailable;
use App\Services\SuperPdp\SuperPdpOAuthService;
use Illuminate\Database\ConnectionResolver;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\SQLiteConnection;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

uses(TestCase::class);

beforeEach(function () {
    $this->freezeTime();
    $this->withoutVite();
    $this->resolver = Model::getConnectionResolver();
    $pdo = new PDO('sqlite::memory:');
    $pdo->sqliteCreateFunction('DATABASE', static fn () => SandboxDatabaseIsolation::DATABASE);
    $this->oauthLocks = [];
    $pdo->sqliteCreateFunction('GET_LOCK', fn ($name, $timeout) => $this->oauthLocks[$name] = 1);
    $pdo->sqliteCreateFunction('IS_USED_LOCK', fn ($name) => $this->oauthLocks[$name] ?? null);
    $pdo->sqliteCreateFunction('RELEASE_LOCK', function ($name) {
        unset($this->oauthLocks[$name]);

        return 1;
    });
    $this->memory = new SQLiteConnection($pdo, ':memory:', '', ['name' => SandboxDatabaseIsolation::CONNECTION]);
    $resolver = new ConnectionResolver([SandboxDatabaseIsolation::CONNECTION => $this->memory]);
    $resolver->setDefaultConnection(SandboxDatabaseIsolation::CONNECTION);
    Model::setConnectionResolver($resolver);
    DB::shouldReceive('connection')->with(SandboxDatabaseIsolation::CONNECTION)->andReturn($this->memory);

    $this->app->instance('env', 'sandbox');
    config([
        'app.env' => 'sandbox',
        'database.default' => SandboxDatabaseIsolation::CONNECTION,
        'database.connections' => [SandboxDatabaseIsolation::CONNECTION => ['driver' => 'mysql', 'database' => SandboxDatabaseIsolation::DATABASE]],
        'services.superpdp.environment' => 'sandbox',
        'services.superpdp.api_url' => 'https://api.superpdp.tech/v1.beta',
        'services.superpdp.token_url' => 'https://api.superpdp.tech/oauth2/token',
        'services.superpdp.client_id' => 'sandbox-test-client',
        'services.superpdp.client_secret' => 'sandbox-test-client-secret',
        'services.superpdp.sandbox_identity' => ['company_id' => 3, 'number_scheme' => 'sandbox', 'number' => '000000002'],
    ]);
    $this->memory->statement('CREATE TABLE companies (id INTEGER PRIMARY KEY, user_id INTEGER, company_name TEXT, siret TEXT)');
    $this->memory->statement('CREATE TABLE superpdp_connections (
        id INTEGER PRIMARY KEY, company_id INTEGER, environment TEXT, oauth_client_id TEXT, api_url TEXT,
        superpdp_company_id INTEGER, directory_identifier TEXT, access_token TEXT, refresh_token TEXT,
        access_token_expires_at TEXT, status TEXT, reception_enabled INTEGER, last_invoice_id INTEGER,
        last_event_id INTEGER, last_sync_at TEXT, created_at TEXT, updated_at TEXT
    )');
    $this->memory->statement('CREATE TABLE supplier_invoices (id INTEGER PRIMARY KEY, company_id INTEGER)');
    $this->memory->statement('CREATE TABLE invoices (id INTEGER PRIMARY KEY, user_id INTEGER)');
    $this->memory->table('supplier_invoices')->insert(['id' => 7, 'company_id' => 3]);
    $this->memory->table('invoices')->insert(['id' => 8, 'user_id' => 3]);
    foreach ([1 => [3, 'Burger Queen', 18172, '000000002'], 2 => [4, 'Tricatel', 18171, '000000001']] as $id => [$owner, $name, $provider, $number]) {
        $this->memory->table('companies')->insert(['id' => $owner, 'user_id' => $owner, 'company_name' => $name]);
        $connection = (new SuperPdpConnection)->forceFill([
            'id' => $id, 'company_id' => $owner, 'environment' => 'sandbox',
            'oauth_client_id' => 'sandbox-test-client', 'api_url' => 'https://api.superpdp.tech/v1.beta',
            'superpdp_company_id' => $provider, 'directory_identifier' => $number,
            'access_token' => "old-access-$id", 'refresh_token' => "old-refresh-$id",
            'access_token_expires_at' => now()->subMinute(), 'status' => 'connected',
            'reception_enabled' => true, 'last_invoice_id' => 70, 'last_event_id' => 30,
            'last_sync_at' => now()->subHour(),
        ]);
        $this->memory->table('superpdp_connections')->insert($connection->getAttributes());
    }

    $this->signIn = function (int $id) {
        $user = (new User)->forceFill(['id' => $id, 'email' => 'owner@example.invalid']);
        $user->exists = true;
        $this->actingAs($user);
    };
    ($this->signIn)(3);

    $this->app->bind(ValidateCsrfToken::class, fn ($app) => new class($app, $app['encrypter']) extends ValidateCsrfToken
    {
        protected function runningUnitTests()
        {
            return false;
        }
    });
    $this->csrf = str_repeat('a', 40);
    $this->withSession(['_token' => $this->csrf]);
    $this->submit = fn (array $data = []) => $this->post(route('electronic-invoicing.refresh'), $data + ['_token' => $this->csrf]);
    Http::preventStrayRequests();
});

afterEach(function () {
    Model::setConnectionResolver($this->resolver);
});

it('requires an authenticated POST with a valid CSRF token', function () {
    $url = route('electronic-invoicing.refresh');
    $this->get($url)->assertStatus(405);
    $this->post($url)->assertStatus(419);
    $this->post($url, ['_token' => 'wrong'])->assertStatus(419);
    auth()->logout();
    ($this->submit)()->assertRedirect(route('login'));
    Http::assertNothingSent();
});

it('does not expose renewal outside the isolated sandbox', function (string $change) {
    match ($change) {
        'app' => $this->app->instance('env', 'production'),
        'provider' => config(['services.superpdp.environment' => 'production']),
        'database' => config(['database.default' => 'main']),
        'origin' => config(['services.superpdp.token_url' => 'https://other.invalid/oauth2/token']),
    };

    ($this->submit)()->assertNotFound();
    $this->get(route('electronic-invoicing.index'))->assertOk()
        ->assertDontSee('Renouveler la connexion')->assertDontSee('Connexion active');
    Http::assertNothingSent();
})->with(['app', 'provider', 'database', 'origin']);

it('refuses an unauthorized binding without attempting OAuth', function (string $change) {
    $connections = $this->memory->table('superpdp_connections');
    match ($change) {
        'actor' => ($this->signIn)(5),
        'owner' => $this->memory->table('companies')->where('id', 3)->update(['user_id' => 5]),
        'company' => $connections->where('id', 1)->update(['company_id' => 4]),
        'client' => $connections->where('id', 1)->update(['oauth_client_id' => 'other-client']),
        'identity' => $connections->where('id', 1)->update(['directory_identifier' => '000000001']),
        'ambiguous' => $connections->insert(['id' => 9, 'company_id' => 3]),
    };
    $before = $this->memory->table('superpdp_connections')->get()->toArray();
    ($this->submit)()->assertStatus(303)->assertSessionHas('error');
    expect($this->memory->table('superpdp_connections')->get()->toArray())->toEqual($before);
    Http::assertNothingSent();
})->with(['actor', 'owner', 'company', 'client', 'identity', 'ambiguous']);

it('rotates only the owned connection and leaves invoices and reception cursors alone', function (int $id, int $owner, int $provider, string $number, int $minutes) {
    ($this->signIn)($owner);
    $connection = SuperPdpConnection::findOrFail($id);
    $connection->update(['access_token_expires_at' => now()->addMinutes($minutes)]);
    $otherBefore = SuperPdpConnection::findOrFail(3 - $id)->getAttributes();
    $invoicesBefore = $this->memory->table('invoices')->get()->toArray();
    $receivedBefore = $this->memory->table('supplier_invoices')->get()->toArray();
    Http::fake([
        'https://api.superpdp.tech/oauth2/token' => Http::response([
            'access_token' => 'new-access', 'refresh_token' => 'new-refresh', 'expires_in' => 1800, 'company_id' => $provider,
        ]),
        'https://api.superpdp.tech/v1.beta/companies/me' => Http::response([
            'id' => $provider, 'number_scheme' => 'sandbox', 'number' => $number, 'country' => 'FR', 'env' => 'sandbox',
        ]),
    ]);

    $this->get(route('electronic-invoicing.index'))->assertOk()
        ->assertSee('Renouveler la connexion')->assertSee('name="_token"', false)
        ->assertDontSee('name="connection_id"', false)->assertDontSee('Connexion active');
    Http::assertNothingSent();
    $this->memory->enableQueryLog();
    ($this->submit)(['connection_id' => 3 - $id, 'company_id' => 7 - $owner])
        ->assertStatus(303)->assertRedirect(route('electronic-invoicing.index'))
        ->assertSessionHas('success', 'Votre connexion SUPER PDP a été renouvelée.');

    foreach ($this->memory->getQueryLog() as $query) {
        expect($query['query'])->not->toMatch('/\b(?:invoices|supplier_invoices|electronic_invoices)\b/i');
    }
    $after = $connection->fresh();
    expect($after->access_token)->toBe('new-access')
        ->and($after->refresh_token)->toBe('new-refresh')
        ->and($after->getRawOriginal('refresh_token'))->not->toBe('new-refresh')
        ->and($after->getRawOriginal('last_sync_at'))->toBe($connection->getRawOriginal('last_sync_at'))
        ->and($after->last_invoice_id)->toBe(70)
        ->and($after->last_event_id)->toBe(30)
        ->and(SuperPdpConnection::findOrFail(3 - $id)->getAttributes())->toBe($otherBefore)
        ->and($this->memory->table('invoices')->get()->toArray())->toEqual($invoicesBefore)
        ->and($this->memory->table('supplier_invoices')->get()->toArray())->toEqual($receivedBefore);
    Http::assertSentCount(2);
    Http::assertSent(fn ($request) => $request->method() === 'POST'
        && $request->url() === 'https://api.superpdp.tech/oauth2/token'
        && $request['grant_type'] === 'refresh_token' && $request['refresh_token'] === "old-refresh-$id");
    Http::assertSent(fn ($request) => $request->method() === 'GET'
        && $request->url() === 'https://api.superpdp.tech/v1.beta/companies/me');
    ($this->signIn)($owner);
    $this->get(route('electronic-invoicing.index'))->assertSee('Connexion active')
        ->assertDontSee('Renouveler la connexion')->assertDontSee('new-access')->assertDontSee('new-refresh');
})->with([
    'Burger Queen expired' => [1, 3, 18172, '000000002', -1],
    'Tricatel at five minutes' => [2, 4, 18171, '000000001', 5],
]);

it('keeps usable tokens without HTTP and limits requests per account', function () {
    SuperPdpConnection::findOrFail(1)->update(['access_token_expires_at' => now()->addMinutes(6)]);
    $this->get(route('electronic-invoicing.index'))->assertSee('Connexion active')->assertDontSee('Renouveler la connexion');
    for ($attempt = 0; $attempt < 3; $attempt++) {
        ($this->submit)()->assertStatus(303)->assertSessionHas('success', 'Votre connexion SUPER PDP est déjà active.');
    }
    ($this->submit)()->assertStatus(429)->assertHeader('Retry-After');
    ($this->signIn)(4);
    SuperPdpConnection::findOrFail(2)->update(['access_token_expires_at' => now()->addMinutes(6)]);
    ($this->submit)()->assertStatus(303)->assertSessionHas('success');
    Http::assertNothingSent();
});

it('requests fresh consent after an OAuth failure without exposing provider details or replaying the token', function (int $status) {
    Http::fake(['https://api.superpdp.tech/oauth2/token' => Http::response([
        'error' => 'invalid_grant', 'error_description' => 'private provider detail',
    ], $status)]);
    $connection = SuperPdpConnection::findOrFail(1);
    ($this->submit)()->assertStatus(303)->assertSessionHas('error',
        'Le renouvellement SUPER PDP a échoué. Reconnectez votre entreprise pour autoriser de nouveau SimpleDevis.');
    $after = $connection->fresh();
    expect($after->status)->toBe('error')
        ->and($after->getRawOriginal('refresh_token'))->toBe($connection->getRawOriginal('refresh_token'));
    $this->get(route('electronic-invoicing.index'))->assertSee('Reconnecter SUPER PDP')
        ->assertDontSee('Renouveler la connexion')->assertDontSee('private provider detail')->assertDontSee('old-refresh-1');
    ($this->submit)()->assertStatus(303)->assertSessionHas('error');
    Http::assertSentCount(1);
})->with([400, 500]);

it('offers fresh consent for a disconnected connection or a missing renewal token', function (array $changes) {
    SuperPdpConnection::findOrFail(1)->update($changes);
    $this->get(route('electronic-invoicing.index'))->assertSee('Reconnecter SUPER PDP')
        ->assertDontSee('Renouveler la connexion')->assertDontSee('Connexion active');
    Http::assertNothingSent();
})->with([[['status' => 'disconnected']], [['refresh_token' => null]]]);

it('allows only an opted-in action to renew while consultations stay read-only', function () {
    $access = app(SandboxOAuthTokenRefresh::class);
    $before = SuperPdpConnection::findOrFail(1)->getAttributes();
    expect(config('superpdp_sandbox.oauth_auto_refresh_enabled'))->toBeFalse();
    expect(fn () => $access->accessForAuthorizedAction(auth()->user()))->toThrow(RuntimeException::class);
    config(['superpdp_sandbox.oauth_auto_refresh_enabled' => true]);
    $this->get(route('electronic-invoicing.index'))->assertOk()->assertSee('Renouveler la connexion');
    expect(SuperPdpConnection::findOrFail(1)->getAttributes())->toBe($before);
    Http::assertNothingSent();

    SuperPdpConnection::findOrFail(1)->update(['access_token_expires_at' => now()->addMinutes(6)]);
    expect($access->accessForAuthorizedAction(auth()->user())->access_token)->toBe('old-access-1');
    Http::assertNothingSent();
});

it('uses the same committed claim for automatic and manual renewal', function (array $changes) {
    config(['superpdp_sandbox.oauth_auto_refresh_enabled' => true]);
    $access = app(SandboxOAuthTokenRefresh::class);
    $connection = SuperPdpConnection::findOrFail(1);
    $connection->update($changes);
    $actor = auth()->user();
    $competitor = null;
    Http::fake([
        'https://api.superpdp.tech/oauth2/token' => function () use ($access, $actor, $connection, &$competitor) {
            expect($this->memory->transactionLevel())->toBe(0)
                ->and($connection->fresh()->status)->toBe('error');
            try {
                $access->runForWeb($actor);
            } catch (RuntimeException $exception) {
                $competitor = $exception;
            }

            return Http::response(['access_token' => 'rotated-access', 'refresh_token' => 'rotated-refresh', 'expires_in' => 1800]);
        },
        'https://api.superpdp.tech/v1.beta/companies/me' => Http::response([
            'id' => 18172, 'number_scheme' => 'sandbox', 'number' => '000000002', 'country' => 'FR', 'env' => 'sandbox',
        ]),
    ]);

    expect($access->accessForAuthorizedAction($actor)->access_token)->toBe('rotated-access')
        ->and($competitor)->toBeInstanceOf(RuntimeException::class)
        ->and(app(SuperPdpOAuthService::class)->refreshAccessToken($connection)->refresh_token)->toBe('rotated-refresh')
        ->and($access->runForWeb($actor)['status'])->toBe('already_valid');
    Http::assertSentCount(2);
})->with([
    'missing access token' => [fn () => ['access_token' => null, 'access_token_expires_at' => now()->addHour()]],
    'expired access token' => [[]],
    'within the renewal margin' => [fn () => ['access_token_expires_at' => now()->addMinutes(4)]],
]);

it('blocks the old refresh token after a transport timeout without exposing its details', function () {
    $calls = 0;
    Http::fake([
        'https://api.superpdp.tech/oauth2/token' => static function () use (&$calls) {
            $calls++;
            throw new ConnectionException('timeout with private provider detail');
        },
    ]);
    $connection = SuperPdpConnection::findOrFail(1);
    $oauth = app(SuperPdpOAuthService::class);
    expect(fn () => $oauth->refreshAccessToken($connection))->toThrow(RuntimeException::class, SandboxOAuthUnavailable::RECONNECT);
    expect($connection->fresh()->status)->toBe('error');
    expect(fn () => $oauth->refreshAccessToken($connection))->toThrow(RuntimeException::class);
    expect($calls)->toBe(1);
});

it('retains the claim if persisting a successful remote rotation fails', function () {
    $this->memory->unprepared("CREATE TRIGGER fail_rotation BEFORE UPDATE ON superpdp_connections
        WHEN OLD.status = 'error' AND NEW.status = 'connected'
        BEGIN SELECT RAISE(ABORT, 'SQL persistence interrupted'); END");
    Http::fake([
        'https://api.superpdp.tech/oauth2/token' => Http::response([
            'access_token' => 'remote-access', 'refresh_token' => 'remote-refresh', 'expires_in' => 1800,
        ]),
        'https://api.superpdp.tech/v1.beta/companies/me' => Http::response([
            'id' => 18172, 'number_scheme' => 'sandbox', 'number' => '000000002', 'country' => 'FR', 'env' => 'sandbox',
        ]),
    ]);
    $connection = SuperPdpConnection::findOrFail(1);
    $oauth = app(SuperPdpOAuthService::class);
    expect(fn () => $oauth->refreshAccessToken($connection))->toThrow(RuntimeException::class);
    $this->memory->unprepared('DROP TRIGGER fail_rotation');
    expect($connection->fresh()->status)->toBe('error')
        ->and($connection->fresh()->getRawOriginal('refresh_token'))->toBe($connection->getRawOriginal('refresh_token'));
    expect(fn () => (new SuperPdpOAuthService)->refreshAccessToken($connection))->toThrow(RuntimeException::class);
    Http::assertSentCount(2);
});

it('never starts a remote rotation inside a caller transaction', function () {
    $connection = SuperPdpConnection::findOrFail(1);
    $this->memory->transaction(function () use ($connection) {
        expect(fn () => app(SuperPdpOAuthService::class)->refreshAccessToken($connection))->toThrow(RuntimeException::class);
        expect($connection->fresh()->status)->toBe('connected');
    });
    Http::assertNothingSent();
});

it('cannot overwrite a concurrent disconnection', function () {
    Http::fake([
        'https://api.superpdp.tech/oauth2/token' => function () {
            app(SuperPdpController::class)->disconnect();

            return Http::response(['access_token' => 'rotated-access', 'refresh_token' => 'rotated-refresh', 'expires_in' => 1800]);
        },
        'https://api.superpdp.tech/v1.beta/companies/me' => Http::response([
            'id' => 18172, 'number_scheme' => 'sandbox', 'number' => '000000002', 'country' => 'FR', 'env' => 'sandbox',
        ]),
    ]);
    $connection = SuperPdpConnection::findOrFail(1);
    expect(fn () => app(SuperPdpOAuthService::class)->refreshAccessToken($connection))->toThrow(RuntimeException::class);
    expect($connection->fresh()->status)->toBe('disconnected')
        ->and($connection->fresh()->access_token)->toBeNull()
        ->and($connection->fresh()->refresh_token)->toBeNull();
    Http::assertSentCount(2);
});

it('cannot overwrite credentials written by an overlapping consent callback', function (bool $newClaim) {
    config([
        'services.superpdp.authorize_url' => 'https://api.superpdp.tech/oauth2/authorize',
        'services.superpdp.redirect_uri' => 'http://127.0.0.1:8000/facturation-electronique/callback',
    ]);
    $connection = SuperPdpConnection::findOrFail(1);
    $oauth = app(SuperPdpOAuthService::class);
    $oauth->getAuthorizationUrl($connection->company, 'owner@example.invalid');
    $state = session('superpdp_oauth.state');
    Http::fake([
        'https://api.superpdp.tech/oauth2/token' => function ($request) use ($oauth, $state, $newClaim) {
            if ($request['grant_type'] === 'authorization_code') {
                return Http::response(['access_token' => $newClaim ? 'old-access-1' : 'consent-access',
                    'refresh_token' => 'old-refresh-1', 'expires_in' => 1800]);
            }
            $reconnected = $oauth->exchangeAuthorizationCode('simulated-code', $state);
            if ($newClaim) {
                // The new generation could have its own pending or interrupted rotation.
                $reconnected->update(['status' => 'error']);
            }

            return Http::response(['access_token' => 'stale-access', 'refresh_token' => 'stale-refresh', 'expires_in' => 1800]);
        },
        'https://api.superpdp.tech/v1.beta/companies/me' => Http::response([
            'id' => 18172, 'number_scheme' => 'sandbox', 'number' => '000000002', 'country' => 'FR', 'env' => 'sandbox',
        ]),
    ]);

    expect(fn () => $oauth->refreshAccessToken($connection))->toThrow(RuntimeException::class);
    $current = $connection->fresh();
    expect($current->status)->toBe($newClaim ? 'error' : 'connected')
        ->and($current->access_token)->toBe($newClaim ? 'old-access-1' : 'consent-access')
        ->and($current->refresh_token)->toBe('old-refresh-1')
        ->and($current->getRawOriginal('refresh_token'))->not->toBe($connection->getRawOriginal('refresh_token'));
})->with([false, true]);

it('refuses automatic renewal across owners or outside the sandbox OAuth context', function (string $scope) {
    config(['superpdp_sandbox.oauth_auto_refresh_enabled' => true]);
    $actor = auth()->user();
    match ($scope) {
        'other owner' => ($this->signIn)(4),
        'other environment' => config(['services.superpdp.environment' => 'production']),
        'other endpoint' => config(['services.superpdp.token_url' => 'https://provider.invalid/oauth2/token']),
    };
    $before = $this->memory->table('superpdp_connections')->get()->toArray();
    expect(fn () => app(SandboxOAuthTokenRefresh::class)->accessForAuthorizedAction($actor))->toThrow(RuntimeException::class);
    expect($this->memory->table('superpdp_connections')->get()->toArray())->toEqual($before);
    Http::assertNothingSent();
})->with(['other owner', 'other environment', 'other endpoint']);

function prepareSandboxPurchases($test): void
{
    $test->memory->statement('DROP TABLE supplier_invoices');
    Schema::swap($test->memory->getSchemaBuilder());
    foreach ([
        '2026_07_13_122926_create_supplier_invoices_table',
        '2026_07_13_122933_create_supplier_invoice_items_table',
        '2026_07_13_122956_create_electronic_invoice_events_table',
        '2026_07_15_135422_add_superpdp_details_to_supplier_invoices_table',
    ] as $migration) {
        (require database_path('migrations/'.$migration.'.php'))->up();
    }
}

function sandboxPurchasePage(array $ids, bool $hasAfter = false): array
{
    return ['data' => array_map(fn ($id) => ['id' => $id], $ids), 'has_after' => $hasAfter];
}

function sandboxPurchaseDetail(int $id, int $company = 18172, ?int $eventId = null): array
{
    return ['id' => $id, 'company_id' => $company, 'direction' => 'in', 'en_invoice' => ['number' => "TEST-$id"],
        'events' => [['id' => $eventId ?? $id + 1000, 'status_code' => 'fr:202']]];
}

function sandboxPurchasesFake(Closure $read, ?Closure $exchange = null): void
{
    Http::fake(function ($request) use ($read, $exchange) {
        expect(parse_url($request->url(), PHP_URL_HOST))->toBe('api.superpdp.tech');
        $path = parse_url($request->url(), PHP_URL_PATH);
        if ($path === '/oauth2/token' && $request->method() === 'POST') {
            expect($request['grant_type'])->toBe('refresh_token');
            $id = $request['refresh_token'] === 'old-refresh-2' ? 2 : 1;

            return $exchange ? $exchange($request) : Http::response([
                'access_token' => "rotated-access-$id", 'refresh_token' => "rotated-refresh-$id", 'expires_in' => 1800,
            ]);
        }
        expect($request->method())->toBe('GET');
        if ($path === '/v1.beta/companies/me') {
            $tricatel = $request->hasHeader('Authorization', 'Bearer rotated-access-2');

            return Http::response(['id' => $tricatel ? 18171 : 18172, 'number_scheme' => 'sandbox',
                'number' => $tricatel ? '000000001' : '000000002', 'country' => 'FR', 'env' => 'sandbox']);
        }

        return $read($request, $path);
    });
}

it('synchronizes sandbox purchases with a valid token without OAuth', function () {
    $connection = SuperPdpConnection::findOrFail(1);
    $connection->update(['access_token_expires_at' => now()->addHour()]);
    sandboxPurchasesFake(function ($request, $path) {
        expect($path)->toBe('/v1.beta/invoices');
        expect($request->hasHeader('Authorization', 'Bearer old-access-1'))->toBeTrue();

        return Http::response(sandboxPurchasePage([]));
    });
    $this->post(route('electronic-invoicing.sync'), ['_token' => $this->csrf])
        ->assertRedirect(route('supplier-invoices.index'))->assertSessionHas('success');
    Http::assertSentCount(1);
});

it('requires a manual renewal while automatic renewal is disabled', function () {
    $before = SuperPdpConnection::findOrFail(1)->getAttributes();
    $this->post(route('electronic-invoicing.sync'), ['_token' => $this->csrf])
        ->assertSessionHas('error', SandboxOAuthUnavailable::RENEW);
    expect(SuperPdpConnection::findOrFail(1)->getAttributes())->toBe($before);
    Http::assertNothingSent();
});

it('renews expired sandbox purchases and permits a scheduled renewal with no access token', function (bool $scheduled) {
    config(['superpdp_sandbox.oauth_auto_refresh_enabled' => true]);
    SuperPdpConnection::findOrFail(2)->update(['reception_enabled' => false]);
    if ($scheduled) {
        auth()->forgetUser();
        SuperPdpConnection::findOrFail(1)->update(['access_token' => null]);
    }
    sandboxPurchasesFake(function ($request) {
        expect($request->hasHeader('Authorization', 'Bearer rotated-access-1'))->toBeTrue();

        return Http::response(sandboxPurchasePage([]));
    });
    if ($scheduled) {
        $this->artisan('superpdp:sync-invoices')->assertExitCode(0);
    } else {
        $this->post(route('electronic-invoicing.sync'), ['_token' => $this->csrf])->assertSessionHas('success');
    }
    expect(SuperPdpConnection::findOrFail(1)->refresh_token)->toBe('rotated-refresh-1')
        ->and(SuperPdpConnection::findOrFail(2)->refresh_token)->toBe('old-refresh-2');
    Http::assertSentCount(3);
})->with([false, true]);

it('keeps the sandbox cursor and asks for new consent after a refused or uncertain exchange', function (bool $timeout) {
    config(['superpdp_sandbox.oauth_auto_refresh_enabled' => true]);
    $lastSync = SuperPdpConnection::findOrFail(1)->getRawOriginal('last_sync_at');
    $calls = 0;
    sandboxPurchasesFake(fn () => $this->fail('Unexpected read'), function () use (&$calls, $timeout) {
        $calls++;
        if ($timeout) {
            throw new ConnectionException('PRIVATE-OAUTH-DETAIL');
        }

        return Http::response(['error' => 'invalid_grant', 'error_description' => 'PRIVATE-OAUTH-DETAIL'], 400);
    });
    for ($i = 0; $i < 2; $i++) {
        $this->post(route('electronic-invoicing.sync'), ['_token' => $this->csrf])
            ->assertSessionHas('error', SandboxOAuthUnavailable::RECONNECT);
    }
    $connection = SuperPdpConnection::findOrFail(1);
    expect($calls)->toBe(1)->and($connection->status)->toBe('error')
        ->and($connection->last_invoice_id)->toBe(70)->and($connection->last_event_id)->toBe(30)
        ->and($connection->getRawOriginal('last_sync_at'))->toBe($lastSync);
})->with([false, true]);

it('retries a sandbox purchase read at most once on an explicit invalid token response', function (bool $again) {
    config(['superpdp_sandbox.oauth_auto_refresh_enabled' => true]);
    SuperPdpConnection::findOrFail(1)->update(['access_token_expires_at' => now()->addHour()]);
    $attempts = 0;
    sandboxPurchasesFake(function ($request) use (&$attempts, $again) {
        $attempts++;
        if ($attempts === 1) {
            expect($request->hasHeader('Authorization', 'Bearer old-access-1'))->toBeTrue();

            return Http::response([], 401, ['WWW-Authenticate' => 'Bearer realm="example", error="invalid_token"']);
        }
        expect($request->hasHeader('Authorization', 'Bearer rotated-access-1'))->toBeTrue();

        return $again ? Http::response(['error' => 'invalid_token'], 401) : Http::response(sandboxPurchasePage([]));
    });
    $response = $this->post(route('electronic-invoicing.sync'), ['_token' => $this->csrf]);
    if ($again) {
        $response->assertSessionHas('error', SandboxOAuthUnavailable::UNAVAILABLE);
    } else {
        $response->assertSessionHas('success');
    }
    expect($attempts)->toBe(2);
    Http::assertSentCount(4);
})->with([false, true]);

it('does not rotate an explicitly rejected token when the automatic option is off', function () {
    SuperPdpConnection::findOrFail(1)->update(['access_token_expires_at' => now()->addHour()]);
    sandboxPurchasesFake(fn () => Http::response(['error' => 'invalid_token'], 401));
    $this->post(route('electronic-invoicing.sync'), ['_token' => $this->csrf])
        ->assertSessionHas('error', SandboxOAuthUnavailable::RENEW);
    Http::assertSentCount(1);
});

it('does not renew on a generic 401 or any 403 even with sensitive provider details', function (int $status, string $error) {
    config(['superpdp_sandbox.oauth_auto_refresh_enabled' => true]);
    SuperPdpConnection::findOrFail(1)->update(['access_token_expires_at' => now()->addHour()]);
    sandboxPurchasesFake(fn () => Http::response(['error' => $error, 'error_description' => 'PRIVATE-API-DETAIL'], $status));
    $this->post(route('electronic-invoicing.sync'), ['_token' => $this->csrf])
        ->assertSessionHas('error', SandboxOAuthUnavailable::UNAVAILABLE);
    Http::assertSentCount(1);
})->with([[401, 'unauthorized'], [403, 'insufficient_scope'], [403, 'invalid_token']]);

it('shows a busy rotation in the sandbox and resumes without a duplicate exchange', function () {
    config(['superpdp_sandbox.oauth_auto_refresh_enabled' => true]);
    $connection = SuperPdpConnection::findOrFail(1);
    $connection->update(['status' => 'error']);
    $this->oauthLocks = ['simpledevis:sandbox:oauth:1' => 100];
    $this->get(route('electronic-invoicing.index'))->assertSee('Renouvellement en cours')->assertDontSee('Reconnecter SUPER PDP');
    $this->post(route('electronic-invoicing.sync'), ['_token' => $this->csrf])
        ->assertSessionHas('error', SandboxOAuthUnavailable::BUSY);
    Http::assertNothingSent();
    unset($this->oauthLocks['simpledevis:sandbox:oauth:1']);
    $connection->update(['status' => 'connected', 'access_token' => 'rotated-access-1',
        'refresh_token' => 'rotated-refresh-1', 'access_token_expires_at' => now()->addHour()]);
    sandboxPurchasesFake(fn () => Http::response(sandboxPurchasePage([])));
    $this->post(route('electronic-invoicing.sync'), ['_token' => $this->csrf])->assertSessionHas('success');
    Http::assertSentCount(1);
});

it('reuses a concurrently replaced OAuth token after a 401 without starting a second rotation', function () {
    config(['superpdp_sandbox.oauth_auto_refresh_enabled' => true]);
    $connection = SuperPdpConnection::findOrFail(1);
    $connection->update(['access_token_expires_at' => now()->addHour()]);
    sandboxPurchasesFake(function ($request) use ($connection) {
        if ($request->hasHeader('Authorization', 'Bearer old-access-1')) {
            $connection->update(['access_token' => 'rotated-access-1', 'refresh_token' => 'rotated-refresh-1']);

            return Http::response(['error' => 'invalid_token'], 401);
        }
        expect($request->hasHeader('Authorization', 'Bearer rotated-access-1'))->toBeTrue();

        return Http::response(sandboxPurchasePage([]));
    });
    $this->post(route('electronic-invoicing.sync'), ['_token' => $this->csrf])->assertSessionHas('success');
    Http::assertSentCount(2);
});

it('serializes overlapping scheduled and manual imports without replaying completed invoices or lowering the cursor', function () {
    prepareSandboxPurchases($this);
    SuperPdpConnection::findOrFail(1)->update(['access_token_expires_at' => now()->addHour()]);
    SuperPdpConnection::findOrFail(2)->update(['reception_enabled' => false]);
    $pending = true;
    sandboxPurchasesFake(function ($request, $path) use (&$pending) {
        if ($path === '/v1.beta/invoices') {
            return Http::response(sandboxPurchasePage($pending ? [501] : [501, 502]));
        }
        if ($pending) {
            $pending = false;
            expect(Artisan::call('superpdp:sync-invoices'))->toBe(0);
        }

        return Http::response(sandboxPurchaseDetail((int) basename($path)));
    });
    $this->post(route('electronic-invoicing.sync'), ['_token' => $this->csrf])->assertSessionHas('success');
    expect(SuperPdpConnection::findOrFail(1)->last_invoice_id)->toBe(502)
        ->and(SupplierInvoice::count())->toBe(2)
        ->and($this->memory->table('electronic_invoice_events')->count())->toBe(2);
    Http::assertSentCount(5);
});

it('lets the scheduled purchases job resume after a concurrent manual sync rotates the token', function () {
    config(['superpdp_sandbox.oauth_auto_refresh_enabled' => true]);
    SuperPdpConnection::findOrFail(2)->update(['reception_enabled' => false]);
    sandboxPurchasesFake(function ($request) {
        expect($request->hasHeader('Authorization', 'Bearer rotated-access-1'))->toBeTrue();

        return Http::response(sandboxPurchasePage([]));
    }, function () {
        expect(SuperPdpConnection::findOrFail(1)->status)->toBe('error')
            ->and(Artisan::call('superpdp:sync-invoices'))->toBe(0)
            ->and(Artisan::output())->toContain('Aucune connexion SUPER PDP active.');

        return Http::response(['access_token' => 'rotated-access-1', 'refresh_token' => 'rotated-refresh-1', 'expires_in' => 1800]);
    });
    $this->post(route('electronic-invoicing.sync'), ['_token' => $this->csrf])->assertSessionHas('success');
    $this->artisan('superpdp:sync-invoices')->assertExitCode(0);
    Http::assertSentCount(4);
});

it('retains prior imports and the original cursor on a failed page, and remains idempotent after a retry', function () {
    prepareSandboxPurchases($this);
    SuperPdpConnection::findOrFail(1)->update(['access_token_expires_at' => now()->addHour()]);
    $fail = true;
    sandboxPurchasesFake(function ($request, $path) use (&$fail) {
        return match ($path) {
            '/v1.beta/invoices' => Http::response(str_contains($request->url(), 'starting_after_id=501')
                ? sandboxPurchasePage([502]) : sandboxPurchasePage([501], true)),
            '/v1.beta/invoices/501' => Http::response(sandboxPurchaseDetail(501)),
            '/v1.beta/invoices/502' => $fail ? Http::response(['detail' => 'PRIVATE-API-DETAIL'], 503) : Http::response(sandboxPurchaseDetail(502)),
        };
    });
    $this->post(route('electronic-invoicing.sync'), ['_token' => $this->csrf])
        ->assertSessionHas('error', SandboxOAuthUnavailable::UNAVAILABLE);
    $alreadyImported = SupplierInvoice::sole()->id;
    expect(SuperPdpConnection::findOrFail(1)->last_invoice_id)->toBe(70);
    $fail = false;
    $this->post(route('electronic-invoicing.sync'), ['_token' => $this->csrf])->assertSessionHas('success');
    expect(SuperPdpConnection::findOrFail(1)->last_invoice_id)->toBe(502)
        ->and(SupplierInvoice::where('superpdp_invoice_id', 501)->sole()->id)->toBe($alreadyImported)
        ->and(SupplierInvoice::count())->toBe(2)
        ->and($this->memory->table('electronic_invoice_events')->count())->toBe(2);
    Http::assertSentCount(8);
});

it('keeps sandbox purchases and events with their company during scheduled rotations', function () {
    prepareSandboxPurchases($this);
    config(['superpdp_sandbox.oauth_auto_refresh_enabled' => true]);
    auth()->forgetUser();
    $collision = true;
    sandboxPurchasesFake(function ($request, $path) use (&$collision) {
        $tricatel = $request->hasHeader('Authorization', 'Bearer rotated-access-2');
        $id = $tricatel ? 602 : 601;
        if ($path === '/v1.beta/invoices') {
            $cursor = (int) substr(strrchr($request->url(), '='), 1);

            return Http::response(sandboxPurchasePage($cursor < $id ? [$id] : []));
        }

        return Http::response(sandboxPurchaseDetail($id, $tricatel ? 18171 : 18172, $collision ? 1601 : null));
    });
    $this->artisan('superpdp:sync-invoices')->expectsOutputToContain('1 facture(s), 1 échec(s).')->assertExitCode(1);
    expect(SupplierInvoice::sole()->company_id)->toBe(3)
        ->and(SuperPdpConnection::findOrFail(2)->last_invoice_id)->toBe(70);
    $collision = false;
    $this->artisan('superpdp:sync-invoices')->expectsOutputToContain('1 facture(s), 0 échec(s).')->assertExitCode(0);
    expect(SupplierInvoice::where('company_id', 3)->sole()->events()->sole()->superpdp_event_id)->toBe(1601)
        ->and(SupplierInvoice::where('company_id', 4)->sole()->events()->sole()->superpdp_event_id)->toBe(1602);
    Http::assertSentCount(11);
});
