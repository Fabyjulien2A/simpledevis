<?php

use App\Models\Company;
use App\Models\SuperPdpConnection;
use App\Models\User;
use App\Services\SuperPdp\Emission\SandboxEmissionAuthorization;
use App\Services\SuperPdp\SandboxDatabaseIsolation;
use App\Services\SuperPdp\SandboxOAuthUnavailable;
use App\Services\SuperPdp\SuperPdpOAuthService;
use Illuminate\Database\ConnectionResolver;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\SQLiteConnection;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

beforeEach(function () {
    $this->freezeTime();
    $sandbox = SandboxDatabaseIsolation::CONNECTION;
    $pdo = new PDO('sqlite::memory:');
    $pdo->sqliteCreateFunction('DATABASE', static fn () => SandboxDatabaseIsolation::DATABASE);
    $locks = [];
    $pdo->sqliteCreateFunction('GET_LOCK', static function (string $key, int $timeout) use (&$locks) {
        return isset($locks[$key]) ? 0 : ($locks[$key] = 1);
    });
    $pdo->sqliteCreateFunction('IS_USED_LOCK', static function (string $key) use (&$locks) {
        return $locks[$key] ?? null;
    });
    $pdo->sqliteCreateFunction('RELEASE_LOCK', static function (string $key) use (&$locks) {
        unset($locks[$key]);

        return 1;
    });
    // Eloquent writes only to this SQLite fixture. The sandbox name qualifies the
    // application scope, and the SQL functions simulate its advisory locks.
    $this->database = new SQLiteConnection($pdo, ':memory:', '', ['name' => $sandbox]);
    $this->database->statement('CREATE TABLE companies (
        id INTEGER PRIMARY KEY, user_id INTEGER, company_name TEXT, siret TEXT, created_at TEXT, updated_at TEXT
    )');
    $this->database->statement('CREATE TABLE superpdp_connections (
        id INTEGER PRIMARY KEY, company_id INTEGER NOT NULL UNIQUE, environment TEXT, oauth_client_id TEXT,
        api_url TEXT, superpdp_company_id INTEGER, directory_identifier TEXT, access_token TEXT,
        refresh_token TEXT, access_token_expires_at TEXT, status TEXT, reception_enabled INTEGER NOT NULL DEFAULT 0,
        last_invoice_id INTEGER NOT NULL DEFAULT 0, last_event_id INTEGER NOT NULL DEFAULT 0,
        last_sync_at TEXT, created_at TEXT, updated_at TEXT
    )');
    $this->originalResolver = Model::getConnectionResolver();
    $this->originalDatabaseConfig = config('database');
    $resolver = new ConnectionResolver([$sandbox => $this->database]);
    $resolver->setDefaultConnection($sandbox);
    Model::setConnectionResolver($resolver);

    $this->app->instance('env', 'sandbox');
    app('db')->extend('mysql', static fn () => throw new LogicException('MySQL forbidden in OAuth tests'));
    config([
        'app.env' => 'sandbox',
        'app.key' => 'base64:'.base64_encode(str_repeat('a', 32)),
        'database.default' => $sandbox,
        'database.connections' => [$sandbox => ['driver' => 'mysql', 'database' => SandboxDatabaseIsolation::DATABASE]],
        'services.superpdp.sandbox_identity' => ['company_id' => 3, 'number_scheme' => 'sandbox', 'number' => '000000002'],
        'services.superpdp.environment' => 'sandbox',
        'services.superpdp.client_id' => 'oauth-test-client',
        'services.superpdp.client_secret' => 'SECRET-NEVER-LOG',
        'services.superpdp.authorize_url' => 'https://superpdp.test/oauth2/authorize',
        'services.superpdp.token_url' => SandboxEmissionAuthorization::ORIGIN.'/oauth2/token',
        'services.superpdp.api_url' => SandboxEmissionAuthorization::API_URL,
        'services.superpdp.redirect_uri' => 'http://localhost/facturation-electronique/callback',
    ]);
    Http::preventStrayRequests();
    $this->owner = (new User)->forceFill(['id' => 3, 'email' => 'owner@example.invalid']);
    $this->other = (new User)->forceFill(['id' => 4, 'email' => 'other@example.invalid']);
    $this->company = Company::forceCreate(['id' => 3, 'user_id' => 3, 'company_name' => 'Burger Queen']);
    $this->actingAs($this->owner);
    $this->csrf = str_repeat('c', 40);
    $this->withSession(['_token' => $this->csrf]);
    $this->connect = fn () => $this->post(route('electronic-invoicing.connect'), ['_token' => $this->csrf]);
    $this->oauth = app(SuperPdpOAuthService::class);
    $this->tokens = ['access_token' => 'ACCESS-NEVER-LOG', 'refresh_token' => 'REFRESH-NEVER-LOG', 'expires_in' => 1800, 'token_type' => 'Bearer'];
    $this->remote = ['id' => 123, 'number_scheme' => 'sandbox', 'number' => '000000002', 'country' => 'FR', 'env' => 'sandbox'];
    $this->production = function () {
        $this->app->instance('env', 'testing');
        $this->company->update(['siret' => '73282932000074']);
        config(['app.env' => 'testing', 'services.superpdp.environment' => 'production']);
        $this->remote = ['env' => 'production', 'number_scheme' => 'fr_siren', 'number' => '732829320'] + $this->remote;
    };
    $this->begin = function () {
        $response = ($this->connect)()->assertStatus(303);
        parse_str(parse_url($response->headers->get('Location'), PHP_URL_QUERY), $query);
        $response->assertSessionHas('superpdp_oauth.state', $query['state'] ?? null);

        return $query;
    };
    $this->fake = function (?array $tokens = null, ?array $company = null) {
        Http::fake([
            config('services.superpdp.token_url') => Http::response($tokens ?? $this->tokens),
            config('services.superpdp.api_url').'/companies/me' => Http::response($company ?? $this->remote),
        ]);
    };
    $this->assertExchange = function (string $grant = 'authorization_code', bool $identity = true) {
        $requests = [
            fn ($request) => $request->method() === 'POST' && $request->url() === config('services.superpdp.token_url')
                && $request['grant_type'] === $grant,
        ];
        if ($identity) {
            $requests[] = fn ($request) => $request->method() === 'GET'
                && $request->url() === config('services.superpdp.api_url').'/companies/me'
                && $request->hasHeader('Authorization', 'Bearer '.$this->tokens['access_token']);
        }
        Http::assertSentInOrder($requests);
        Http::assertSentCount(count($requests));
    };
    $this->callback = fn (array $query) => $this->get(route('electronic-invoicing.callback', ['code' => 'CODE-NEVER-LOG', 'state' => $query['state']]));
    $this->connection = function (array $attributes = []) {
        return $this->company->superPdpConnection()->create($attributes + [
            'environment' => 'sandbox', 'oauth_client_id' => 'oauth-test-client', 'api_url' => SandboxEmissionAuthorization::API_URL,
            'directory_identifier' => '000000002',
            'superpdp_company_id' => 123, 'access_token' => 'OLD-ACCESS', 'refresh_token' => 'OLD-REFRESH',
            'access_token_expires_at' => now()->subMinute(), 'status' => 'connected', 'reception_enabled' => true,
            'last_invoice_id' => 55, 'last_event_id' => 66,
        ]);
    };
});

