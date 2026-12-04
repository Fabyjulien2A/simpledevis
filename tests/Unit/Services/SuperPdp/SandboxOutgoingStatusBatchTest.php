<?php

use App\Models\Company;
use App\Models\ElectronicInvoice;
use App\Models\ElectronicInvoiceStatus;
use App\Models\Invoice;
use App\Models\User;
use App\Services\SuperPdp\Emission\SandboxOutgoingStatusBatch;
use App\Services\SuperPdp\Emission\SandboxOutgoingStatusBatchRun;
use App\Services\SuperPdp\Emission\SandboxOutgoingStatusStopped;
use App\Services\SuperPdp\Emission\SandboxOutgoingStatusSync;
use App\Services\SuperPdp\SandboxDatabaseIsolation;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Database\ConnectionResolver;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\SQLiteConnection;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Tests\Support\IsolatedEmissionDatabase;
use Tests\TestCase;

uses(TestCase::class, IsolatedEmissionDatabase::class);

beforeEach(function () {
    $this->freezeSecond();
    $this->travelTo(now()->setDate(2026, 11, 29)->setTime(10, 5));
    Http::preventStrayRequests();
    $alias = SandboxDatabaseIsolation::CONNECTION;
    $this->database = new SQLiteConnection(DB::connection()->getPdo(), ':memory:', '', ['name' => $alias]);
    $pdo = $this->database->getPdo();
    $pdo->sqliteCreateFunction('DATABASE', static fn () => SandboxDatabaseIsolation::DATABASE);
    $pdo->sqliteCreateFunction('CONNECTION_ID', static fn () => 1);
    $this->locks = [];
    $pdo->sqliteCreateFunction('GET_LOCK', fn (string $key, int $timeout) => isset($this->locks[$key]) ? 0 : ($this->locks[$key] = 1));
    $pdo->sqliteCreateFunction('IS_USED_LOCK', fn (string $key) => $this->locks[$key] ?? null);
    $pdo->sqliteCreateFunction('RELEASE_LOCK', function (string $key) {
        unset($this->locks[$key]);

        return 1;
    });
    $this->resolver = Model::getConnectionResolver();
    $resolver = new ConnectionResolver([$alias => $this->database]);
    $resolver->setDefaultConnection($alias);
    Model::setConnectionResolver($resolver);
    DB::extend($alias, fn () => $this->database);
    $this->app->instance('env', 'sandbox');
    config([
        'app.env' => 'sandbox', 'database.default' => $alias,
        'database.connections' => [$alias => ['driver' => 'mysql', 'database' => SandboxDatabaseIsolation::DATABASE]],
        'services.superpdp.environment' => 'sandbox', 'services.superpdp.api_url' => 'https://api.superpdp.tech/v1.beta',
        'services.superpdp.client_id' => 'fixture-client', 'services.superpdp.client_secret' => 'fixture-secret',
        'services.superpdp.token_url' => 'https://api.superpdp.tech/oauth2/token',
        'services.superpdp.sandbox_identity' => ['company_id' => 3, 'number_scheme' => 'sandbox', 'number' => '000000002'],
        'superpdp_sandbox.outgoing_status_read_enabled' => true,
        'superpdp_sandbox.outgoing_status_oauth_auto_refresh_enabled' => true,
    ]);
    $this->defaultEnabled = config('superpdp_sandbox.outgoing_status_auto_sync_enabled');
    config(['superpdp_sandbox.outgoing_status_auto_sync_enabled' => true]);
    $this->runBatch = fn () => app(SandboxOutgoingStatusBatch::class)->run();
    $this->timings = fn () => $this->database->table('sandbox_outgoing_status_invoices');
    $this->control = fn () => $this->database->table('sandbox_outgoing_status_control')->find(1);
    $this->connections = fn () => $this->database->table('sandbox_outgoing_status_connections');
    $this->pages = [];
    $this->fixtures = [];
    $this->addInvoice = function (int $owner = 3, array $attributes = []) {
        $user = User::find($owner) ?? User::factory()->create(['id' => $owner]);
        $company = Company::find($owner) ?? Company::forceCreate(['id' => $owner, 'user_id' => $owner,
            'company_name' => $owner === 3 ? 'Burger Queen' : 'Tricatel']);
        $provider = $owner === 3 ? 18172 : 18171;
        $connection = $company->superPdpConnection()->first() ?? $company->superPdpConnection()->create([
            'environment' => 'sandbox', 'oauth_client_id' => 'fixture-client', 'api_url' => 'https://api.superpdp.tech/v1.beta',
            'superpdp_company_id' => $provider, 'directory_identifier' => $owner === 3 ? '000000002' : '000000001',
            'access_token' => "fixture-access-$owner", 'refresh_token' => "fixture-refresh-$owner",
            'access_token_expires_at' => now()->addHour(), 'status' => 'connected', 'reception_enabled' => false,
        ]);
        $client = $user->clients()->first() ?? $user->clients()->create(['company_name' => 'Fixture client']);
        $invoice = Invoice::forceCreate(['user_id' => $owner, 'client_id' => $client->id, 'invoice_number' => (string) Str::uuid(),
            'date' => '2026-11-01', 'document_status' => 'issued', 'status' => 'non_payee']);
        $id = 900 + $invoice->id;
        $record = ElectronicInvoice::forceCreate($attributes + [
            'invoice_id' => $invoice->id, 'status' => 'accepted', 'dispatch_key' => 'superpdp:'.$invoice->id,
            'environment' => 'sandbox', 'execution_mode' => 'sandbox', 'sent_at' => now(),
            'provider_company_id' => $provider, 'provider_invoice_id' => $id, 'provider_binding_key' => "sandbox:$provider:$id",
            'cii_sha256' => str_repeat('a', 64),
        ]);
        $attempt = $record->attempts()->create(['number' => 1, 'status' => 'accepted', 'reference' => (string) Str::uuid(),
            'provider_invoice_id' => $id, 'cii_sha256' => str_repeat('a', 64), 'history' => [], 'finished_at' => now()]);

        return $this->fixtures[$id] = (object) compact('id', 'user', 'connection', 'invoice', 'record', 'attempt');
    };
    $this->event = fn (int $remote, int $id, string $status = 'fr:203') => [
        'id' => $id, 'invoice_id' => $remote, 'status_code' => $status, 'status_text' => 'Private fixture event',
        'created_at' => '2026-11-01T10:00:00Z',
    ];
    $this->fake = function (?Closure $events = null, ?Closure $other = null) {
        Http::fake(function ($request) use ($events, $other) {
            expect(parse_url($request->url(), PHP_URL_HOST))->toBe('api.superpdp.tech');
            $path = parse_url($request->url(), PHP_URL_PATH);
            $override = $other?->__invoke($request, $path);
            if ($override !== null) {
                return $override;
            }
            expect($request->method())->toBe('GET');
            if (preg_match('~^/v1.beta/invoices/(\d+)$~', $path, $match)) {
                $fixture = $this->fixtures[(int) $match[1]];

                return Http::response(['id' => $fixture->id, 'company_id' => $fixture->record->provider_company_id,
                    'direction' => 'out', 'external_id' => $fixture->attempt->reference]);
            }
            expect($path)->toBe('/v1.beta/invoice_events');
            parse_str(parse_url($request->url(), PHP_URL_QUERY), $query);
            $id = (int) $query['invoice_id'];
            $this->pages[] = [$id, (int) ($query['starting_after_id'] ?? 0), (int) $query['limit']];

            return $events?->__invoke($id, (int) ($query['starting_after_id'] ?? 0))
                ?? Http::response(['data' => [], 'has_after' => false]);
        });
    };
});

