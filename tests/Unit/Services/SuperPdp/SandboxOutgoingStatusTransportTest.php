<?php

use App\Models\Company;
use App\Models\ElectronicInvoice;
use App\Models\ElectronicInvoiceStatus;
use App\Models\Invoice;
use App\Models\User;
use App\Services\SuperPdp\Emission\OutgoingEmission;
use App\Services\SuperPdp\Emission\SandboxOutgoingStatusContext;
use App\Services\SuperPdp\Emission\SandboxOutgoingStatusSync;
use App\Services\SuperPdp\Emission\SandboxOutgoingStatusTransport;
use App\Services\SuperPdp\SandboxDatabaseIsolation;
use App\Services\SuperPdp\SandboxOAuthTokenRefresh;
use App\Services\SuperPdp\SandboxOAuthUnavailable;
use App\Services\SuperPdp\SuperPdpInvoiceService;
use App\Services\SuperPdp\SuperPdpOAuthService;
use Illuminate\Database\ConnectionResolver;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\MultipleRecordsFoundException;
use Illuminate\Database\QueryException;
use Illuminate\Database\RecordsNotFoundException;
use Illuminate\Database\SQLiteConnection;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\Support\IsolatedEmissionDatabase;
use Tests\TestCase;

uses(TestCase::class, IsolatedEmissionDatabase::class);

beforeEach(function () {
    $this->freezeTime();
    Http::preventStrayRequests();
    $alias = SandboxDatabaseIsolation::CONNECTION;
    $this->database = new SQLiteConnection(DB::connection()->getPdo(), ':memory:', '', ['name' => $alias]);
    $pdo = $this->database->getPdo();
    $pdo->sqliteCreateFunction('DATABASE', static fn () => SandboxDatabaseIsolation::DATABASE);
    $locks = [];
    $pdo->sqliteCreateFunction('GET_LOCK', static function ($key, $timeout) use (&$locks) {
        return isset($locks[$key]) ? 0 : ($locks[$key] = 1);
    });
    $pdo->sqliteCreateFunction('CONNECTION_ID', static fn () => 1);
    $pdo->sqliteCreateFunction('IS_USED_LOCK', static function ($key) use (&$locks) {
        return $locks[$key] ?? null;
    });
    $pdo->sqliteCreateFunction('RELEASE_LOCK', static function ($key) use (&$locks) {
        unset($locks[$key]);

        return 1;
    });
    $this->resolver = Model::getConnectionResolver();
    $resolver = new ConnectionResolver([$alias => $this->database]);
    $resolver->setDefaultConnection($alias);
    Model::setConnectionResolver($resolver);

    $this->owner = User::factory()->create(['id' => 3]);
    $this->other = User::factory()->create(['id' => 4]);
    $company = Company::forceCreate(['id' => 3, 'user_id' => 3, 'company_name' => 'Burger Queen']);
    $client = $this->owner->clients()->create(['company_name' => 'Fixture client']);
    $this->invoice = Invoice::forceCreate(['user_id' => 3, 'client_id' => $client->id,
        'invoice_number' => 'OUT-STATUS-TEST', 'date' => '2026-11-10', 'document_status' => 'issued', 'status' => 'non_payee']);
    $this->connection = $company->superPdpConnection()->create([
        'environment' => 'sandbox', 'oauth_client_id' => 'fixture-client', 'api_url' => 'https://api.superpdp.tech/v1.beta',
        'superpdp_company_id' => 18172, 'directory_identifier' => '000000002', 'access_token' => 'stub-access',
        'refresh_token' => null, 'access_token_expires_at' => now()->addHour(), 'status' => 'connected', 'reception_enabled' => false,
    ]);
    $hash = str_repeat('a', 64);
    $this->record = ElectronicInvoice::forceCreate(['invoice_id' => $this->invoice->id, 'status' => 'accepted',
        'dispatch_key' => 'superpdp:'.$this->invoice->id, 'execution_mode' => 'sandbox', 'environment' => 'sandbox',
        'provider_company_id' => 18172, 'provider_invoice_id' => 900, 'provider_binding_key' => 'sandbox:18172:900',
        'cii_sha256' => $hash]);
    $this->attempt = $this->record->attempts()->create(['number' => 1, 'reference' => (string) Str::uuid(),
        'status' => 'accepted', 'provider_invoice_id' => 900, 'cii_sha256' => $hash, 'history' => []]);

    $this->actingAs($this->owner);
    $this->app->instance('env', 'sandbox');
    config(['app.env' => 'sandbox', 'database.default' => $alias,
        'database.connections' => [$alias => ['driver' => 'mysql', 'database' => SandboxDatabaseIsolation::DATABASE]],
        'services.superpdp.environment' => 'sandbox', 'services.superpdp.api_url' => 'https://api.superpdp.tech/v1.beta',
        'services.superpdp.client_id' => 'fixture-client', 'services.superpdp.client_secret' => 'fixture-secret',
        'services.superpdp.token_url' => 'https://api.superpdp.tech/oauth2/token',
        'services.superpdp.sandbox_identity' => ['company_id' => 3, 'number_scheme' => 'sandbox', 'number' => '000000002'],
        'superpdp_sandbox.oauth_auto_refresh_enabled' => true,
        'superpdp_emission.http_sandbox_enabled' => false, 'superpdp_emission.http_sandbox_owner_enabled' => false,
    ]);
    $this->reader = app(SandboxOutgoingStatusTransport::class);
    $this->engine = app(OutgoingEmission::class);
    $this->sync = fn () => $this->engine->syncEvents($this->owner, $this->record, $this->reader);
    $this->event = fn (int $id, string $code = 'fr:200', string $date = '2026-11-10T10:00:00Z') => [
        'id' => $id, 'invoice_id' => 900, 'status_code' => $code, 'status_text' => 'Fixture event', 'created_at' => $date,
    ];
    $this->fake = function (Closure $page, array $override = []) {
        Http::fake(function ($request) use ($page, $override) {
            expect($request->method())->toBe('GET')->and($request->hasHeader('Authorization', 'Bearer stub-access'))->toBeTrue();
            $url = $request->url();
            if ($url === 'https://api.superpdp.tech/v1.beta/invoices/900') {
                return Http::response($override + ['id' => 900, 'company_id' => 18172,
                    'direction' => 'out', 'external_id' => $this->attempt->reference]);
            }
            expect(strtok($url, '?'))->toBe('https://api.superpdp.tech/v1.beta/invoice_events');
            parse_str(parse_url($url, PHP_URL_QUERY) ?? '', $query);
            expect($query['invoice_id'] ?? null)->toBe('900')->and($query['limit'] ?? null)->toBe('100');

            return $page($query);
        });
    };
    $this->enableRefresh = function (array $attributes = []) {
        config(['superpdp_sandbox.outgoing_status_read_enabled' => true,
            'superpdp_sandbox.outgoing_status_oauth_auto_refresh_enabled' => true]);
        $this->connection->update($attributes + ['refresh_token' => 'stub-refresh']);
    };
    $this->fakeOAuth = function (?Closure $exchange = null, ?Closure $read = null, array $identity = []) {
        Http::fake(function ($request) use ($exchange, $read, $identity) {
            expect(parse_url($request->url(), PHP_URL_HOST))->toBe('api.superpdp.tech');
            $path = parse_url($request->url(), PHP_URL_PATH);
            if ($path === '/oauth2/token') {
                expect($request->method())->toBe('POST')->and($request['grant_type'])->toBe('refresh_token')
                    ->and($request['refresh_token'])->toBe('stub-refresh');

                return $exchange?->__invoke() ?? Http::response(['access_token' => 'stub-new-access',
                    'refresh_token' => 'stub-new-refresh', 'expires_in' => 1800]);
            }
            expect($request->method())->toBe('GET');
            if ($path === '/v1.beta/companies/me') {
                expect($request->hasHeader('Authorization', 'Bearer stub-new-access'))->toBeTrue();

                return Http::response($identity + ['id' => 18172, 'number_scheme' => 'sandbox', 'number' => '000000002',
                    'country' => 'FR', 'env' => 'sandbox']);
            }
            $override = $read?->__invoke($request, $path);

            return $override ?? match ($path) {
                '/v1.beta/invoices/900' => Http::response(['id' => 900, 'company_id' => 18172, 'direction' => 'out',
                    'external_id' => $this->attempt->reference]),
                '/v1.beta/invoice_events' => Http::response(['data' => [($this->event)(1)], 'has_after' => false]),
                '/v1.beta/invoices' => Http::response(['data' => [], 'has_after' => false]),
                default => $this->fail('Unexpected sandbox request'),
            };
        });
    };
    $this->enableStatusInterface = function (bool $enabled = true) use ($alias) {
        $this->withoutVite();
        Storage::fake('invoice_cii');
        DB::extend($alias, fn () => $this->database);
        config(['cache.stores.file' => ['driver' => 'array'],
            'superpdp_sandbox.outgoing_status_read_enabled' => $enabled]);
        $this->app->bind(ValidateCsrfToken::class, fn ($app) => new class($app, $app['encrypter']) extends ValidateCsrfToken
        {
            protected function runningUnitTests(): bool
            {
                return false;
            }
        });
        $this->csrfToken = str_repeat('a', 40);
        $this->withSession(['_token' => $this->csrfToken]);
        $this->postStatus = fn (array $input = []) => $this->post(route('invoices.sync-electronic-statuses', $this->invoice),
            $input + ['_token' => $this->csrfToken]);
    };
});