afterEach(function () {
    Model::setConnectionResolver($this->originalResolver);
    config(['database' => $this->originalDatabaseConfig]);
});

it('completes consent PKCE identity verification and encrypted persistence for the owner', function () {
    $query = ($this->begin)();
    expect($query)->not->toHaveKey('superpdp_send_and_receive')
        ->and($query['response_type'])->toBe('code')->and($query['scope'])->toBe('')
        ->and($query['superpdp_company_number'])->toBe('000000002')->and($query['superpdp_company_number_scheme'])->toBe('sandbox')
        ->and($query['code_challenge_method'])->toBe('S256');
    $pending = session('superpdp_oauth');
    expect($query['code_challenge'])->toBe(rtrim(strtr(base64_encode(hash('sha256', $pending['verifier'], true)), '+/', '-_'), '='));
    ($this->fake)();
    ($this->callback)($query)->assertSessionHas('success');
    $connection = SuperPdpConnection::sole();
    expect($connection->company_id)->toBe($this->company->id)->and($connection->superpdp_company_id)->toBe(123)
        ->and($connection->environment)->toBe('sandbox')->and($connection->oauth_client_id)->toBe('oauth-test-client')
        ->and($connection->directory_identifier)->toBe('000000002')
        ->and($connection->access_token)->toBe($this->tokens['access_token'])->and($connection->refresh_token)->toBe($this->tokens['refresh_token'])
        ->and($connection->getRawOriginal('access_token'))->not->toBe($this->tokens['access_token'])
        ->and($connection->getRawOriginal('refresh_token'))->not->toBe($this->tokens['refresh_token'])
        ->and($connection->toArray())->not->toHaveKeys(['access_token', 'refresh_token'])
        ->and($connection->reception_enabled)->toBeTrue()->and(session('superpdp_oauth'))->toBeNull();
    Http::assertSent(fn ($request) => $request->method() === 'POST' && $request['grant_type'] === 'authorization_code'
        && $request['code'] === 'CODE-NEVER-LOG' && $request['code_verifier'] === $pending['verifier']
        && $request['redirect_uri'] === config('services.superpdp.redirect_uri'));
    ($this->assertExchange)();
    ($this->callback)($query)->assertSessionHas('error', 'Session OAuth invalide ou expirée. Recommencez la connexion.');
    Http::assertSentCount(2);
});