afterEach(function () {
    Model::setConnectionResolver($this->resolver);
});

it('registers the sandbox task five minutes after each inbound slot and is disabled by default', function () {
    $event = collect(app(Schedule::class)->events())->sole(fn ($event) => str_contains($event->command, 'superpdp:sync-outgoing-statuses'));
    expect($this->defaultEnabled)->toBeFalse()
        ->and($event->expression)->toBe('5,20,35,50 * * * *')
        ->and($event->command)->toContain('--env=sandbox')
        ->and($event->filtersPass($this->app))->toBeTrue();
    config(['superpdp_sandbox.outgoing_status_auto_sync_enabled' => false]);
    expect($event->filtersPass($this->app))->toBeFalse();
    $this->artisan('superpdp:sync-outgoing-statuses')->expectsOutput('Suivi sortant automatique désactivé.')->assertSuccessful();
    config(['superpdp_sandbox.outgoing_status_auto_sync_enabled' => true, 'superpdp_sandbox.outgoing_status_read_enabled' => false]);
    expect($event->filtersPass($this->app))->toBeFalse();
    $this->artisan('superpdp:sync-outgoing-statuses')->assertSuccessful();
    expect(($this->timings)()->count())->toBe(0);
    Http::assertNothingSent();
});

it('isolates the outgoing pilot across two Windows slots with a due Laravel canary', function () {
    $others = [($this->addInvoice)(3), ($this->addInvoice)(4)];
    $target = ($this->addInvoice)(3);
    $snapshots = array_map(fn ($fixture) => [$fixture->invoice->fresh()->getAttributes(), $fixture->record->fresh()->getAttributes()], $others);
    config([
        'superpdp_sandbox.outgoing_status_pilot_enabled' => true,
        'superpdp_sandbox.outgoing_status_pilot_invoice_id' => (string) $target->invoice->id,
    ]);
    $canaryRan = false;
    app(Schedule::class)->call(function () use (&$canaryRan) {
        $canaryRan = true;
    })->everyMinute();
    ($this->fake)(fn (int $remote, int $cursor) => Http::response([
        'data' => $cursor === 0 ? [($this->event)($remote, 1)] : [], 'has_after' => false,
    ]));
    $this->travelTo(now()->setTime(10, 0));
    $this->artisan('superpdp:sync-outgoing-statuses --pilot-scheduled')->expectsOutputToContain('pilot_outside_slot')->assertSuccessful();
    Http::assertNothingSent();
    foreach ([5, 20] as $minute) {
        $this->travelTo(now()->setTime(10, $minute));
        $this->artisan('superpdp:sync-outgoing-statuses --pilot-scheduled')->expectsOutputToContain('1 terminée')->assertSuccessful();
        expect($target->record->fresh()->last_status_sync_at->toDateTimeString())->toBe(now()->toDateTimeString());
    }
    Http::assertSentCount(4);
    expect($canaryRan)->toBeFalse()
        ->and($this->pages)->toBe([[$target->id, 0, 100], [$target->id, 1, 100]])
        ->and(ElectronicInvoiceStatus::count())->toBe(1)
        ->and(($this->timings)()->pluck('electronic_invoice_id')->all())->toBe([$target->record->id])
        ->and(($this->control)()->last_company_id)->toBe(0)
        ->and(array_map(fn ($fixture) => [$fixture->invoice->fresh()->getAttributes(), $fixture->record->fresh()->getAttributes()], $others))
        ->toBe($snapshots);
});