afterEach(function () {
    Model::setConnectionResolver($this->resolver);
});

it('keeps outgoing status reads closed by default and exposes no deposit or mutation methods', function () {
    expect(config('superpdp_sandbox.outgoing_status_read_enabled'))->toBeFalse();
    expect(fn () => ($this->sync)())->toThrow(RuntimeException::class);
    config(['superpdp_sandbox.outgoing_status_read_enabled' => true]);
    foreach (['send', 'delete', 'update', 'original'] as $name) {
        expect(method_exists($this->reader, $name))->toBeFalse();
    }
    expect(fn () => $this->engine->dispatch($this->owner, $this->record, $this->attempt->id))->toThrow(ValidationException::class);
    expect(fn () => $this->engine->applyEvents($this->owner, $this->record, [($this->event)(1)]))->toThrow(ValidationException::class);
    Http::assertNothingSent();
});

it('reads a linked outgoing invoice independently of deposit flags and preserves the invoice and payments', function () {
    config(['superpdp_sandbox.outgoing_status_read_enabled' => true,
        'superpdp_sandbox.outgoing_status_oauth_auto_refresh_enabled' => true]);
    $invoice = $this->invoice->fresh()->getRawOriginal();
    $attempt = $this->attempt->fresh()->getRawOriginal();
    $oauth = $this->connection->fresh()->getRawOriginal();
    ($this->fake)(fn () => Http::response(['data' => [($this->event)(1, 'api:uploaded'), ($this->event)(2, 'fr:212')], 'has_after' => false]));
    expect(($this->sync)())->toBe(['processed' => 2, 'has_after' => false])
        ->and($this->record->fresh()->event_cursor)->toBe(2)
        ->and($this->record->fresh()->status)->toBe('accepted')
        ->and($this->invoice->fresh()->getRawOriginal())->toBe($invoice)
        ->and($this->invoice->payments()->count())->toBe(0)
        ->and($this->attempt->fresh()->getRawOriginal())->toBe($attempt)
        ->and($this->connection->fresh()->getRawOriginal())->toBe($oauth);
    Http::assertSentCount(2);
});

it('refuses remote invoices with a mismatched company direction ID or correlation', function (array $override) {
    config(['superpdp_sandbox.outgoing_status_read_enabled' => true]);
    ($this->fake)(fn () => $this->fail('Unexpected event read'), $override);
    expect(fn () => ($this->sync)())->toThrow(RuntimeException::class);
    expect(ElectronicInvoiceStatus::count())->toBe(0)->and($this->record->fresh()->event_cursor)->toBeNull();
    Http::assertSentCount(1);
})->with([
    'company' => [['company_id' => 18171]], 'incoming' => [['direction' => 'in']],
    'other ID' => [['id' => 901]], 'reference' => [['external_id' => 'foreign-reference']],
]);