it('rejects changed or expired local context before exchanging secrets', function (string $change) {
    if ($change === 'siren') {
        ($this->production)();
    }
    $query = ($this->begin)();
    match ($change) {
        'state' => $query['state'] = 'wrong',
        'expired' => session(['superpdp_oauth.created_at' => now()->subMinutes(11)->timestamp]),
        'future' => session(['superpdp_oauth.created_at' => now()->addMinute()->timestamp]),
        'user' => $this->actingAs($this->other),
        'owner' => $this->company->update(['user_id' => $this->other->id]),
        'siren' => $this->company->update(['siret' => '55210055400013']),
        'environment' => config(['services.superpdp.environment' => 'production']),
        'client' => config(['services.superpdp.client_id' => 'another-client']),
        'api' => config(['services.superpdp.api_url' => 'https://other.test/v1.beta']),
        'redirect' => config(['services.superpdp.redirect_uri' => 'http://localhost/other']),
    };
    $reason = match ($change) {
        'state', 'expired', 'future', 'user' => 'Session OAuth invalide ou expirée. Recommencez la connexion.',
        'owner' => 'Cette entreprise n’appartient pas à l’utilisateur connecté.',
        'siren' => 'L’entreprise a changé pendant la connexion OAuth.',
        'environment', 'client', 'api', 'redirect' => 'La configuration OAuth a changé. Recommencez la connexion.',
    };
    ($this->callback)($query)->assertSessionHas('error', $reason);
    expect(SuperPdpConnection::count())->toBe(0)->and(session('superpdp_oauth'))->toBeNull();
    Http::assertNothingSent();
})->with(['state', 'expired', 'future', 'user', 'owner', 'siren', 'environment', 'client', 'api', 'redirect']);

it('requires authentication at both endpoints', function () {
    $query = ($this->begin)();
    auth()->logout();
    ($this->connect)()->assertRedirect(route('login'));
    ($this->callback)($query)->assertRedirect(route('login'));
    Http::assertNothingSent();
});

it('rejects a foreign company passed directly to the authorization service', function () {
    $other = Company::forceCreate(['id' => 4, 'user_id' => $this->other->id, 'company_name' => 'Tricatel']);
    expect(fn () => $this->oauth->getAuthorizationUrl($other, $this->owner->email))
        ->toThrow(RuntimeException::class, 'Cette entreprise n’appartient pas à l’utilisateur connecté.');
    Http::assertNothingSent();
});