it('refuses missing, malformed and ineligible pilot IDs in both entry points without falling back', function (mixed $value, string $reason) {
    ($this->addInvoice)();
    $pending = ($this->addInvoice)(3, ['status' => 'pending']);
    config([
        'superpdp_sandbox.outgoing_status_pilot_enabled' => true,
        'superpdp_sandbox.outgoing_status_pilot_invoice_id' => $value === 'pending' ? $pending->invoice->id : $value,
    ]);
    foreach (['', ' --pilot-scheduled'] as $option) {
        $this->artisan('superpdp:sync-outgoing-statuses'.$option)->expectsOutputToContain($reason)->assertFailed();
    }
    Http::assertNothingSent();
    expect(($this->timings)()->count())->toBe(0)->and(($this->control)()->last_company_id)->toBe(0);
})->with([
    [null, 'pilot_invalid'], ['', 'pilot_invalid'], ['0', 'pilot_invalid'], ['-1', 'pilot_invalid'],
    ['1.0', 'pilot_invalid'], ['1e0', 'pilot_invalid'], [' 1', 'pilot_invalid'], [true, 'pilot_invalid'],
    ['999999999999999999999999', 'pilot_invalid'], [999, 'pilot_ineligible'], ['pending', 'pilot_ineligible'],
]);

it('requires a pilot even when broad sync is enabled and scopes direct console synchronization', function () {
    $other = ($this->addInvoice)();
    $target = ($this->addInvoice)();
    $this->artisan('superpdp:sync-outgoing-statuses --pilot-scheduled')->expectsOutputToContain('pilot_invalid')->assertFailed();
    Http::assertNothingSent();
    config([
        'superpdp_sandbox.outgoing_status_pilot_enabled' => true,
        'superpdp_sandbox.outgoing_status_pilot_invoice_id' => $target->invoice->id,
    ]);
    expect(fn () => app(SandboxOutgoingStatusSync::class)->synchronizeFromConsole($other->invoice->id))
        ->toThrow(SandboxOutgoingStatusStopped::class);
    ($this->fake)();
    $this->artisan('superpdp:sync-outgoing-statuses')->expectsOutputToContain('1 terminée')->assertSuccessful();
    $this->artisan('superpdp:sync-outgoing-statuses')->expectsOutputToContain('pilot_not_due')->assertSuccessful();
    expect(array_column($this->pages, 0))->toBe([$target->id]);
    Http::assertSentCount(2);
});