it('fails closed on ineligible local records or OAuth contexts', function (string $case) {
    config(['superpdp_sandbox.outgoing_status_read_enabled' => true]);
    match ($case) {
        'pending' => $this->attempt->update(['status' => 'pending']),
        'unknown' => $this->attempt->update(['status' => 'unknown']),
        'attempt ID' => $this->attempt->update(['provider_invoice_id' => 901]),
        'record environment' => $this->record->forceFill(['environment' => 'production'])->save(),
        'simulated record' => $this->record->forceFill(['execution_mode' => 'test'])->save(),
        'app environment' => config(['app.env' => 'production']),
        'provider environment' => config(['services.superpdp.environment' => 'production']),
        'OAuth client' => $this->connection->update(['oauth_client_id' => 'other-client']),
        'renews never' => $this->connection->update(['access_token_expires_at' => now()->subMinute()]),
    };
    expect(fn () => ($this->sync)())->toThrow($case === 'simulated record' ? ValidationException::class : RuntimeException::class);
    expect(ElectronicInvoiceStatus::count())->toBe(0)->and($this->record->fresh()->event_cursor)->toBeNull();
    Http::assertNothingSent();
})->with(['pending', 'unknown', 'attempt ID', 'record environment', 'simulated record', 'app environment',
    'provider environment', 'OAuth client', 'renews never']);

it('rejects access by a different authenticated owner', function () {
    config(['superpdp_sandbox.outgoing_status_read_enabled' => true]);
    $this->actingAs($this->other);
    expect(fn () => ($this->sync)())->toThrow(HttpException::class);
    expect(fn () => $this->engine->syncEvents($this->other, $this->record, $this->reader))->toThrow(HttpException::class);
    Http::assertNothingSent();
});

it('reads and resumes outgoing statuses in console with an empty guard and only writes tracking data', function (bool $explicitCompany) {
    config(['superpdp_sandbox.outgoing_status_read_enabled' => true]);
    auth()->forgetUser();
    if ($explicitCompany) {
        $this->database->statement('ALTER TABLE invoices ADD COLUMN company_id INTEGER');
        $this->invoice->forceFill(['company_id' => 3])->save();
    }
    $this->invoice->forceFill(['subtotal_ht' => 100, 'total_tva' => 20, 'total_ttc' => 120, 'amount_paid' => 50])->save();
    $payment = $this->invoice->payments()->create(['amount' => 50, 'paid_at' => '2026-11-20', 'method' => 'virement']);
    $this->database->statement('CREATE TABLE sandbox_invoice_emission_controls (invoice_id INTEGER PRIMARY KEY, approval TEXT)');
    $this->database->table('sandbox_invoice_emission_controls')->insert(['invoice_id' => $this->invoice->id, 'approval' => '{"approved_by":"fixture"}']);
    Storage::fake('invoice_cii');
    $disk = Storage::disk('invoice_cii');
    $files = ['fixture.cii.xml' => '<fixture/>', "party-checks/v1/3/{$this->invoice->id}/sandbox-parties.latest" => 'fixture-proof'];
    foreach ($files as $path => $contents) {
        $disk->put($path, $contents);
    }
    $invoice = $this->invoice->fresh()->getRawOriginal();
    $attempt = $this->attempt->fresh()->getRawOriginal();
    $connection = $this->connection->fresh()->getRawOriginal();
    $paymentBefore = $payment->fresh()->getRawOriginal();
    $this->database->beforeExecuting(function (string $sql): void {
        expect(auth()->id())->toBeNull();
        expect($sql)->toMatch('/^\s*(?:select\b|insert into "electronic_invoice_statuses"(?:\s|\()|update "electronic_invoices"\s)/i');
    });
    ($this->fake)(function (array $query) {
        expect(auth()->id())->toBeNull();

        return Http::response(isset($query['starting_after_id'])
            ? ['data' => [], 'has_after' => false]
            : ['data' => [($this->event)(1)], 'has_after' => false]);
    });

    $sync = app(SandboxOutgoingStatusSync::class);
    expect($sync->synchronizeFromConsole($this->invoice->id))->toBe(['processed' => 1, 'has_after' => false])
        ->and($sync->synchronizeFromConsole($this->invoice->id))->toBe(['processed' => 0, 'has_after' => false])
        ->and(auth()->id())->toBeNull()
        ->and($this->record->fresh()->event_cursor)->toBe(1)
        ->and($this->record->fresh()->last_status_sync_at)->not->toBeNull()
        ->and(ElectronicInvoiceStatus::count())->toBe(1)
        ->and($this->invoice->fresh()->getRawOriginal())->toBe($invoice)
        ->and($payment->fresh()->getRawOriginal())->toBe($paymentBefore)
        ->and($this->attempt->fresh()->getRawOriginal())->toBe($attempt)
        ->and($this->connection->fresh()->getRawOriginal())->toBe($connection)
        ->and($this->database->table('sandbox_invoice_emission_controls')->value('approval'))->toBe('{"approved_by":"fixture"}');
    expect($disk->allFiles())->toBe(array_keys($files));
    foreach ($files as $path => $contents) {
        expect($disk->get($path))->toBe($contents);
    }
    Http::assertSentCount(4);
})->with(['legacy invoice' => [false], 'explicit company' => [true]]);

it('keeps the console and interactive authorizations separate', function () {
    config(['superpdp_sandbox.outgoing_status_read_enabled' => true]);
    $sync = app(SandboxOutgoingStatusSync::class);
    expect(fn () => $sync->synchronizeFromConsole($this->invoice->id))->toThrow(RuntimeException::class);

    auth()->forgetUser();
    expect(fn () => $sync->synchronize($this->owner, $this->record))->toThrow(HttpException::class)
        ->and(fn () => SandboxOutgoingStatusContext::forLockedInvoice($this->invoice->id))->toThrow(RuntimeException::class, 'Verrou de suivi perdu.')
        ->and(fn () => app(SuperPdpOAuthService::class)->existingAccessTokenForReadOnly(
            $this->connection->company, $this->connection
        ))->toThrow(RuntimeException::class);
    expect(auth()->id())->toBeNull();
    Http::assertNothingSent();
});