it('rejects a remote identity or environment mismatch without overwriting an existing connection', function (array $override) {
    $existing = ($this->connection)();
    $before = $existing->fresh()->getRawOriginal();
    $query = ($this->begin)();
    ($this->fake)(null, $override + $this->remote);
    ($this->callback)($query)->assertSessionHas('error', 'L’entreprise ou l’environnement SUPER PDP ne correspond pas à SimpleDevis.');
    ($this->assertExchange)();
    expect($existing->fresh()->getRawOriginal())->toBe($before)->and(session('superpdp_oauth'))->toBeNull();
})->with([
    [['id' => 0]], [['id' => '123']], [['number' => '000000001']], [['number_scheme' => 'fr_siren']],
    [['country' => 'BE']], [['env' => 'production']],
]);

it('rechecks ownership after the remote request before storing any credential', function () {
    $query = ($this->begin)();
    Http::fake([
        config('services.superpdp.token_url') => Http::response($this->tokens),
        config('services.superpdp.api_url').'/companies/me' => function () {
            $this->company->update(['user_id' => $this->other->id]);

            return Http::response($this->remote);
        },
    ]);
    ($this->callback)($query)->assertSessionHas('error', 'Le propriétaire ou l’identité de l’entreprise a changé.');
    ($this->assertExchange)();
    expect(SuperPdpConnection::count())->toBe(0);
});

it('handles refusal and malformed callbacks without displaying or logging provider secrets', function (array $query) {
    ($this->begin)();
    Log::spy();
    $this->get(route('electronic-invoicing.callback', $query))->assertSessionHas('error');
    expect(session('error'))->not->toContain('SECRET-NEVER-LOG')->and(session('superpdp_oauth'))->toBeNull();
    Log::shouldNotHaveReceived('error');
    Http::assertNothingSent();
})->with([
    [['error' => 'access_denied', 'error_description' => 'SECRET-NEVER-LOG']],
    [['code' => 'abc']], [['state' => 'abc']], [['code' => ['abc'], 'state' => 'abc']],
]);

it('sanitizes remote failures without storing tokens or retaining exception chains', function (string $failure) {
    $query = ($this->begin)();
    $attempts = [];
    Http::fake([config('services.superpdp.token_url') => function ($request) use ($failure, &$attempts) {
        $attempts[] = [$request->method(), $request['grant_type']];

        return match ($failure) {
            'http' => Http::response(['access_token' => 'SECRET-NEVER-LOG'], 400),
            'json' => Http::response('SECRET-NEVER-LOG'),
            'transport' => throw new RuntimeException('SECRET-NEVER-LOG'),
        };
    }]);
    try {
        $this->oauth->exchangeAuthorizationCode('code', $query['state']);
        $this->fail('Expected sanitized failure');
    } catch (RuntimeException $exception) {
        expect($exception->getMessage())->not->toContain('SECRET-NEVER-LOG')->and($exception->getPrevious())->toBeNull();
    }
    expect($attempts)->toBe([['POST', 'authorization_code']])
        ->and(SuperPdpConnection::count())->toBe(0)->and(session('superpdp_oauth'))->toBeNull();
    Http::assertSentCount($failure === 'transport' ? 0 : 1);
})->with(['http', 'json', 'transport']);

it('rejects incomplete token responses and inconsistent token company identifiers', function (array $override) {
    $query = ($this->begin)();
    ($this->fake)($override + $this->tokens);
    $validTokens = array_key_exists('company_id', $override);
    ($this->callback)($query)->assertSessionHas('error', $validTokens
        ? 'Identité entreprise OAuth incohérente.'
        : 'Réponse de jetons OAuth SUPER PDP invalide.');
    ($this->assertExchange)(identity: $validTokens);
    expect(SuperPdpConnection::count())->toBe(0);
})->with([
    [['access_token' => '']], [['refresh_token' => null]], [['expires_in' => 0]],
    [['expires_in' => '1800']], [['token_type' => 'Other']], [['company_id' => 999]],
]);