it('rechecks pilot scope and eligibility under the invoice lock', function (bool $changeTarget) {
    $target = ($this->addInvoice)();
    $other = ($this->addInvoice)();
    config([
        'superpdp_sandbox.outgoing_status_pilot_enabled' => true,
        'superpdp_sandbox.outgoing_status_pilot_invoice_id' => $target->invoice->id,
    ]);
    $this->database->getPdo()->sqliteCreateFunction('GET_LOCK', function (string $key, int $timeout) use ($target, $other, $changeTarget) {
        if ($key !== SandboxOutgoingStatusBatchRun::LOCK) {
            if ($changeTarget) {
                config(['superpdp_sandbox.outgoing_status_pilot_invoice_id' => $other->invoice->id]);
            } else {
                $target->attempt->update(['status' => 'unknown']);
            }
        }

        return $this->locks[$key] = 1;
    });
    $this->artisan('superpdp:sync-outgoing-statuses')->expectsOutputToContain($changeTarget ? 'pilot_scope' : 'pilot_ineligible')->assertFailed();
    Http::assertNothingSent();
    expect(($this->timings)()->count())->toBe(0)->and($this->locks)->toBe([]);
})->with([true, false]);

it('stops the pilot before the next remote read if its scope changes', function (string $afterPath) {
    $target = ($this->addInvoice)();
    $other = ($this->addInvoice)();
    config([
        'superpdp_sandbox.outgoing_status_pilot_enabled' => true,
        'superpdp_sandbox.outgoing_status_pilot_invoice_id' => $target->invoice->id,
    ]);
    if ($afterPath === '/oauth2/token') {
        $target->connection->update(['access_token_expires_at' => now()->subMinute()]);
    }
    ($this->fake)(other: function ($request, string $path) use ($afterPath, $target, $other) {
        if ($path === str_replace('{id}', $target->id, $afterPath)) {
            config(['superpdp_sandbox.outgoing_status_pilot_invoice_id' => $other->invoice->id]);
        }

        return $path === '/oauth2/token'
            ? Http::response(['access_token' => 'fixture-new-access', 'refresh_token' => 'fixture-new-refresh', 'expires_in' => 3600])
            : null;
    });
    $this->artisan('superpdp:sync-outgoing-statuses --pilot-scheduled')->expectsOutputToContain('pilot_scope')->assertFailed();
    Http::assertSentCount(1);
    expect(ElectronicInvoiceStatus::count())->toBe(0)->and(($this->timings)()->count())->toBe(0);
})->with(['/v1.beta/invoices/{id}', '/oauth2/token']);

it('refuses scopes and missing schema before HTTP', function (string $case) {
    ($this->addInvoice)();
    $exit = 1;
    match ($case) {
        'not sandbox' => (function () use (&$exit) {
            $this->app->instance('env', 'production');
            $exit = 0;
        })(),
        'SQL database' => $this->database->getPdo()->sqliteCreateFunction('DATABASE', static fn () => 'other_database'),
        'SQL connection' => config(['database.default' => 'sqlite']),
        'provider' => config(['services.superpdp.environment' => 'production']),
        'no state schema' => $this->database->getSchemaBuilder()->drop('sandbox_outgoing_status_control'),
        'occupied guard' => $this->actingAs(User::findOrFail(3)),
    };
    $this->artisan('superpdp:sync-outgoing-statuses')->assertExitCode($exit);
    Http::assertNothingSent();
})->with(['not sandbox', 'SQL database', 'SQL connection', 'provider', 'no state schema', 'occupied guard']);