it('refuses inconsistent console candidates before any HTTP', function (string $case, string $exception) {
    config(['superpdp_sandbox.outgoing_status_read_enabled' => true]);
    auth()->forgetUser();
    $otherCompany = Company::forceCreate(['id' => 4, 'user_id' => 4, 'company_name' => 'Tricatel']);
    match ($case) {
        'disabled reading' => config(['superpdp_sandbox.outgoing_status_read_enabled' => false]),
        'app environment' => config(['app.env' => 'production']),
        'provider environment' => config(['services.superpdp.environment' => 'production']),
        'SQL connection' => config(['database.default' => 'sqlite']),
        'selected database' => $this->database->getPdo()->sqliteCreateFunction('DATABASE', static fn () => 'another_database'),
        'draft' => $this->invoice->forceFill(['document_status' => 'draft'])->save(),
        'different owner' => $this->invoice->forceFill(['user_id' => $this->other->id])->save(),
        'different company' => (function () use ($otherCompany) {
            $this->database->statement('ALTER TABLE invoices ADD COLUMN company_id INTEGER');
            $this->invoice->forceFill(['company_id' => $otherCompany->id])->save();
        })(),
        'ambiguous owner company' => Company::forceCreate(['user_id' => $this->owner->id, 'company_name' => 'Other company']),
        'foreign OAuth connection' => $this->connection->update(['company_id' => $otherCompany->id]),
        'wrong OAuth directory identity' => $this->connection->update(['directory_identifier' => '000000001']),
        'duplicate register' => ElectronicInvoice::forceCreate(['invoice_id' => $this->invoice->id]),
        'wrong register key' => $this->record->forceFill(['dispatch_key' => 'superpdp:999'])->save(),
        'wrong provider binding' => $this->record->forceFill(['provider_binding_key' => 'sandbox:18172:901'])->save(),
        'unknown', 'pending' => $this->record->forceFill(['status' => $case])->save(),
        'latest attempt not accepted' => $this->attempt->replicate()->forceFill([
            'number' => 2, 'status' => 'rejected', 'reference' => (string) Str::uuid(),
        ])->save(),
        'wrong remote ID' => $this->attempt->update(['provider_invoice_id' => 901]),
        'wrong CII hash' => $this->attempt->update(['cii_sha256' => str_repeat('b', 64)]),
        'invalid UUID' => $this->attempt->update(['reference' => 'invalid-reference']),
    };

    expect(fn () => app(SandboxOutgoingStatusSync::class)->synchronizeFromConsole($this->invoice->id))->toThrow($exception)
        ->and(auth()->id())->toBeNull()
        ->and(ElectronicInvoiceStatus::count())->toBe(0)
        ->and($this->record->fresh()->event_cursor)->toBeNull();
    Http::assertNothingSent();
})->with([
    ['disabled reading', RuntimeException::class], ['app environment', RuntimeException::class],
    ['provider environment', RuntimeException::class], ['SQL connection', RuntimeException::class],
    ['selected database', RuntimeException::class], ['draft', RuntimeException::class],
    ['different owner', RecordsNotFoundException::class], ['different company', HttpException::class],
    ['ambiguous owner company', MultipleRecordsFoundException::class], ['foreign OAuth connection', RecordsNotFoundException::class],
    ['wrong OAuth directory identity', RuntimeException::class], ['duplicate register', MultipleRecordsFoundException::class],
    ['wrong register key', RuntimeException::class], ['wrong provider binding', RuntimeException::class],
    ['unknown', RuntimeException::class], ['pending', RuntimeException::class],
    ['latest attempt not accepted', RuntimeException::class], ['wrong remote ID', RuntimeException::class],
    ['wrong CII hash', RuntimeException::class], ['invalid UUID', RuntimeException::class],
]);

it('rechecks console bindings before requesting events and again before writing them', function (string $endpoint, int $requests) {
    config(['superpdp_sandbox.outgoing_status_read_enabled' => true]);
    auth()->forgetUser();
    ($this->fakeOAuth)(read: function ($request, string $path) use ($endpoint) {
        if ($path === $endpoint) {
            $this->attempt->update(['reference' => (string) Str::uuid()]);
        }

        return $path === '/v1.beta/invoices/900' ? Http::response([
            'id' => 900, 'company_id' => 18172, 'direction' => 'out', 'external_id' => $this->attempt->getRawOriginal('reference'),
        ]) : null;
    });
    expect(fn () => app(SandboxOutgoingStatusSync::class)->synchronizeFromConsole($this->invoice->id))->toThrow(RuntimeException::class)
        ->and(ElectronicInvoiceStatus::count())->toBe(0)
        ->and($this->record->fresh()->event_cursor)->toBeNull()
        ->and($this->record->fresh()->last_status_sync_at)->toBeNull();
    Http::assertSentCount($requests);
})->with([['/v1.beta/invoices/900', 1], ['/v1.beta/invoice_events', 2]]);

it('shares the web invoice lock and uses the central OAuth rotation with no guard user', function () {
    auth()->forgetUser();
    ($this->enableRefresh)(['access_token_expires_at' => now()->subMinute()]);
    ($this->fakeOAuth)(exchange: function () {
        expect(auth()->id())->toBeNull()
            ->and($this->connection->fresh()->status)->toBe('error');

        return Http::response(['access_token' => 'stub-new-access', 'refresh_token' => 'stub-new-refresh', 'expires_in' => 1800]);
    }, read: function ($request) {
        expect(auth()->id())->toBeNull()->and($request->hasHeader('Authorization', 'Bearer stub-new-access'))->toBeTrue();

        return null;
    });
    $sync = app(SandboxOutgoingStatusSync::class);
    $key = 'simpledevis:sandbox:outgoing-status:'.$this->invoice->id;
    $this->database->selectOne('SELECT GET_LOCK(?, 0) AS acquired', [$key]);
    expect($sync->synchronizeFromConsole($this->invoice->id))->toBeNull();
    Http::assertNothingSent();
    $this->database->selectOne('SELECT RELEASE_LOCK(?)', [$key]);

    expect($sync->synchronizeFromConsole($this->invoice->id))->toBe(['processed' => 1, 'has_after' => false])
        ->and($this->connection->fresh()->refresh_token)->toBe('stub-new-refresh')
        ->and(auth()->id())->toBeNull();
    Http::assertSentCount(4);
});

it('does not replay a refused console OAuth rotation or advance the cursor', function () {
    auth()->forgetUser();
    ($this->enableRefresh)(['access_token_expires_at' => now()->subMinute()]);
    ($this->fakeOAuth)(exchange: fn () => Http::response(['error' => 'invalid_grant'], 400));

    $sync = app(SandboxOutgoingStatusSync::class);
    for ($attempt = 0; $attempt < 2; $attempt++) {
        expect(fn () => $sync->synchronizeFromConsole($this->invoice->id))
            ->toThrow(SandboxOAuthUnavailable::class, SandboxOAuthUnavailable::RECONNECT);
    }
    expect(auth()->id())->toBeNull()
        ->and($this->connection->fresh()->status)->toBe('error')
        ->and($this->record->fresh()->event_cursor)->toBeNull()
        ->and(ElectronicInvoiceStatus::count())->toBe(0);
    Http::assertSentCount(1);
});