it('can qualify production credentials but refuses to reuse them in sandbox', function () {
    ($this->production)();
    $query = ($this->begin)();
    expect($query['superpdp_company_number'])->toBe('732829320')
        ->and($query['superpdp_company_number_scheme'])->toBe('fr_siren');
    ($this->fake)();
    ($this->callback)($query)->assertSessionHas('success');
    ($this->assertExchange)();
    $connection = SuperPdpConnection::sole();
    expect($connection->environment)->toBe('production')->and($connection->directory_identifier)->toBe('732829320');
    config(['services.superpdp.environment' => 'sandbox']);
    expect(fn () => $this->oauth->ensureValidAccessToken($connection))->toThrow(RuntimeException::class);
    Http::assertSentCount(2);
});

it('commits the production renewal claim before exchange and protects concurrent credentials', function (string $outcome) {
    ($this->production)();
    $connection = ($this->connection)(['environment' => 'production', 'directory_identifier' => '732829320']);
    $staleWorker = $connection->fresh();
    Http::fake([
        config('services.superpdp.token_url') => function () use ($connection, $staleWorker, $outcome) {
            expect($connection->getConnection()->transactionLevel())->toBe(0)
                ->and($connection->fresh()->status)->toBe('error');
            expect(fn () => $this->oauth->refreshAccessToken($staleWorker))->toThrow(RuntimeException::class, 'La connexion SUPER PDP n’est pas active.');

            return $outcome === 'uncertain' ? Http::response([], 503) : Http::response($this->tokens);
        },
        config('services.superpdp.api_url').'/companies/me' => function () use ($connection, $outcome) {
            if ($outcome === 'reconnected') {
                $connection->fresh()->update(['status' => 'connected', 'access_token' => 'NEW-OWNER-ACCESS',
                    'refresh_token' => 'NEW-OWNER-REFRESH', 'access_token_expires_at' => now()->addHour()]);
            }

            return Http::response($this->remote);
        },
    ]);
    if ($outcome === 'accepted') {
        expect($this->oauth->refreshAccessToken($connection)->refresh_token)->toBe($this->tokens['refresh_token'])
            ->and($this->oauth->refreshAccessToken($staleWorker)->access_token)->toBe($this->tokens['access_token']);
    } else {
        expect(fn () => $this->oauth->refreshAccessToken($connection))->toThrow(RuntimeException::class, 'Renouvellement OAuth incertain');
        if ($outcome === 'uncertain') {
            expect($connection->fresh()->status)->toBe('error')
                ->and($connection->fresh()->getRawOriginal('refresh_token'))->toBe($connection->getRawOriginal('refresh_token'));
            expect(fn () => $this->oauth->refreshAccessToken($staleWorker))->toThrow(RuntimeException::class, 'La connexion SUPER PDP n’est pas active.');
        } else {
            expect($connection->fresh()->refresh_token)->toBe('NEW-OWNER-REFRESH');
        }
    }
    expect($connection->fresh()->last_invoice_id)->toBe(55);
    ($this->assertExchange)('refresh_token', identity: $outcome !== 'uncertain');
})->with(['accepted', 'uncertain', 'reconnected']);

it('refuses unknown legacy or crossed credential contexts before any request', function (array $override) {
    $connection = ($this->connection)($override);
    expect(fn () => $this->oauth->ensureValidAccessToken($connection))->toThrow(RuntimeException::class);
    expect(fn () => $this->oauth->refreshAccessToken($connection))->toThrow(RuntimeException::class);
    Http::assertNothingSent();
})->with([
    [['environment' => null]], [['environment' => 'production']], [['oauth_client_id' => null]],
    [['oauth_client_id' => 'other']], [['api_url' => 'https://other.test']], [['status' => 'disconnected']],
]);