it('rotates fairly between companies across runs and limits each run to its invoice budget', function () {
    $a = collect(range(1, 5))->map(fn () => ($this->addInvoice)(3));
    $b = collect(range(1, 2))->map(fn () => ($this->addInvoice)(4));
    ($this->fake)();
    config(['superpdp_sandbox.outgoing_status_auto_sync.invoices' => 1]);
    $this->artisan('superpdp:sync-outgoing-statuses')->assertSuccessful();
    expect(($this->control)()->last_company_id)->toBe(3);
    expect(($this->runBatch)()['attempted'])->toBe(1)->and(($this->control)()->last_company_id)->toBe(4);
    config(['superpdp_sandbox.outgoing_status_auto_sync.invoices' => 3]);
    expect(($this->runBatch)()['completed'])->toBe(3);
    expect(array_column($this->pages, 0))->toBe([$a[0]->id, $b[0]->id, $a[1]->id, $b[1]->id, $a[2]->id]);
    expect(auth()->id())->toBeNull();
});

it('processes five invoices by default and fills the next due slot after a late start', function () {
    $this->travel(85)->seconds();
    $invoices = collect(range(1, 6))->map(fn () => ($this->addInvoice)(3));
    ($this->fake)();
    expect(($this->runBatch)())->toMatchArray(['attempted' => 5, 'completed' => 5])
        ->and(array_column($this->pages, 0))->toBe($invoices->take(5)->pluck('id')->all())
        ->and(($this->timings)()->distinct()->pluck('next_attempt_at')->all())->toBe(['2026-11-29 10:20:00']);
    $this->travelTo(now()->setTime(10, 20));
    expect(($this->runBatch)()['attempted'])->toBe(5);
});

it('filters deposits and latest attempts and rejects malformed bindings before HTTP', function () {
    ($this->addInvoice)(3, ['status' => 'unknown']);
    ($this->addInvoice)(3, ['status' => 'pending']);
    ($this->addInvoice)(3, ['environment' => 'production']);
    $superseded = ($this->addInvoice)(3);
    $superseded->attempt->replicate()->forceFill(['number' => 2, 'status' => 'unknown', 'reference' => (string) Str::uuid()])->save();
    $duplicate = ($this->addInvoice)(3);
    ElectronicInvoice::forceCreate(['invoice_id' => $duplicate->invoice->id]);
    ($this->addInvoice)(3, ['dispatch_key' => 'foreign']);
    $broken = ($this->addInvoice)(3);
    $broken->attempt->update(['reference' => str_repeat('x', 36)]);
    $valid = ($this->addInvoice)(4);
    ($this->fake)();
    expect(($this->runBatch)())->toMatchArray(['attempted' => 2, 'completed' => 1, 'failed' => 1])
        ->and(array_column($this->pages, 0))->toBe([$valid->id])
        ->and(($this->timings)()->where('electronic_invoice_id', $broken->record->id)->value('failures'))->toBe(1);
    Http::assertSentCount(2);
});

it('bounds the pages, resumes the committed cursor at the next pass and applies the recent interval', function () {
    $invoice = ($this->addInvoice)();
    ($this->fake)(fn (int $remote, int $cursor) => Http::response([
        'data' => [($this->event)($remote, $cursor + 1)], 'has_after' => $cursor < 4,
    ]));
    ($this->runBatch)();
    expect($this->pages)->toBe([[$invoice->id, 0, 100], [$invoice->id, 1, 100], [$invoice->id, 2, 100]])
        ->and($invoice->record->fresh()->event_cursor)->toBe(3)
        ->and(($this->timings)()->value('next_attempt_at'))->toBe(now()->toDateTimeString());
    config(['superpdp_sandbox.outgoing_status_auto_sync.page_size' => 20]);
    ($this->runBatch)();
    expect(array_slice($this->pages, 3))->toBe([[$invoice->id, 3, 20], [$invoice->id, 4, 20]])
        ->and($invoice->record->fresh()->event_cursor)->toBe(5)
        ->and(ElectronicInvoiceStatus::count())->toBe(5)
        ->and(($this->timings)()->value('next_attempt_at'))->toBe(now()->addMinutes(15)->toDateTimeString())
        ->and(($this->runBatch)()['attempted'])->toBe(0);
});

it('keeps monitoring old invoices at the stable and collected intervals', function (string $status, int $minutes) {
    $fixture = ($this->addInvoice)(3, ['sent_at' => now()->subDays(7), 'business_status' => $status]);
    ($this->fake)();
    ($this->runBatch)();
    expect(($this->timings)()->value('next_attempt_at'))->toBe(now()->addMinutes($minutes)->toDateTimeString());
    $this->travel($minutes)->minutes();
    $fixture->connection->update(['access_token_expires_at' => now()->addHour()]);
    expect(($this->runBatch)()['completed'])->toBe(1)
        ->and($fixture->invoice->fresh()->status)->toBe('non_payee')
        ->and($fixture->invoice->payments()->count())->toBe(0);
})->with([['fr:210', 180], ['fr:212', 1440]]);