it('resumes on the saved cursor and stores late dates without making any delivery inference', function () {
    config(['superpdp_sandbox.outgoing_status_read_enabled' => true]);
    ($this->fake)(function (array $query) {
        if (! isset($query['starting_after_id'])) {
            return Http::response(['data' => [($this->event)(10, 'api:uploaded')], 'has_after' => true]);
        }
        expect($query['starting_after_id'])->toBe('10');

        return Http::response(['data' => [($this->event)(12, 'fr:208', '2026-11-09T10:00:00Z')], 'has_after' => false]);
    });
    expect(($this->sync)())->toBe(['processed' => 1, 'has_after' => true])
        ->and($this->record->fresh()->business_status)->toBeNull()
        ->and(($this->sync)())->toBe(['processed' => 1, 'has_after' => false])
        ->and($this->record->fresh()->event_cursor)->toBe(12);
});

it('refuses malformed unordered foreign or duplicate pages without any cursor advance', function (string $case) {
    config(['superpdp_sandbox.outgoing_status_read_enabled' => true]);
    $first = ($this->event)(1);
    $second = ($this->event)(2);
    $page = match ($case) {
        'unordered' => [$second, $first],
        'foreign' => [$first, array_replace($second, ['invoice_id' => 901])],
        'duplicate' => [$first, $first],
        'empty' => [],
    };
    ($this->fake)(fn () => Http::response(['data' => $page, 'has_after' => true]));
    expect(fn () => ($this->sync)())->toThrow(ValidationException::class);
    expect(ElectronicInvoiceStatus::count())->toBe(0)->and($this->record->fresh()->event_cursor)->toBeNull();
})->with(['unordered', 'foreign', 'duplicate', 'empty']);

it('rechecks the binding after the event read before persisting anything', function (string $change) {
    config(['superpdp_sandbox.outgoing_status_read_enabled' => true]);
    ($this->fake)(function () use ($change) {
        match ($change) {
            'attempt' => $this->attempt->update(['reference' => (string) Str::uuid()]),
            'credentials' => $this->connection->update(['access_token' => 'other-token']),
        };

        return Http::response(['data' => [($this->event)(1)], 'has_after' => false]);
    });
    expect(fn () => ($this->sync)())->toThrow(RuntimeException::class);
    expect(ElectronicInvoiceStatus::count())->toBe(0)->and($this->record->fresh()->event_cursor)->toBeNull();
})->with(['attempt', 'credentials']);

it('deduplicates interleaved synchronizations and refuses a contradictory replay', function (bool $conflict) {
    config(['superpdp_sandbox.outgoing_status_read_enabled' => true]);
    $interleave = true;
    ($this->fake)(function () use (&$interleave, $conflict) {
        $event = ($this->event)(1);
        if ($interleave) {
            $interleave = false;
            expect(($this->sync)())->toBe(['processed' => 1, 'has_after' => false]);
            if ($conflict) {
                $event['status_text'] = 'Contradictory payload';
            }
        }

        return Http::response(['data' => [$event], 'has_after' => false]);
    });
    if ($conflict) {
        expect(fn () => ($this->sync)())->toThrow(ValidationException::class);
    } else {
        expect(($this->sync)())->toBe(['processed' => 0, 'has_after' => false]);
    }
    expect(ElectronicInvoiceStatus::count())->toBe(1)->and($this->record->fresh()->event_cursor)->toBe(1);
    Http::assertSentCount(4);
})->with([false, true]);