it('rotates after committing the sandbox claim and reuses the winner tokens for a stale second worker', function () {
    $connection = ($this->connection)();
    $staleWorker = $connection->fresh();
    Http::fake([
        config('services.superpdp.token_url') => function ($request) use ($connection, $staleWorker) {
            expect($connection->getConnection()->transactionLevel())->toBe(0)
                ->and($connection->fresh()->status)->toBe('error')
                ->and($connection->fresh()->getRawOriginal('refresh_token'))->toBe($connection->getRawOriginal('refresh_token'))
                ->and($request['refresh_token'])->toBe($connection->refresh_token);
            expect(fn () => $this->oauth->refreshAccessToken($staleWorker))
                ->toThrow(SandboxOAuthUnavailable::class, SandboxOAuthUnavailable::BUSY);

            return Http::response($this->tokens);
        },
        config('services.superpdp.api_url').'/companies/me' => Http::response($this->remote),
    ]);
    $renewed = $this->oauth->ensureValidAccessToken($connection);
    expect($renewed->refresh_token)->toBe('REFRESH-NEVER-LOG')
        ->and($renewed->last_invoice_id)->toBe(55)->and($renewed->last_event_id)->toBe(66)
        ->and($renewed->environment)->toBe('sandbox')
        ->and($renewed->getRawOriginal('refresh_token'))->not->toBe($renewed->refresh_token)
        ->and($renewed->getRawOriginal('refresh_token'))->not->toBe($connection->getRawOriginal('refresh_token'));
    $reused = $this->oauth->refreshAccessToken($staleWorker);
    expect($reused->access_token)->toBe('ACCESS-NEVER-LOG')->and($reused->refresh_token)->toBe('REFRESH-NEVER-LOG');
    ($this->assertExchange)('refresh_token');
});

it('keeps a valid access token without refresh and honors the five minute renewal margin', function () {
    $connection = ($this->connection)(['access_token_expires_at' => now()->addMinutes(6)]);
    expect($this->oauth->ensureValidAccessToken($connection)->access_token)->toBe('OLD-ACCESS');
    Http::assertNothingSent();
    $connection->update(['access_token_expires_at' => now()->addMinutes(4)]);
    ($this->fake)();
    expect($this->oauth->ensureValidAccessToken($connection)->access_token)->toBe('ACCESS-NEVER-LOG');
    ($this->assertExchange)('refresh_token');
});

it('does not write mismatched refreshed credentials', function () {
    $connection = ($this->connection)();
    $before = $connection->fresh()->getRawOriginal();
    ($this->fake)(null, ['id' => 999] + $this->remote);
    expect(fn () => $this->oauth->refreshAccessToken($connection))
        ->toThrow(SandboxOAuthUnavailable::class, SandboxOAuthUnavailable::RECONNECT);
    ($this->assertExchange)('refresh_token');
    $after = $connection->fresh()->getRawOriginal();
    unset($before['status'], $before['updated_at'], $after['status'], $after['updated_at']);
    expect($after)->toBe($before)->and($connection->fresh()->status)->toBe('error');
});

it('clears pending consent and credentials on local disconnect', function () {
    $connection = ($this->connection)();
    ($this->begin)();
    $this->post(route('electronic-invoicing.disconnect'), ['_token' => $this->csrf])->assertSessionHas('success');
    $disconnected = $connection->fresh();
    expect($disconnected->access_token)->toBeNull()->and($disconnected->refresh_token)->toBeNull()
        ->and($disconnected->access_token_expires_at)->toBeNull()->and($disconnected->status)->toBe('disconnected')
        ->and($disconnected->reception_enabled)->toBeFalse()->and(session('superpdp_oauth'))->toBeNull();
    expect(fn () => $this->oauth->refreshAccessToken($connection))
        ->toThrow(SandboxOAuthUnavailable::class, SandboxOAuthUnavailable::RECONNECT);
    Http::assertNothingSent();
});

it('requires explicit environment configuration', function () {
    config(['services.superpdp.environment' => null]);
    ($this->connect)()->assertRedirect(route('electronic-invoicing.index'))->assertSessionHas('error');
    expect(session('error'))->toBeString()->and(session('superpdp_oauth'))->toBeNull();
    Http::assertNothingSent();
});