it('rejects an oversized page and respects a configured page count on the next pass', function () {
    $fixture = ($this->addInvoice)();
    config(['superpdp_sandbox.outgoing_status_auto_sync.pages' => 1, 'superpdp_sandbox.outgoing_status_auto_sync.page_size' => 1]);
    $oversized = true;
    ($this->fake)(function (int $remote, int $cursor) use (&$oversized) {
        $events = [($this->event)($remote, $cursor + 1)];
        if ($oversized) {
            $oversized = false;
            $events[] = ($this->event)($remote, $cursor + 2);
        }

        return Http::response(['data' => $events, 'has_after' => true]);
    });
    expect(($this->runBatch)()['failed'])->toBe(1)->and($fixture->record->fresh()->event_cursor)->toBeNull();
    $this->travel(15)->minutes();
    expect(($this->runBatch)()['completed'])->toBe(1)->and($fixture->record->fresh()->event_cursor)->toBe(1)
        ->and($this->pages)->toBe([[$fixture->id, 0, 1], [$fixture->id, 0, 1]]);
});

it('preserves completed pages, separates temporary failures and continues with other companies', function (string $kind) {
    Log::spy();
    $a = ($this->addInvoice)(3);
    $b = ($this->addInvoice)(4);
    config(['superpdp_sandbox.outgoing_status_auto_sync.retry_max_minutes' => 20]);
    ($this->fake)(function (int $remote, int $cursor) use ($a, $kind) {
        if ($remote === $a->id && $cursor === 0) {
            return Http::response(['data' => [($this->event)($remote, 1)], 'has_after' => true]);
        }
        if ($remote === $a->id) {
            return match ($kind) {
                'server' => Http::response(['message' => 'PRIVATE'], 503),
                'timeout' => throw new ConnectionException('request timed out: PRIVATE'),
                'transport' => throw new ConnectionException('connection refused: PRIVATE'),
            };
        }

        return Http::response(['data' => [], 'has_after' => false]);
    });
    expect(($this->runBatch)())->toMatchArray(['attempted' => 2, 'completed' => 1, 'failed' => 1])
        ->and(array_column($this->pages, 0))->toBe([$a->id, $a->id, $b->id])
        ->and($a->record->fresh()->event_cursor)->toBe(1)
        ->and(ElectronicInvoiceStatus::count())->toBe(1);
    $row = ($this->timings)()->where('electronic_invoice_id', $a->record->id)->first();
    expect($row->failures)->toBe(1)->and($row->next_attempt_at)->toBe(now()->addMinutes(15)->toDateTimeString());
    $this->travel(15)->minutes();
    ($this->runBatch)();
    $row = ($this->timings)()->where('electronic_invoice_id', $a->record->id)->first();
    expect($row->failures)->toBe(2)->and($row->next_attempt_at)->toBe(now()->addMinutes(20)->toDateTimeString());
    Log::shouldHaveReceived('warning')->twice()->with('Suivi sortant sandbox différé.', [
        'reason' => $kind, 'company_id' => 3, 'invoice_id' => $a->invoice->id,
        'connection_id' => $a->connection->id, 'quota_until' => null,
    ]);
})->with(['server', 'timeout', 'transport']);

it('persists the quota pause across runs and shares it with a manual synchronization', function (?string $header, int $seconds) {
    $this->travelTo(now()->setDate(2026, 11, 29)->setTime(10, 0));
    $a = ($this->addInvoice)(3);
    $b = ($this->addInvoice)(4);
    $throttle = true;
    ($this->fake)(function () use (&$throttle, $header) {
        if ($throttle) {
            $throttle = false;

            return Http::response(['message' => 'PRIVATE'], 429, $header === null ? [] : ['Retry-After' => $header]);
        }

        return Http::response(['data' => [], 'has_after' => false]);
    });
    expect(($this->runBatch)())->toMatchArray(['attempted' => 1, 'stop' => 'quota'])
        ->and(($this->control)()->quota_until)->toBe(now()->addSeconds($seconds)->toDateTimeString())
        ->and(($this->runBatch)())->toMatchArray(['attempted' => 0, 'stop' => 'quota']);
    $this->actingAs($b->user);
    expect(fn () => app(SandboxOutgoingStatusSync::class)->synchronize($b->user, $b->record))
        ->toThrow(\App\Services\SuperPdp\Emission\SandboxOutgoingStatusFailure::class);
    auth()->forgetUser();
    Http::assertSentCount(2);
    $this->travel($seconds)->seconds();
    expect(($this->runBatch)()['completed'])->toBe(2)
        ->and(array_column($this->pages, 0))->toBe([$a->id, $b->id, $a->id]);
})->with([['180', 180], ['Sun, 29 Nov 2026 10:10:00 GMT', 600], ['PRIVATE', 900], [null, 900]]);