it('does not retry or expose a network error and rolls back all writes on a SQL cursor failure', function (bool $sql) {
    config(['superpdp_sandbox.outgoing_status_read_enabled' => true]);
    if ($sql) {
        $this->database->unprepared("CREATE TRIGGER fail_outgoing_cursor BEFORE UPDATE ON electronic_invoices
            WHEN NEW.event_cursor IS NOT OLD.event_cursor BEGIN SELECT RAISE(ABORT, 'fixture cursor failure'); END");
    }
    $calls = 0;
    ($this->fake)(function () use ($sql, &$calls) {
        $calls++;
        if (! $sql) {
            throw new ConnectionException('PRIVATE-DETAIL');
        }

        return Http::response(['data' => [($this->event)(1)], 'has_after' => false]);
    });
    if ($sql) {
        expect(fn () => ($this->sync)())->toThrow(QueryException::class);
    } else {
        expect(fn () => ($this->sync)())->toThrow(RuntimeException::class, 'Lecture des statuts SUPER PDP indisponible.');
    }
    expect($calls)->toBe(1)->and(ElectronicInvoiceStatus::count())->toBe(0)
        ->and($this->record->fresh()->event_cursor)->toBeNull()->and($this->record->fresh()->business_status)->toBeNull();
})->with([false, true]);

it('renews a missing expired or nearly expired outgoing token even when reception is disabled', function (string $condition) {
    ($this->enableRefresh)(match ($condition) {
        'missing' => ['access_token' => null],
        'expired' => ['access_token_expires_at' => now()->subMinute()],
        'nearly expired' => ['access_token_expires_at' => now()->addMinutes(5)],
    });
    $attempt = $this->attempt->fresh()->getRawOriginal();
    ($this->fakeOAuth)(read: function ($request) {
        expect($request->hasHeader('Authorization', 'Bearer stub-new-access'))->toBeTrue();
    });
    expect(($this->sync)())->toBe(['processed' => 1, 'has_after' => false])
        ->and($this->connection->fresh()->refresh_token)->toBe('stub-new-refresh')
        ->and($this->connection->fresh()->reception_enabled)->toBeFalse()
        ->and($this->attempt->fresh()->getRawOriginal())->toBe($attempt);
    Http::assertSentCount(4);
})->with(['missing', 'expired', 'nearly expired']);

it('leaves outgoing auto renewal disabled independently of the purchase setting and local consultation', function () {
    config(['superpdp_sandbox.outgoing_status_read_enabled' => true]);
    $this->connection->update(['access_token_expires_at' => now()->subMinute(), 'refresh_token' => 'stub-refresh']);
    expect(config('superpdp_sandbox.outgoing_status_oauth_auto_refresh_enabled'))->toBeFalse()
        ->and(config('superpdp_sandbox.oauth_auto_refresh_enabled'))->toBeTrue();
    expect(fn () => ($this->sync)())->toThrow(RuntimeException::class);
    config(['superpdp_sandbox.outgoing_status_oauth_auto_refresh_enabled' => true]);
    expect($this->engine->consult($this->owner, $this->invoice)['state'])->toBe('accepted')
        ->and($this->connection->fresh()->refresh_token)->toBe('stub-refresh');
    Http::assertNothingSent();
});

it('retries only one explicit invalid token GET and rechecks the outgoing binding under the new token', function (string $endpoint, bool $rejectAgain) {
    ($this->enableRefresh)();
    $attempts = 0;
    $bindingChecks = 0;
    ($this->fakeOAuth)(read: function ($request, string $path) use ($endpoint, $rejectAgain, &$attempts, &$bindingChecks) {
        if ($path === '/v1.beta/invoices/900') {
            $bindingChecks++;
        }
        if ($path !== $endpoint) {
            return null;
        }
        $attempts++;
        expect($request->hasHeader('Authorization', 'Bearer '.($attempts === 1 ? 'stub-access' : 'stub-new-access')))->toBeTrue();

        return $attempts === 1 || $rejectAgain
            ? Http::response([], 401, ['WWW-Authenticate' => 'Bearer error="invalid_token"'])
            : null;
    });
    if ($rejectAgain) {
        expect(fn () => ($this->sync)())->toThrow(RuntimeException::class, 'Lecture des statuts SUPER PDP indisponible.');
        expect($this->record->fresh()->event_cursor)->toBeNull();
    } else {
        expect(($this->sync)())->toBe(['processed' => 1, 'has_after' => false]);
    }
    expect($attempts)->toBe(2)->and($bindingChecks)->toBe(2);
    Http::assertSentCount($endpoint === '/v1.beta/invoice_events' ? 6 : ($rejectAgain ? 4 : 5));
})->with(['/v1.beta/invoices/900', '/v1.beta/invoice_events'])->with([false, true]);

it('does not refresh for a 403 or an unspecified 401, or when outgoing refresh is off', function (int $status, string $error, bool $enabled) {
    ($this->enableRefresh)();
    config(['superpdp_sandbox.outgoing_status_oauth_auto_refresh_enabled' => $enabled]);
    ($this->fakeOAuth)(read: fn () => Http::response(['error' => $error, 'message' => 'PRIVATE-DETAIL'], $status));
    expect(fn () => ($this->sync)())->toThrow(RuntimeException::class, 'Lecture des statuts SUPER PDP indisponible.');
    expect($this->connection->fresh()->refresh_token)->toBe('stub-refresh');
    Http::assertSentCount(1);
})->with([[403, 'invalid_token', true], [401, 'unauthorized', true], [401, 'invalid_token', false]]);

it('blocks refused or uncertain OAuth results without a repeat exchange or cursor advance', function (bool $uncertain) {
    ($this->enableRefresh)(['access_token_expires_at' => now()->subMinute()]);
    $this->record->forceFill(['event_cursor' => 7])->save();
    $exchanges = 0;
    ($this->fakeOAuth)(function () use ($uncertain, &$exchanges) {
        $exchanges++;
        if ($uncertain) {
            throw new ConnectionException('PRIVATE-DETAIL');
        }

        return Http::response(['error' => 'invalid_grant'], 400);
    }, read: fn () => $this->fail('Unexpected status read'));
    for ($attempt = 0; $attempt < 2; $attempt++) {
        expect(fn () => ($this->sync)())->toThrow(SandboxOAuthUnavailable::class, SandboxOAuthUnavailable::RECONNECT);
    }
    expect($exchanges)->toBe(1)->and($this->connection->fresh()->status)->toBe('error')
        ->and($this->record->fresh()->event_cursor)->toBe(7)->and(ElectronicInvoiceStatus::count())->toBe(0);
})->with([false, true]);

it('refuses incoherent renewed OAuth identity or remote outgoing binding', function (bool $oauthIdentity) {
    ($this->enableRefresh)(['access_token_expires_at' => now()->subMinute()]);
    ($this->fakeOAuth)(read: function ($request, $path) use ($oauthIdentity) {
        expect($oauthIdentity)->toBeFalse()->and($path)->toBe('/v1.beta/invoices/900');

        return Http::response(['id' => 900, 'company_id' => 18171, 'direction' => 'out', 'external_id' => $this->attempt->reference]);
    }, identity: $oauthIdentity ? ['id' => 18171] : []);
    expect(fn () => ($this->sync)())->toThrow(RuntimeException::class);
    expect(ElectronicInvoiceStatus::count())->toBe(0)->and($this->record->fresh()->event_cursor)->toBeNull();
    Http::assertSentCount($oauthIdentity ? 2 : 3);
})->with([false, true]);

it('shares in-flight purchase or manual renewals and subsequently reuses the winning token', function (string $winner) {
    ($this->enableRefresh)(['access_token_expires_at' => now()->subMinute(), 'reception_enabled' => $winner === 'purchases']);
    ($this->fakeOAuth)(function () {
        expect(fn () => ($this->sync)())->toThrow(SandboxOAuthUnavailable::class, SandboxOAuthUnavailable::BUSY);

        return null;
    }, read: function ($request) {
        expect($request->hasHeader('Authorization', 'Bearer stub-new-access'))->toBeTrue();
    });
    if ($winner === 'purchases') {
        expect(app(SuperPdpInvoiceService::class)->fetchInvoices($this->connection)['data'])->toBe([]);
    } else {
        expect(app(SandboxOAuthTokenRefresh::class)->runForWeb($this->owner)['status'])->toBe('refreshed');
    }
    expect(($this->sync)())->toBe(['processed' => 1, 'has_after' => false]);
    Http::assertSentCount($winner === 'purchases' ? 5 : 4);
})->with(['purchases', 'manual']);

it('uses a manual rotation already completed during a rejected GET without exchanging again', function () {
    ($this->enableRefresh)();
    ($this->fakeOAuth)(read: function ($request) {
        if ($request->hasHeader('Authorization', 'Bearer stub-access')) {
            $this->connection->update(['access_token_expires_at' => now()->subMinute()]);
            expect(app(SandboxOAuthTokenRefresh::class)->runForWeb($this->owner)['status'])->toBe('refreshed');

            return Http::response(['error' => 'invalid_token'], 401);
        }
        expect($request->hasHeader('Authorization', 'Bearer stub-new-access'))->toBeTrue();

        return null;
    });
    expect(($this->sync)()['processed'])->toBe(1);
    Http::assertSentCount(5);
});

it('isolates an outgoing rotation from Tricatel and keeps retries idempotent after a failed read', function () {
    ($this->enableRefresh)(['access_token_expires_at' => now()->subMinute()]);
    $otherCompany = Company::forceCreate(['id' => 4, 'user_id' => 4, 'company_name' => 'Tricatel']);
    $other = $otherCompany->superPdpConnection()->create([
        'environment' => 'sandbox', 'oauth_client_id' => 'fixture-client', 'api_url' => 'https://api.superpdp.tech/v1.beta',
        'superpdp_company_id' => 18171, 'directory_identifier' => '000000001',
        'status' => 'connected', 'access_token' => 'other-access', 'refresh_token' => 'other-refresh',
    ]);
    $before = $other->fresh()->getRawOriginal();
    $failed = false;
    ($this->fakeOAuth)(read: function ($request, string $path) use (&$failed) {
        expect($request->hasHeader('Authorization', 'Bearer stub-new-access'))->toBeTrue();
        if ($path === '/v1.beta/invoice_events' && ! $failed) {
            $failed = true;

            return Http::response([], 502);
        }
        if (str_contains($request->url(), 'starting_after_id=1')) {
            return Http::response(['data' => [], 'has_after' => false]);
        }
    });
    expect(fn () => ($this->sync)())->toThrow(RuntimeException::class);
    expect($this->record->fresh()->event_cursor)->toBeNull()
        ->and(($this->sync)()['processed'])->toBe(1)->and(($this->sync)()['processed'])->toBe(0)
        ->and(ElectronicInvoiceStatus::count())->toBe(1)->and($other->fresh()->getRawOriginal())->toBe($before);
    Http::assertSentCount(8);
});

it('shows an eligible invoice locally and hides the button while reading is disabled', function () {
    ($this->enableStatusInterface)(false);
    config(['superpdp_sandbox.outgoing_status_oauth_auto_refresh_enabled' => true]);
    $this->connection->update(['access_token_expires_at' => now()->subMinute(), 'refresh_token' => 'stub-refresh']);
    $this->database->beforeExecuting(fn ($sql) => preg_match('/^\s*select\b/i', $sql) ?: throw new LogicException('No SQL writes during consultation'));
    $this->get(route('invoices.show', $this->invoice))->assertOk()
        ->assertSee('Suivi de la facturation électronique')->assertSee('Identifiant distant SUPER PDP')->assertSee('900')
        ->assertSee('Aucun événement SUPER PDP n’a encore été synchronisé.')
        ->assertDontSee('Dernière synchronisation')->assertDontSee('Synchroniser les statuts');
    ($this->postStatus)()->assertNotFound();
    config(['superpdp_sandbox.outgoing_status_read_enabled' => true]);
    $this->get(route('invoices.show', $this->invoice))->assertOk()->assertSee('Synchroniser les statuts');
    config(['services.superpdp.client_id' => 'different-client']);
    $this->get(route('invoices.show', $this->invoice))->assertOk()
        ->assertDontSee('Identifiant distant SUPER PDP')->assertDontSee('Synchroniser les statuts');
    config(['services.superpdp.client_id' => 'fixture-client']);
    expect($this->connection->fresh()->refresh_token)->toBe('stub-refresh');
    Http::assertNothingSent();

    $this->database->beforeExecuting(function ($sql) {
        if (str_contains($sql, 'SELECT DATABASE()')) {
            throw new RuntimeException('Unexpected local binding failure');
        }
    });
    $this->withoutExceptionHandling();
    expect(fn () => $this->get(route('invoices.show', $this->invoice)))
        ->toThrow(RuntimeException::class, 'Unexpected local binding failure');
});

it('shows an uncertain deposit without an action and omits the section for a non-issued invoice', function () {
    ($this->enableStatusInterface)();
    $this->record->forceFill(['status' => 'unknown'])->save();
    $this->attempt->update(['status' => 'unknown']);
    $this->get(route('invoices.show', $this->invoice))->assertOk()
        ->assertSee('Résultat du dépôt incertain')->assertDontSee('Synchroniser les statuts')
        ->assertDontSee('Identifiant distant SUPER PDP');
    ($this->postStatus)()->assertNotFound();
    $this->invoice->forceFill(['document_status' => 'draft'])->save();
    $this->get(route('invoices.show', $this->invoice))->assertOk()
        ->assertDontSee('Suivi de la facturation électronique');
    ($this->postStatus)()->assertNotFound();
    Http::assertNothingSent();
});

it('does not offer status synchronization for an issued invoice with no deposit register', function () {
    ($this->enableStatusInterface)();
    $this->attempt->delete();
    $this->record->delete();
    $this->get(route('invoices.show', $this->invoice))->assertOk()
        ->assertDontSee('Suivi de la facturation électronique')->assertDontSee('Synchroniser les statuts');
    ($this->postStatus)()->assertNotFound();
    Http::assertNothingSent();
});

it('keeps the history local and blocks synchronization while the timestamp migration is pending', function () {
    ($this->enableStatusInterface)();
    $this->database->unprepared('ALTER TABLE electronic_invoices DROP COLUMN last_status_sync_at');
    $this->get(route('invoices.show', $this->invoice))->assertOk()
        ->assertSee('Historique SUPER PDP')->assertDontSee('Synchroniser les statuts')->assertDontSee('Dernière synchronisation');
    ($this->postStatus)()->assertSessionHas('error', 'Synchronisation des statuts temporairement indisponible.');
    Http::assertNothingSent();
});

it('synchronizes from an explicit POST and displays local events with original messages', function (bool $refresh) {
    ($this->enableStatusInterface)();
    if ($refresh) {
        ($this->enableRefresh)(['access_token_expires_at' => now()->subMinute()]);
    }
    $before = $this->invoice->fresh()->getRawOriginal();
    $attempt = $this->attempt->fresh()->getRawOriginal();
    $page = fn () => Http::response(['data' => [
        ($this->event)(1, 'fr:205'),
        array_replace(($this->event)(2, 'fr:999'), ['status_text' => '<message original>']),
        ($this->event)(3, 'fr:212', '2026-11-09T10:00:00Z'),
    ], 'has_after' => false]);
    if ($refresh) {
        ($this->fakeOAuth)(read: function ($request, $path) use ($page) {
            expect($request->hasHeader('Authorization', 'Bearer stub-new-access'))->toBeTrue();

            return $path === '/v1.beta/invoice_events' ? $page() : null;
        });
    } else {
        ($this->fake)($page);
    }

    ($this->postStatus)(['provider_invoice_id' => 999])->assertStatus(303)->assertRedirect(route('invoices.show', $this->invoice))
        ->assertSessionHas('success', 'Synchronisation terminée. 3 nouveaux événements.');
    $this->get(route('invoices.show', $this->invoice))->assertOk()
        ->assertSee('Dernière synchronisation')->assertSee('Approuvée')->assertSee('fr:999')
        ->assertSee('Paiement déclaré')->assertSee('Non payée')
        ->assertSee('<message original>')->assertDontSee('<message original>', false)
        ->assertDontSee('Aucun événement SUPER PDP n’a encore été synchronisé.');
    expect($this->record->fresh()->last_status_sync_at)->not->toBeNull()
        ->and($this->record->fresh()->event_cursor)->toBe(3)
        ->and($this->invoice->fresh()->getRawOriginal())->toBe($before)
        ->and($this->attempt->fresh()->getRawOriginal())->toBe($attempt)
        ->and($this->invoice->payments()->count())->toBe(0);
    Http::assertSentCount($refresh ? 4 : 2);
})->with([false, true]);

it('returns an empty successful sync with a real local timestamp', function () {
    ($this->enableStatusInterface)();
    ($this->fake)(fn () => Http::response(['data' => [], 'has_after' => false]));
    ($this->postStatus)()->assertSessionHas('success', 'Aucun nouvel événement SUPER PDP.');
    expect($this->record->fresh()->last_status_sync_at)->not->toBeNull()
        ->and(ElectronicInvoiceStatus::count())->toBe(0);
    Http::assertSentCount(2);
});

it('limits a POST to three validated pages and resumes at the saved cursor', function () {
    ($this->enableStatusInterface)();
    $cursors = [];
    ($this->fake)(function (array $query) use (&$cursors) {
        $cursor = (int) ($query['starting_after_id'] ?? 0);
        $cursors[] = $cursor;

        return Http::response(['data' => [($this->event)($cursor + 1)], 'has_after' => $cursor < 3]);
    });
    ($this->postStatus)()->assertSessionHas('success', 'Synchronisation terminée. 3 nouveaux événements. D’autres événements restent à synchroniser.');
    expect($this->record->fresh()->event_cursor)->toBe(3);
    ($this->postStatus)()->assertSessionHas('success', 'Synchronisation terminée. 1 nouvel événement.');
    expect($cursors)->toBe([0, 1, 2, 3])->and($this->record->fresh()->event_cursor)->toBe(4)
        ->and(ElectronicInvoiceStatus::count())->toBe(4);
});

it('reports a busy invoice without an outbound request and retries after release', function () {
    ($this->enableStatusInterface)();
    $key = 'simpledevis:sandbox:outgoing-status:'.$this->invoice->id;
    $this->database->selectOne('SELECT GET_LOCK(?, 0)', [$key]);
    ($this->postStatus)()->assertSessionHas('error', 'Une synchronisation est déjà en cours pour cette facture.');
    Http::assertNothingSent();
    $this->database->selectOne('SELECT RELEASE_LOCK(?)', [$key]);
    ($this->fake)(fn () => Http::response(['data' => [], 'has_after' => false]));
    ($this->postStatus)()->assertSessionHas('success', 'Aucun nouvel événement SUPER PDP.');
});

it('refuses to persist an event page after losing the database session lock', function () {
    ($this->enableStatusInterface)();
    ($this->fake)(function () {
        $this->database->selectOne('SELECT RELEASE_LOCK(?)', ['simpledevis:sandbox:outgoing-status:'.$this->invoice->id]);

        return Http::response(['data' => [($this->event)(1)], 'has_after' => false]);
    });
    ($this->postStatus)()->assertSessionHas('error', 'Synchronisation des statuts temporairement indisponible.');
    expect($this->record->fresh()->event_cursor)->toBeNull()
        ->and($this->record->fresh()->last_status_sync_at)->toBeNull()
        ->and(ElectronicInvoiceStatus::count())->toBe(0);
});

it('preserves the last committed page when another page cannot be read', function () {
    ($this->enableStatusInterface)();
    ($this->fake)(fn ($query) => empty($query['starting_after_id'])
        ? Http::response(['data' => [($this->event)(1)], 'has_after' => true])
        : throw new ConnectionException('DETAIL-PRIVE'));
    ($this->postStatus)()->assertSessionHas('error', 'Synchronisation des statuts temporairement indisponible.');
    expect($this->record->fresh()->event_cursor)->toBe(1)->and($this->record->fresh()->last_status_sync_at)->not->toBeNull()
        ->and(ElectronicInvoiceStatus::count())->toBe(1);
});

it('reports a failed OAuth renewal without exposing details or writing status data', function () {
    ($this->enableStatusInterface)();
    ($this->enableRefresh)(['access_token_expires_at' => now()->subMinute()]);
    ($this->fakeOAuth)(fn () => Http::response(['error' => 'invalid_grant', 'detail' => 'DETAIL-PRIVE'], 400));
    ($this->postStatus)()->assertSessionHas('error', SandboxOAuthUnavailable::RECONNECT);
    expect($this->record->fresh()->last_status_sync_at)->toBeNull()->and($this->record->fresh()->event_cursor)->toBeNull();
    Http::assertSentCount(1);
});

it('requires POST CSRF authentication and ownership before reaching the status transport', function () {
    ($this->enableStatusInterface)();
    $url = route('invoices.sync-electronic-statuses', $this->invoice);
    $this->get($url)->assertStatus(405);
    $this->post($url)->assertStatus(419);
    $this->actingAs($this->other);
    $this->get(route('invoices.show', $this->invoice))->assertForbidden();
    ($this->postStatus)()->assertForbidden();
    auth()->logout();
    $token = str_repeat('b', 40);
    $this->withSession(['_token' => $token])->post($url, ['_token' => $token])->assertRedirect(route('login'));
    Http::assertNothingSent();
});

it('rate limits status synchronization for an authenticated owner', function () {
    ($this->enableStatusInterface)();
    ($this->fake)(fn () => Http::response(['data' => [], 'has_after' => false]));
    for ($i = 0; $i < 3; $i++) {
        ($this->postStatus)()->assertSessionHas('success', 'Aucun nouvel événement SUPER PDP.');
    }
    ($this->postStatus)()->assertStatus(429)->assertHeader('Retry-After');
    Http::assertSentCount(6);
});