it('preserves reception cursors when reconnecting the same OAuth company', function (array $context) {
    $existing = ($this->connection)($context + ['last_sync_at' => now()->subHour()]);
    $query = ($this->begin)();
    ($this->fake)();
    ($this->callback)($query)->assertSessionHas('success');
    ($this->assertExchange)();
    $reconnected = $existing->fresh();
    expect(SuperPdpConnection::count())->toBe(1)->and($reconnected->last_invoice_id)->toBe(55)
        ->and($reconnected->last_event_id)->toBe(66)->and($reconnected->reception_enabled)->toBeTrue()
        ->and($reconnected->last_sync_at->equalTo($existing->last_sync_at))->toBeTrue()
        ->and($reconnected->environment)->toBe('sandbox')
        ->and($reconnected->oauth_client_id)->toBe(config('services.superpdp.client_id'))
        ->and($reconnected->api_url)->toBe(config('services.superpdp.api_url'))
        ->and($reconnected->access_token)->toBe($this->tokens['access_token'])
        ->and($reconnected->refresh_token)->toBe($this->tokens['refresh_token']);
})->with([
    'qualified connection' => [[]],
    'legacy connection' => [['environment' => null, 'oauth_client_id' => null, 'api_url' => null]],
]);

it('refuses an incompatible existing OAuth context without any remote request', function (array $context) {
    $existing = ($this->connection)($context);
    $before = $existing->fresh()->getRawOriginal();
    $query = ($this->begin)();
    ($this->fake)();
    ($this->callback)($query)->assertSessionHas('error', 'La connexion existante appartient à un autre contexte OAuth. Elle est conservée.');
    expect(session('superpdp_oauth'))->toBeNull();
    expect($existing->fresh()->getRawOriginal())->toBe($before);
    ($this->callback)($query)->assertSessionHas('error', 'Session OAuth invalide ou expirée. Recommencez la connexion.');
    Http::assertNothingSent();
})->with([
    'environment' => [['environment' => 'production']],
    'OAuth client' => [['oauth_client_id' => 'other-client']],
    'API URL' => [['api_url' => 'https://other.test/v1.beta']],
]);

it('preserves a concurrently changed connection when the final OAuth context check fails', function (array $context) {
    $existing = ($this->connection)();
    $query = ($this->begin)();
    $concurrent = null;
    Http::fake([
        config('services.superpdp.token_url') => function () use ($existing, $context, &$concurrent) {
            $existing->update($context + [
                'access_token' => 'CONCURRENT-ACCESS', 'refresh_token' => 'CONCURRENT-REFRESH', 'last_event_id' => 67,
            ]);
            $concurrent = $existing->fresh()->getRawOriginal();

            return Http::response($this->tokens);
        },
        config('services.superpdp.api_url').'/companies/me' => Http::response($this->remote),
    ]);

    ($this->callback)($query)->assertSessionHas('error', 'La connexion existante appartient à un autre contexte OAuth. Elle est conservée.');
    ($this->assertExchange)();
    expect($concurrent)->toBeArray()
        ->and($existing->fresh()->getRawOriginal())->toBe($concurrent)
        ->and(session('superpdp_oauth'))->toBeNull();
})->with([
    'environment' => [['environment' => 'production']],
    'OAuth client' => [['oauth_client_id' => 'other-client']],
    'API URL' => [['api_url' => 'https://other.test/v1.beta']],
    'provider company' => [['superpdp_company_id' => 999]],
]);

it('blocks stale workers after a failed refresh without logging remote secrets', function () {
    $connection = ($this->connection)();
    $staleWorker = $connection->fresh();
    $before = $connection->fresh()->getRawOriginal();
    Log::spy();
    Http::fake([config('services.superpdp.token_url') => Http::response(['error_description' => 'SECRET-NEVER-LOG'], 400)]);
    expect(fn () => $this->oauth->refreshAccessToken($connection))
        ->toThrow(SandboxOAuthUnavailable::class, SandboxOAuthUnavailable::RECONNECT)
        ->and($connection->fresh()->status)->toBe('error');
    expect(fn () => $this->oauth->refreshAccessToken($staleWorker))
        ->toThrow(SandboxOAuthUnavailable::class, SandboxOAuthUnavailable::RECONNECT);
    ($this->assertExchange)('refresh_token', identity: false);
    $after = $connection->fresh()->getRawOriginal();
    unset($before['status'], $before['updated_at'], $after['status'], $after['updated_at']);
    expect($after)->toBe($before);
    Log::shouldNotHaveReceived('warning');
    Log::shouldNotHaveReceived('error');
});