it('suspends an OAuth generation after a refused renewal and resumes after a valid reconnect', function () {
    $a = ($this->addInvoice)(3);
    $b = ($this->addInvoice)(4);
    $a->connection->update(['access_token_expires_at' => now()->subMinute()]);
    ($this->fake)(other: function ($request, string $path) {
        expect(auth()->id())->toBeNull();
        if ($path === '/oauth2/token') {
            expect($request->method())->toBe('POST')->and($request['grant_type'])->toBe('refresh_token');

            return Http::response(['error' => 'invalid_grant'], 400);
        }

        return null;
    });
    expect(($this->runBatch)())->toMatchArray(['attempted' => 2, 'completed' => 1, 'failed' => 1])
        ->and(($this->connections)()->count())->toBe(1)
        ->and($a->connection->fresh()->status)->toBe('error')
        ->and(($this->runBatch)()['attempted'])->toBe(0);
    $a->connection->refresh()->update(['status' => 'connected']);
    expect(($this->runBatch)()['attempted'])->toBe(0); // Status alone does not release the rejected generation.
    $a->connection->update(['access_token' => 'fixture-reconnected', 'refresh_token' => 'fixture-new-refresh',
        'access_token_expires_at' => now()->addHour()]);
    expect(($this->runBatch)()['completed'])->toBe(1)
        ->and(array_column($this->pages, 0))->toBe([$b->id, $a->id]);
    Http::assertSentCount(5);
});

it('publishes an OAuth quota pause without replaying the rotating token', function () {
    $a = ($this->addInvoice)(3);
    $b = ($this->addInvoice)(4);
    $a->connection->update(['access_token_expires_at' => now()->subMinute()]);
    ($this->fake)(other: fn ($request, string $path) => $path === '/oauth2/token'
        ? Http::response(['error' => 'PRIVATE'], 429, ['Retry-After' => '120'])
        : null);
    expect(($this->runBatch)())->toMatchArray(['attempted' => 1, 'stop' => 'quota'])
        ->and(($this->control)()->quota_until)->toBe(now()->addMinutes(2)->toDateTimeString())
        ->and($a->connection->fresh()->status)->toBe('error')
        ->and(($this->runBatch)()['stop'])->toBe('quota');
    $this->travel(2)->minutes();
    expect(($this->runBatch)()['completed'])->toBe(1)
        ->and(array_column($this->pages, 0))->toBe([$b->id]);
    Http::assertSentCount(3);
});

it('defers an OAuth exchange if its reserved duration is unavailable and serves other companies', function () {
    $a = ($this->addInvoice)(3);
    $b = ($this->addInvoice)(4);
    $a->connection->update(['access_token_expires_at' => now()->subMinute()]);
    config(['superpdp_sandbox.outgoing_status_auto_sync.seconds' => 55]);
    ($this->fake)();
    expect(($this->runBatch)())->toMatchArray(['attempted' => 2, 'completed' => 1, 'failed' => 0])
        ->and($a->connection->fresh()->status)->toBe('connected')
        ->and(array_column($this->pages, 0))->toBe([$b->id]);
    Http::assertSentCount(2);
});

it('renews through the existing OAuth lock before reading and persists credentials after verification', function () {
    $a = ($this->addInvoice)();
    $a->connection->update(['access_token_expires_at' => now()->subMinute()]);
    ($this->fake)(other: function ($request, string $path) use ($a) {
        expect(auth()->id())->toBeNull();
        if (in_array($path, ['/oauth2/token', '/v1.beta/companies/me'], true)) {
            expect($this->locks['simpledevis:sandbox:oauth:'.$a->connection->id] ?? null)->toBe(1);
        }

        return match ($path) {
            '/oauth2/token' => Http::response(['access_token' => 'fixture-new-access',
                'refresh_token' => 'fixture-new-refresh', 'expires_in' => 3600]),
            '/v1.beta/companies/me' => Http::response(['id' => 18172, 'number_scheme' => 'sandbox',
                'number' => '000000002', 'country' => 'FR', 'env' => 'sandbox']),
            default => null,
        };
    });
    expect(($this->runBatch)()['completed'])->toBe(1)
        ->and($this->locks)->toBe([])
        ->and($a->connection->fresh()->refresh_token)->toBe('fixture-new-refresh');
    Http::assertSentCount(4);
});

it('rejects overlapping batches, respects an occupied invoice lock and retries after release', function () {
    $fixture = ($this->addInvoice)();
    ($this->fake)();
    $this->locks[SandboxOutgoingStatusBatchRun::LOCK] = 2;
    expect(($this->runBatch)()['stop'])->toBe('busy');
    unset($this->locks[SandboxOutgoingStatusBatchRun::LOCK]);
    $key = 'simpledevis:sandbox:outgoing-status:'.$fixture->invoice->id;
    $this->locks[$key] = 2;
    expect(($this->runBatch)())->toMatchArray(['attempted' => 1, 'completed' => 0]);
    Http::assertNothingSent();
    unset($this->locks[$key]);
    expect(($this->runBatch)()['completed'])->toBe(1)->and($this->locks)->toBe([]);
});

it('stops when the global lock is lost and resumes after interruption without replaying a committed page', function () {
    $fixture = ($this->addInvoice)();
    $interrupted = false;
    ($this->fake)(function (int $remote, int $cursor) use (&$interrupted) {
        if ($cursor === 1 && ! $interrupted) {
            $interrupted = true;
            unset($this->locks[SandboxOutgoingStatusBatchRun::LOCK]);
        }

        return Http::response(['data' => [($this->event)($remote, $cursor + 1)], 'has_after' => $cursor === 0]);
    });
    expect(($this->runBatch)()['stop'])->toBe('lock_lost')
        ->and($fixture->record->fresh()->event_cursor)->toBe(1)
        ->and(ElectronicInvoiceStatus::count())->toBe(1)
        ->and(($this->runBatch)()['completed'])->toBe(1)
        ->and(array_column($this->pages, 1))->toBe([0, 1, 1])
        ->and($fixture->record->fresh()->event_cursor)->toBe(2)
        ->and(ElectronicInvoiceStatus::count())->toBe(2);
});

it('stops before a new request when disabled or out of time during a run', function (string $stop) {
    ($this->addInvoice)();
    if ($stop === 'budget') {
        config(['superpdp_sandbox.outgoing_status_auto_sync.seconds' => 1]);
    }
    ($this->fake)(other: function ($request, string $path) use ($stop) {
        if (str_starts_with($path, '/v1.beta/invoices/')) {
            if ($stop === 'disabled') {
                config(['superpdp_sandbox.outgoing_status_auto_sync_enabled' => false]);
            } else {
                usleep(1_050_000);
            }
        }

        return null;
    });
    expect(($this->runBatch)()['stop'])->toBe($stop)
        ->and($this->pages)->toBe([])
        ->and(ElectronicInvoiceStatus::count())->toBe(0);
    Http::assertSentCount(1);
})->with(['disabled', 'budget']);

it('provides reversible SQLite in-memory scheduling state with cascading dependent rows', function () {
    $fixture = ($this->addInvoice)();
    ($this->fake)();
    ($this->runBatch)();
    $schema = $this->database->getSchemaBuilder();
    expect(($this->timings)()->count())->toBe(1)
        ->and($schema->getForeignKeys('sandbox_outgoing_status_invoices')[0]['on_delete'])->toBe('cascade')
        ->and($schema->getForeignKeys('sandbox_outgoing_status_connections')[0]['on_delete'])->toBe('cascade');
    $migration = require database_path('migrations/2026_11_29_000001_create_sandbox_outgoing_status_schedules.php');
    expect($fixture->record->fresh())->not->toBeNull();
    $migration->down();
    expect($schema->hasTable('sandbox_outgoing_status_control'))->toBeFalse()
        ->and($schema->hasTable('sandbox_outgoing_status_invoices'))->toBeFalse()
        ->and($schema->hasTable('sandbox_outgoing_status_connections'))->toBeFalse()
        ->and($fixture->record->fresh())->not->toBeNull();
    $migration->up();
    expect(($this->control)()->last_company_id)->toBe(0)->and(($this->timings)()->count())->toBe(0);
});
