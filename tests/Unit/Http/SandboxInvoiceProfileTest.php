<?php

use App\Models\Company;
use App\Models\ElectronicInvoice;
use App\Models\ElectronicInvoiceAttempt;
use App\Models\Invoice;
use App\Models\User;
use App\Services\InvoiceExportDataBuilder;
use App\Services\SuperPdp\CiiDocumentChecks;
use App\Services\SuperPdp\CiiPreparationEvidence;
use App\Services\SuperPdp\CiiPreparationRegistry;
use App\Services\SuperPdp\CiiWebPreparationAuthorization;
use App\Services\SuperPdp\Emission\InvoiceEmissionReadiness;
use App\Services\SuperPdp\Emission\SandboxEmissionAuthorization;
use App\Services\SuperPdp\Emission\SandboxSellerEvidence;
use App\Services\SuperPdp\SandboxDatabaseIsolation;
use App\Services\SuperPdp\SandboxCiiPreparationGateway;
use App\Services\SuperPdp\SandboxEvidenceReader;
use App\Services\SuperPdp\SandboxInvoiceEvidence;
use App\Services\SuperPdp\SandboxInvoiceProfile;
use App\Services\SuperPdp\SandboxPartyVerification;
use App\Services\SuperPdp\PreparedCiiArchive;
use App\Services\SuperPdp\SuperPdpInvoicePayloadBuilder;
use App\Services\SuperPdp\Verification\VerificationAuditStore;
use Bluerock\SuperPdp\Requests\Companies\GetCompanyMeRequest;
use Bluerock\SuperPdp\Requests\DirectoryEntries\ListDirectoryEntriesRequest;
use Bluerock\SuperPdp\Requests\Invoices\ConvertInvoiceRequest;
use Bluerock\SuperPdp\Requests\Invoices\CreateInvoiceRequest;
use Bluerock\SuperPdp\Requests\Sessions\GetSessionMeRequest;
use Bluerock\SuperPdp\Requests\ValidationReports\CreateValidationReportRequest;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Request;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\SQLiteConnection;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Saloon\Config;
use Saloon\Enums\Method;
use Saloon\Http\Faking\MockClient;
use Saloon\Http\Faking\MockResponse;
use Saloon\Http\PendingRequest;
use Saloon\Http\Response;
use Saloon\Http\Senders\GuzzleSender;
use Saloon\Repositories\ArrayStore;
use Tests\Support\IsolatedEmissionDatabase;
use Tests\Support\IsolatesSaloonConfig;
use Tests\Support\PreparedCiiFixture;
use Tests\Support\SandboxOwnInvoiceCii;
use Tests\TestCase;

uses(TestCase::class, IsolatedEmissionDatabase::class, IsolatesSaloonConfig::class);

beforeEach(function () {
    $this->setUpIsolatedEmissionDatabase();
    $this->withoutVite();
    Http::preventStrayRequests();
    $this->sdk = MockClient::global([]);
    $this->expectedSdkCalls = 0;
    Storage::fake('invoice_cii');
    Storage::fake('invoice_logos');
    config(['session.driver' => 'array', 'cache.default' => 'array', 'app.debug' => false,
        'services.superpdp.environment' => 'sandbox', 'services.superpdp.client_id' => 'isolated-client',
        'services.superpdp.api_url' => 'https://api.superpdp.tech/v1.beta',
        'services.superpdp.sandbox_identity' => ['company_id' => '3', 'number_scheme' => 'sandbox', 'number' => '000000002'],
        'superpdp_preparation.sandbox_client_id' => 'isolated-client']);
    $this->owner = User::factory()->create(['id' => 3]);
    $this->buyer = User::factory()->create(['id' => 4]);
    $this->actingAs($this->owner);
    foreach ([3 => ['Burger Queen', 18172, '000000002', 1], 4 => ['Tricatel', 18171, '000000001', 2]] as $id => [$name, $provider, $number, $connectionId]) {
        $company = (new Company)->forceFill(['id' => $id, 'user_id' => $id, 'company_name' => $name, 'siret' => null,
            'country_code' => 'FR', 'address' => 'Adresse de test', 'postal_code' => '75001', 'city' => 'Paris', 'vat_regime' => 'subject_to_vat']);
        $company->save();
        $company->superPdpConnection()->create(['id' => $connectionId, 'environment' => 'sandbox',
            'oauth_client_id' => 'isolated-client', 'api_url' => 'https://api.superpdp.tech/v1.beta',
            'superpdp_company_id' => $provider, 'directory_identifier' => $number, 'status' => 'connected',
            'access_token' => 'OFFLINE-ACCESS-'.$id, 'refresh_token' => 'OFFLINE-REFRESH-'.$id, 'access_token_expires_at' => now()->addHour()]);
    }
    $this->client = $this->owner->clients()->create(['client_type' => 'professional', 'company_name' => 'Tricatel',
        'country_code' => 'FR', 'siret' => null, 'address' => 'Adresse client de test', 'postal_code' => '69001', 'city' => 'Lyon']);
    $memory = DB::connection()->getPdo();
    $memory->sqliteCreateFunction('DATABASE', static fn () => SandboxDatabaseIsolation::DATABASE);
    $this->app->instance('env', 'sandbox');
    config(['app.env' => 'sandbox', 'database.default' => SandboxDatabaseIsolation::CONNECTION,
        'database.connections' => [SandboxDatabaseIsolation::CONNECTION => ['driver' => 'mysql', 'host' => 'forbidden.invalid',
            'database' => SandboxDatabaseIsolation::DATABASE, 'username' => SandboxDatabaseIsolation::DATABASE]]]);
    DB::clearResolvedInstance('db');
    $this->app->forgetInstance('db');
    SandboxDatabaseIsolation::install($this->app);
    $manager = app('db');
    $manager->extend('mysql', fn ($configuration) => new SQLiteConnection($memory, $configuration['database'], '',
        $configuration + ['name' => SandboxDatabaseIsolation::CONNECTION]));
    Model::setConnectionResolver($manager);
    foreach ([$this->owner, $this->buyer, $this->client] as $model) {
        $model->setConnection(SandboxDatabaseIsolation::CONNECTION);
    }
    expect($memory->getAttribute(PDO::ATTR_DRIVER_NAME))->toBe('sqlite');
    $this->csrf = str_repeat('s', 40);
    $this->withSession(['_token' => $this->csrf]);
    $this->body = ['_token' => $this->csrf, 'action' => 'issue', 'emission_profile' => SandboxInvoiceProfile::PROFILE,
        'client_id' => $this->client->id, 'date' => '2026-11-15', 'due_date' => '2026-12-15', 'french_business_process_type' => 'S1',
        'items' => [['description' => 'Notre prestation A', 'quantity' => '2.5', 'unit_price_ht' => '40', 'tva_rate' => '20', 'tax_treatment' => 'taxable', 'unit_code' => 'C62'],
            ['description' => 'Notre prestation B', 'quantity' => '4', 'unit_price_ht' => '25', 'tva_rate' => '10', 'tax_treatment' => 'taxable', 'unit_code' => 'C62']]];
    $this->receipt = function ($path, $data, $source = 'live', $token = 'OFFLINE-ACCESS-3') {
        // Synthetic receipts ONLY, never real live evidence or an actual SDK send.
        $url = 'https://api.superpdp.tech/v1.beta/'.$path;
        $pending = $this->createMock(PendingRequest::class);
        $pending->method('getMethod')->willReturn(Method::GET);
        $pending->method('getUrl')->willReturn($url);
        $pending->method('query')->willReturn(new ArrayStore);
        $response = new Response(new GuzzleHttp\Psr7\Response(200, [], json_encode($data)), $pending,
            new Request('GET', $url, ['Authorization' => 'Bearer '.$token]));
        if ($source === 'simulated') {
            $response->setMocked(true);
        }

        return $response;
    };
    $this->evidence = function ($invoice, $source = 'live', $buyerOverride = null) {
        $seller = ['id' => 18172, 'number_scheme' => 'sandbox', 'number' => '000000002', 'env' => 'sandbox', 'country' => 'FR'];
        $buyer = ['id' => 18171, 'number_scheme' => 'sandbox', 'number' => '000000001', 'env' => 'sandbox', 'country' => 'FR', 'formal_name' => 'Tricatel'];
        $entry = ['id' => 9, 'company' => $buyer, 'identifier' => '0225:315143296_18171', 'directory' => 'peppol', 'status' => 'created', 'is_replyto' => false];
        $buyerBody = $buyerOverride ?? ['data' => [$entry]];
        $proof = fn ($path, $data) => SandboxSellerEvidence::fromResponse(($this->receipt)($path, $data, $source));

        return app(SandboxInvoiceEvidence::class)->record($this->owner, $invoice,
            $proof('companies/me', $seller), $proof('oauth2_sessions/me', ['client_id' => 'isolated-client',
                'company_verification_status' => 'verified', 'user_identity_verification_status' => 'verified']),
            $proof('directory_entries', ['data' => [['id' => 8, 'company' => $seller, 'identifier' => '0225:315143296_18172',
                'directory' => 'peppol', 'status' => 'created', 'is_replyto' => false]]]),
            SandboxSellerEvidence::fromResponse(($this->receipt)('directory_entries', $buyerBody, $source, 'OFFLINE-ACCESS-4')));
    };
    $this->webCii = function (): Invoice {
        config(['app.url' => 'http://127.0.0.1:8000', 'superpdp_preparation.web_enabled' => true,
            'superpdp_preparation.live_enabled' => true, 'superpdp_preparation.web_owner_authorization' => true]);
        $this->post(route('invoices.store'), $this->body)->assertSessionHasNoErrors();

        return Invoice::orderByDesc('id')->firstOrFail();
    };
    $this->webCiiProof = function (Invoice $invoice, array $changes = []): array {
        $report = ($this->evidence)($invoice);
        unset($report['audit_reference']);
        $report['checks']['seller_directory'] = $report['checks']['seller_identity'];
        $report['payload_sha256'] = CiiPreparationEvidence::hash(app(SuperPdpInvoicePayloadBuilder::class)->build($invoice));
        $report['expires_at'] = min(array_map(fn ($check) => strtotime($check['observed_at']), $report['checks'])) + 900;
        $report = array_replace_recursive($report, $changes);
        $report['audit_reference'] = app(VerificationAuditStore::class)->storeSandboxParties($this->owner, $invoice, $report);

        return $report;
    };
    $this->publishCii = function ($invoice, $manifest, $xml) {
        $bytes = json_encode($manifest, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        $hash = hash('sha256', $bytes);
        $relative = 'v1/validated/3/'.$invoice->id.'/'.$hash;
        Storage::disk('invoice_cii')->put($relative.'/document.xml', $xml);
        Storage::disk('invoice_cii')->put($relative.'/manifest.json', $bytes);

        return ['reference' => 'invoice-cii/'.$relative, 'manifest_sha256' => $hash, 'cii_sha256' => hash('sha256', $xml)];
    };
    $this->validated = function ($invoice, $report) {
        // Private synthetic fixture ONLY. No real validation/provenance is fabricated by application code.
        $registry = app(CiiPreparationRegistry::class);
        $slot = $registry->reserve($this->owner, $invoice, 'api');
        $binding = $slot['claim']->binding();
        $payload = app(SuperPdpInvoicePayloadBuilder::class)->build($invoice);
        $xml = SandboxOwnInvoiceCii::xml($payload);
        $m = array_intersect_key($binding, array_flip(['user_id', 'invoice_id', 'source_sha256', 'payload_sha256',
            'party_snapshot_sha256', 'emission_context_sha256', 'environment', 'oauth_client_id', 'api_url', 'provider_company_id'])) + [
                'schema_version' => 1, 'mode' => 'validated_private_document', 'provenance' => 'live', 'ready_for_emission' => true,
                'emission_profile' => SandboxInvoiceProfile::PROFILE, 'prepared_at' => now()->toIso8601String(),
                'cii_sha256' => hash('sha256', $xml), 'verification_reference' => $report['audit_reference'],
                'validation' => ['status' => 'passed', 'source' => 'live', 'observed_at' => now()->toIso8601String(),
                    'cii_sha256' => hash('sha256', $xml), 'report' => PreparedCiiFixture::report($xml)],
            ];
        $artifact = ($this->publishCii)($invoice, $m, $xml);
        $registry->complete($this->owner, $invoice, $slot['claim'], $artifact);
        config(['superpdp_emission.http_sandbox_enabled' => true, 'superpdp_emission.sandbox_enabled' => true,
            'superpdp_emission.sandbox_client_id' => 'isolated-client', 'superpdp_emission.authorization' => [
                'approved_by' => 'ISOLATED-FIXTURE', 'approved_at' => now()->timestamp, 'expires_at' => now()->addMinutes(10)->timestamp,
                'user_id' => 3, 'invoice_id' => $invoice->id, 'document_reference' => $artifact['reference'],
                'cii_sha256' => $artifact['cii_sha256'], 'provider_company_id' => 18172, 'environment' => 'sandbox',
                'oauth_client_id' => 'isolated-client', 'api_url' => 'https://api.superpdp.tech/v1.beta',
            ]]);

        return $artifact;
    };
    $this->revalidated = function ($invoice, $case = 'valid') {
        $original = ($this->validated)($invoice, ($this->evidence)($invoice));
        $archive = app(PreparedCiiArchive::class)->readValidated($this->owner, $invoice, $original['reference']);
        $parent = $archive['manifest'];
        $xml = $archive['xml'];
        $this->travel(16)->minutes();
        $proof = ($this->evidence)($invoice);
        unset($proof['audit_reference']);
        $proof += ['cii_archive_reference' => $original['reference'], 'cii_sha256' => $parent['cii_sha256'],
            'payload_sha256' => $parent['payload_sha256']];
        $proof['checks']['seller_directory'] = $proof['checks']['seller_identity'];
        if ($case === 'expiring directory') {
            $proof['checks']['seller_directory']['observed_at'] = now()->subMinutes(14)->toIso8601String();
        }
        foreach ([
            'seller_identity' => [1, 'companies/me'],
            'seller_session' => [1, 'oauth2_sessions/me'],
            'seller_directory' => [1, 'directory_entries'],
            'buyer_destination' => [2, 'directory_entries'],
        ] as $key => [$connectionId, $path]) {
            $buyer = $connectionId === 2;
            $proof['sdk_provenance'][$key] = ['method' => 'GET', 'endpoint' => SandboxEmissionAuthorization::API_URL.'/'.$path,
                'http_status' => 200, 'connection_id' => $connectionId, 'provider_company_id' => $buyer ? 18171 : 18172,
                'credential_sha256' => hash('sha256', $buyer ? 'OFFLINE-ACCESS-4' : 'OFFLINE-ACCESS-3')] + $proof['checks'][$key];
        }
        match ($case) {
            'wrong proof fingerprint' => $proof['cii_sha256'] = str_repeat('a', 64),
            'wrong buyer identity' => $proof['sdk_provenance']['buyer_destination']['provider_company_id'] = 18172,
            'wrong seller credential' => $proof['sdk_provenance']['seller_directory']['credential_sha256'] = str_repeat('a', 64),
            'wrong proof source' => $proof['sdk_provenance']['seller_directory']['source'] = 'simulated',
            'expired directory' => $proof['checks']['seller_directory']['observed_at'] = now()->subMinutes(16)->toIso8601String(),
            default => null,
        };
        $reference = app(VerificationAuditStore::class)->store($this->owner, $invoice, $proof);
        $manifest = array_replace($parent, [
            'revalidated_from' => $original['reference'], 'original_prepared_at' => $parent['prepared_at'],
            'prepared_at' => now()->toIso8601String(), 'verification_reference' => $reference,
        ]);
        $manifest['validation']['observed_at'] = $manifest['prepared_at'];
        match ($case) {
            'foreign parent owner' => $manifest['revalidated_from'] = str_replace('/validated/3/', '/validated/4/', $original['reference']),
            'foreign parent invoice' => $manifest['revalidated_from'] = str_replace('/validated/3/'.$invoice->id.'/', '/validated/3/999/', $original['reference']),
            'wrong parent fingerprint' => $manifest['revalidated_from'] = ($this->publishCii)($invoice,
                array_replace($parent, ['payload_sha256' => str_repeat('a', 64)]), $archive['xml'])['reference'],
            'reused report' => $manifest['verification_reference'] = $parent['verification_reference'],
            'expired validation' => $manifest['validation']['observed_at'] = now()->subMinutes(16)->toIso8601String(),
            'simulated validation' => $manifest['validation']['source'] = 'simulated',
            default => null,
        };
        if ($case === 'different XML bytes') {
            $xml .= "\n";
            $manifest['cii_sha256'] = $manifest['validation']['cii_sha256'] = hash('sha256', $xml);
            $manifest['validation']['report'] = PreparedCiiFixture::report($xml);
        }
        $artifact = ($this->publishCii)($invoice, $manifest, $xml);
        config(['superpdp_emission.authorization' => array_replace(config('superpdp_emission.authorization'), [
            'approved_at' => now()->timestamp, 'expires_at' => now()->addMinutes(10)->timestamp,
            'document_reference' => $artifact['reference'], 'cii_sha256' => $artifact['cii_sha256'],
        ])]);

        return [$original, $artifact];
    };
});

afterEach(function () {
    Http::assertNothingSent();
    $this->sdk->assertSentCount($this->expectedSdkCalls);
    MockClient::destroyGlobal();
    $this->travelBack();
});

it('shows no CII attempt in shared storage with the preparation client unset', function () {
    $invoice = ($this->webCii)();
    Storage::disk('invoice_cii')->makeDirectory('preparation-reservations');
    config(['superpdp_preparation.sandbox_client_id' => null, 'superpdp_preparation.web_enabled' => false,
        'superpdp_preparation.live_enabled' => false]);
    $this->get(route('invoices.electronic-preparation', $invoice))->assertOk()
        ->assertSee('Aucune préparation CII effectuée')->assertDontSee('Préparation interrompue ou résultat incertain');
    expect(Storage::disk('invoice_cii')->allFiles())->toBe([]);
});

it('authorizes conversion and validation for one POST from the latest private report', function (string $case) {
    $this->freezeTime();
    $invoice = ($this->webCii)();
    $before = $invoice->getRawOriginal();
    if ($case === 'oauth deadline') {
        app(SandboxEvidenceReader::class)->connection(3)->update(['access_token_expires_at' => now()->addMinutes(6)]);
    }
    $data = app(InvoiceExportDataBuilder::class)->buildElectronic($invoice);
    $payload = app(SuperPdpInvoicePayloadBuilder::class)->build($invoice);
    $report = ($this->webCiiProof)($invoice, $case === 'evidence deadline' ? ['expires_at' => now()->addMinute()->timestamp] : []);
    $xml = SandboxOwnInvoiceCii::xml($payload);
    $deadline = $case !== 'complete';
    if ($deadline) {
        Config::globalMiddleware()->onResponse(function (Response $response) {
            if ($response->getPendingRequest()->getRequest() instanceof ConvertInvoiceRequest) {
                $this->travel(61)->seconds();
            }
        });
    }
    $this->sdk->addResponses([
        ConvertInvoiceRequest::class => MockResponse::make($xml, 200, ['Content-Type' => 'application/xml']),
        CreateValidationReportRequest::class => MockResponse::make(PreparedCiiFixture::report($xml)),
    ]);
    $url = route('invoices.request-cii-preparation', $invoice);
    $screen = $this->get(route('invoices.electronic-preparation', $invoice))->assertOk()
        ->assertSee('Aucune préparation CII effectuée')->assertSee($url);
    expect($screen->viewData('ciiReadiness')['can_prepare'])->toBeTrue();
    expect(config('superpdp_preparation.authorization'))->toBeNull();
    $this->sdk->assertNothingSent();

    $this->post($url, ['_token' => $this->csrf, 'verification_reference' => 'forged', 'approved_by' => 'browser'])
        ->assertStatus(303)->assertSessionHas('cii_request_status', 'review');
    $this->expectedSdkCalls = $deadline ? 1 : 2;
    $slot = app(CiiPreparationRegistry::class)->consult($this->owner, $invoice);
    expect($slot['state'])->toBe('review_required');
    $package = app(PreparedCiiArchive::class)->read($this->owner, $invoice, $slot['result']['artifact']['reference']);
    expect($package['manifest']['verification_reference'])->toBe($report['audit_reference'])
        ->and($package['manifest']['source_sha256'])->toBe(CiiPreparationEvidence::hash($data))
        ->and($package['manifest']['validation']['source'])->toBe($deadline ? 'not_called' : 'simulated')
        ->and($package['manifest']['ready_for_emission'])->toBeFalse();
    $this->post($url, ['_token' => $this->csrf])->assertStatus(303);
    expect($invoice->fresh()->getRawOriginal())->toBe($before)
        ->and(config('superpdp_preparation.authorization'))->toBeNull()
        ->and(ElectronicInvoiceAttempt::count())->toBe(0);
})->with(['complete', 'evidence deadline', 'oauth deadline']);

it('starts preparation from the invoice without authorizing or reserving dispatch', function () {
    $this->freezeTime();
    $invoice = ($this->webCii)();
    ($this->webCiiProof)($invoice);
    config(['superpdp_emission.http_sandbox_enabled' => true, 'superpdp_emission.http_sandbox_owner_enabled' => true]);
    URL::forceRootUrl(config('app.url'));
    (require database_path('migrations/2026_11_23_000001_create_sandbox_invoice_emission_controls.php'))->up();
    $payload = app(SuperPdpInvoicePayloadBuilder::class)->build($invoice);
    $xml = SandboxOwnInvoiceCii::xml($payload);
    $this->sdk->addResponses([
        ConvertInvoiceRequest::class => MockResponse::make($xml, 200, ['Content-Type' => 'application/xml']),
        CreateValidationReportRequest::class => MockResponse::make(PreparedCiiFixture::report($xml)),
    ]);
    $route = route('invoices.request-electronic-emission', $invoice);
    $this->get(route('invoices.show', $invoice))->assertOk()
        ->assertSee('name="step" value="prepare"', false);
    $this->sdk->assertNothingSent();
    $this->post($route, ['_token' => $this->csrf, 'step' => 'prepare'])->assertStatus(303)
        ->assertSessionHas('emission_request_messages');
    $this->post($route, ['_token' => $this->csrf, 'step' => 'prepare'])->assertStatus(303);
    $this->expectedSdkCalls = 2;

    expect(ElectronicInvoiceAttempt::count())->toBe(0)
        ->and(DB::table('sandbox_invoice_emission_controls')->count())->toBe(0);
});

it('blocks autonomous CII when the private evidence or sandbox prerequisites fail', function (string $case) {
    $this->freezeTime();
    $invoice = ($this->webCii)();
    if ($case === 'uncertain') {
        $slot = app(CiiPreparationRegistry::class)->reserve($this->owner, $invoice, 'api');
        app(CiiPreparationRegistry::class)->uncertain($this->owner, $invoice, $slot['claim']);
    }
    if ($case !== 'missing') {
        $report = ($this->webCiiProof)($invoice, match ($case) {
            'expired' => ['expires_at' => now()->timestamp],
            'payload' => ['payload_sha256' => str_repeat('0', 64)],
            'simulated' => ['checks' => ['seller_directory' => ['verified' => false, 'source' => 'simulated']]],
            'not passed' => ['status' => 'pending_buyer'],
            default => [],
        });
        if ($case === 'integrity') {
            Storage::disk('invoice_cii')->put(substr($report['audit_reference'], strlen('invoice-')), '{}');
        }
    }
    match ($case) {
        'inactive' => config(['superpdp_preparation.live_enabled' => false]),
        'client' => config(['superpdp_preparation.sandbox_client_id' => 'other-client']),
        'database' => $invoice->getConnection()->getPdo()->sqliteCreateFunction('DATABASE', static fn () => 'other-db'),
        'origin' => config(['app.url' => 'https://outside.invalid']),
        default => null,
    };
    $screen = $this->get(route('invoices.electronic-preparation', $invoice))->assertOk();
    if ($case === 'uncertain') {
        $screen->assertSee('Préparation interrompue ou résultat incertain');
        expect($screen->viewData('ciiResult')['state'])->toBe('review');
    } else {
        expect($screen->viewData('ciiReadiness')['can_prepare'])->toBeFalse();
    }
    $screen->assertDontSee(route('invoices.request-cii-preparation', $invoice));
    $this->post(route('invoices.request-cii-preparation', $invoice), ['_token' => $this->csrf, 'verification_reference' => 'forged'])
        ->assertStatus(303)->assertSessionHas('cii_request_status', $case === 'uncertain' ? 'review' : 'refused');
    expect(config('superpdp_preparation.authorization'))->toBeNull()
        ->and(ElectronicInvoiceAttempt::count())->toBe(0);
})->with(['missing', 'expired', 'payload', 'simulated', 'not passed', 'integrity', 'inactive', 'client', 'database', 'origin', 'uncertain']);

it('rejects a request approval for another invoice even when its own proofs pass', function () {
    $invoice = ($this->webCii)();
    $report = ($this->webCiiProof)($invoice);
    $source = app(InvoiceExportDataBuilder::class);
    $builder = app(SuperPdpInvoicePayloadBuilder::class);
    $approval = CiiWebPreparationAuthorization::issue($this->owner, $invoice, $source->buildElectronic($invoice),
        $builder->build($invoice), app(SandboxEvidenceReader::class)->connection(3), $report);
    $other = ($this->webCii)();
    $otherProof = ($this->webCiiProof)($other);
    expect(fn () => SandboxCiiPreparationGateway::forInvoice($this->owner, $other,
        CiiPreparationEvidence::hash($source->buildElectronic($other)), $otherProof['audit_reference'], authorization: $approval))
        ->toThrow(RuntimeException::class, 'son périmètre a changé');
    expect(config('superpdp_preparation.authorization'))->toBeNull();
});

it('verifies a new sandbox invoice through separate seller and signed buyer actions', function (string $outcome) {
    $this->freezeTime();
    $this->post(route('invoices.store'), $this->body)->assertSessionHasNoErrors();
    $invoice = Invoice::sole();
    $original = $invoice->getRawOriginal();
    $seller = route('invoices.sandbox-parties.seller', $invoice);
    $page = route('invoices.electronic-preparation', $invoice);
    $this->app->bind(ValidateCsrfToken::class, fn ($app) => new class($app, $app['encrypter']) extends ValidateCsrfToken
    {
        protected function runningUnitTests()
        {
            return false;
        }
    });
    $calls = [];
    $this->partialMock(SandboxEvidenceReader::class, function ($mock) use (&$calls, $outcome) {
        $mock->shouldReceive('read')->andReturnUsing(function ($request, $connection, $check) use (&$calls, $outcome) {
            $check();
            $owner = $connection->company_id;
            expect(auth()->id())->toBe($owner);
            expect($connection->access_token)->toBe('OFFLINE-ACCESS-'.$owner);
            $calls[] = [$owner, $request::class];
            if ($owner === 4 && $outcome === 'timeout') {
                throw new RuntimeException('REMOTE-SECRET');
            }
            $identity = ['id' => $owner === 3 ? 18172 : 18171, 'number_scheme' => 'sandbox',
                'number' => $owner === 3 ? '000000002' : '000000001', 'env' => 'sandbox', 'country' => 'FR',
                'formal_name' => $owner === 3 ? 'Burger Queen' : 'Tricatel'];
            [$path, $body] = match ($request::class) {
                GetCompanyMeRequest::class => ['companies/me', $identity],
                GetSessionMeRequest::class => ['oauth2_sessions/me', ['client_id' => 'isolated-client',
                    'company_verification_status' => 'verified', 'user_identity_verification_status' => 'verified']],
                ListDirectoryEntriesRequest::class => ['directory_entries', ['data' => [[
                    'id' => 9, 'company' => $identity, 'identifier' => '0225:315143296_'.$identity['id'],
                    'directory' => 'peppol', 'status' => 'created', 'is_replyto' => $owner === 4 && $outcome === 'refused',
                ]]]],
            };

            return SandboxSellerEvidence::fromResponse(($this->receipt)($path, $body, 'live', $connection->access_token));
        });
    });
    $this->get($page)->assertOk()->assertSee('Vérification nécessaire');
    $this->post($seller)->assertStatus(419);
    $this->actingAs($this->buyer)->post($seller, ['_token' => $this->csrf])->assertForbidden();
    $this->actingAs($this->owner)->post($seller, ['_token' => $this->csrf, 'company_id' => 4])
        ->assertStatus(303)->assertRedirect($page);
    $this->get($page)->assertOk()->assertSee('En attente de Tricatel')->assertDontSee('OFFLINE-ACCESS');
    $pending = app(SandboxPartyVerification::class)->sellerStatus($this->owner, $invoice);
    $link = $pending['approval_link'];
    expect($pending['expires_at'])->toBe(now()->addMinutes(15)->timestamp);
    parse_str(parse_url($link, PHP_URL_QUERY), $linkQuery);
    expect($linkQuery['expires'])->toBe((string) $pending['expires_at']);
    $this->get($link)->assertForbidden();
    $this->post($link, ['_token' => $this->csrf])->assertForbidden();

    auth()->logout();
    $this->get($link)->assertRedirect(route('login'));
    $this->actingAs($this->buyer)->get($link)->assertOk()->assertSee('Vérifier la destination Tricatel')
        ->assertDontSee($invoice->invoice_number)->assertDontSee('OFFLINE-ACCESS');
    $this->get($link.'&unexpected=1')->assertForbidden();
    $this->post($link)->assertStatus(419);
    if ($outcome === 'expired') {
        $this->travel(16)->minutes();
        $this->post($link, ['_token' => $this->csrf])->assertForbidden();
    } elseif ($outcome === 'changed') {
        DB::table('invoices')->where('id', $invoice->id)->update(['due_date' => '2026-12-20']);
        $this->get($link)->assertSee('Vérification expirée');
        $this->post($link, ['_token' => $this->csrf])->assertStatus(303);
    } else {
        $this->post($link, ['_token' => $this->csrf])->assertStatus(303)->assertRedirect($link);
        $this->post($link, ['_token' => $this->csrf])->assertStatus(303);
    }

    $this->actingAs($this->owner)->get($page)->assertOk()
        ->assertSee(match ($outcome) {
            'passed' => 'Vérification réussie',
            'expired', 'changed' => 'Vérification expirée',
            default => 'Erreur de vérification',
        })->assertDontSee('REMOTE-SECRET')->assertDontSee('OFFLINE-ACCESS')->assertDontSee('payload_sha256');
    $report = app(VerificationAuditStore::class)->latestSandboxParties($this->owner, $invoice);
    expect($calls)->toBe(array_merge([
        [3, GetCompanyMeRequest::class], [3, GetSessionMeRequest::class], [3, ListDirectoryEntriesRequest::class],
    ], in_array($outcome, ['expired', 'changed'], true) ? [] : [[4, ListDirectoryEntriesRequest::class]]));
    expect($report['status'])->toBe(match ($outcome) {
        'passed' => 'passed', 'expired', 'changed' => 'pending_buyer', 'timeout' => 'error', default => 'refused',
    })->and(json_encode($report))->not->toContain('OFFLINE-ACCESS', 'REMOTE-SECRET');
    expect(ElectronicInvoice::count())->toBe(0)->and(ElectronicInvoiceAttempt::count())->toBe(0);
    expect(config('superpdp_preparation.authorization'))->toBeNull();
    expect(config('superpdp_emission.authorization'))->toBeNull();
    if ($outcome === 'passed') {
        $data = app(InvoiceExportDataBuilder::class)->buildElectronic($invoice);
        $connection = app(SandboxEvidenceReader::class)->connection(3);
        expect(app(CiiPreparationEvidence::class)->assess($this->owner, $invoice, $data, $connection, $report['audit_reference'])['live'])
            ->toBeTrue();
    }
    if ($outcome !== 'changed') {
        expect($invoice->fresh()->getRawOriginal())->toBe($original);
    }
})->with(['passed', 'expired', 'changed', 'timeout', 'refused']);

it('rate limits verification and refuses drafts without sending to SUPER PDP', function () {
    $this->post(route('invoices.store'), array_replace($this->body, ['action' => 'draft']))->assertSessionHasNoErrors();
    $invoice = Invoice::sole();
    $url = route('invoices.sandbox-parties.seller', $invoice);
    for ($attempt = 0; $attempt < 3; $attempt++) {
        $this->post($url, ['_token' => $this->csrf])->assertNotFound();
    }
    $this->post($url, ['_token' => $this->csrf])->assertStatus(429);
});

it('fails closed when sandbox OAuth context is wrong or an SDK receipt is simulated', function (string $case) {
    $this->post(route('invoices.store'), $this->body)->assertSessionHasNoErrors();
    $invoice = Invoice::sole();
    $url = route('invoices.sandbox-parties.seller', $invoice);
    if ($case === 'production') {
        $this->app->instance('env', 'production');
        $this->post($url, ['_token' => $this->csrf])->assertForbidden();

        return;
    }
    if ($case === 'client') {
        DB::table('superpdp_connections')->where('id', 1)->update(['oauth_client_id' => 'foreign-client']);
    } else {
        $this->sdk->addResponse(MockResponse::make(['id' => 18172], 200), GetCompanyMeRequest::class);
        $this->expectedSdkCalls = 1;
    }
    $this->post($url, ['_token' => $this->csrf])->assertStatus(303)->assertSessionHas('sandbox_parties_error');
    $this->get(route('invoices.electronic-preparation', $invoice))->assertSee('Erreur de vérification')
        ->assertDontSee('En attente de Tricatel')->assertDontSee('Vérification réussie');
})->with(['production', 'client', 'simulated']);

it('preserves the sandbox documentary buyer diagnostic without inventing replyto values', function ($classification, $expectedStatus, $expectedReason) {
    $this->post(route('invoices.store'), $this->body)->assertSessionHasNoErrors();
    $invoice = Invoice::sole();
    $before = $invoice->getRawOriginal();
    $entry = ['id' => 9, 'company' => ['id' => 18171, 'number_scheme' => 'sandbox', 'number' => '000000001',
        'env' => 'sandbox', 'country' => 'FR', 'formal_name' => 'Tricatel'],
        'identifier' => '0225:315143296_18171', 'directory' => 'peppol', 'status' => 'created',
        'access_token' => 'REMOTE-SECRET', 'refresh_token' => 'REMOTE-REFRESH'];
    if ($classification !== 'absent') {
        $entry['is_replyto'] = $classification;
    }
    $report = ($this->evidence)($invoice, 'live', ['data' => [$entry]]);
    $private = app(VerificationAuditStore::class)->read($this->owner, $invoice, $report['audit_reference']);
    $assessment = $private['checks']['buyer_destination']['assessment'];
    expect($assessment['status'])->toBe($expectedStatus)->and($assessment['reason'])->toBe($expectedReason)
        ->and($private['checks']['buyer_destination']['status'])->toBe($expectedStatus === 'matched' ? 'passed' : 'refused')
        ->and($private['status'])->toBe($expectedStatus === 'matched' ? 'passed' : 'refused')
        ->and(json_encode($private))->not->toContain('REMOTE-SECRET', 'REMOTE-REFRESH', 'OFFLINE-ACCESS', 'OFFLINE-REFRESH')
        ->and($invoice->fresh()->getRawOriginal())->toBe($before);
    if ($classification !== false && $classification !== true) {
        expect($assessment['classification_diagnostic']['field_present'])->toBe($classification !== 'absent')
            ->and($assessment['classification_diagnostic']['value_type'])->toBe($classification === 'absent' ? 'absent' : get_debug_type($classification))
            ->and($assessment['classification_diagnostic'])->not->toHaveKey('value');
    } else {
        expect($assessment)->not->toHaveKey('classification_diagnostic');
    }
})->with([
    'absent' => ['absent', 'matched', 'sandbox_documentary_destination'],
    'null' => [null, 'unavailable', 'replyto_classification_missing'],
    'sensitive malformed classification' => ['REMOTE-SECRET', 'unavailable', 'replyto_classification_missing'],
    'replyto' => [true, 'refused', 'technical_replyto_address'],
    'qualified' => [false, 'matched', 'sandbox_documentary_destination'],
]);

it('requires the Tricatel list credentials and sandbox runtime for documentary buyer evidence', function ($case) {
    $connection = Company::findOrFail(4)->superPdpConnection()->sole();
    $path = $case === 'endpoint' ? 'companies/me' : 'directory_entries';
    $proof = SandboxSellerEvidence::fromResponse(($this->receipt)($path, ['data' => []], 'live',
        $case === 'seller token' ? 'OFFLINE-ACCESS-3' : 'OFFLINE-ACCESS-4'));
    if ($case === 'connection') {
        $connection->id = 1;
    }
    if ($case === 'production') {
        $this->app->instance('env', 'production');
        expect(fn () => app(SandboxInvoiceEvidence::class)->assessBuyer($proof, $connection))
            ->toThrow(\Symfony\Component\HttpKernel\Exception\HttpException::class);
        return;
    }
    $result = app(SandboxInvoiceEvidence::class)->assessBuyer($proof, $connection);
    expect($result['status'])->not->toBe('matched')->and($result)->not->toHaveKey('qualification_documentaire_sandbox');
})->with(['seller token', 'endpoint', 'connection', 'production']);

it('records documentary qualification only while leaving CII and emission authorization closed', function () {
    $this->post(route('invoices.store'), $this->body)->assertSessionHasNoErrors();
    $invoice = Invoice::sole();
    $before = $invoice->getRawOriginal();
    $configuration = config('superpdp_preparation');
    $emission = config('superpdp_emission');
    DB::connection()->beforeExecuting(function ($sql) {
        if (! preg_match('/^\s*select\b/i', $sql)) {
            throw new RuntimeException('Documentary qualification must not write SQL.');
        }
    });
    $entry = ['id' => 59580, 'company' => ['id' => 18171, 'number_scheme' => 'sandbox', 'number' => '000000001',
        'env' => 'sandbox', 'country' => 'FR', 'formal_name' => 'Tricatel'],
        'identifier' => '0225:315143296_18171', 'directory' => 'peppol', 'status' => 'created'];
    $report = ($this->evidence)($invoice, 'live', ['data' => [$entry]]);
    $assessment = $report['checks']['buyer_destination']['assessment'];
    expect($report['checks']['buyer_destination']['status'])->toBe('passed')
        ->and($assessment['qualification_documentaire_sandbox'])->toBe('passed')
        ->and($assessment['basis'])->toBe('directory_list_contract')
        ->and($assessment['replyto_classification'])->toBe('undetermined')
        ->and($assessment['classification_diagnostic']['field_present'])->toBeFalse()
        ->and($assessment['delivery_verified'])->toBeFalse()
        ->and($assessment['ready_for_emission'])->toBeFalse()
        ->and($assessment)->not->toHaveKey('is_replyto')
        ->and($report['ready_for_emission'])->toBeFalse()->and($report['emission_ready'])->toBeFalse();
    $sellerConnection = Company::findOrFail(3)->superPdpConnection()->sole();
    $data = app(InvoiceExportDataBuilder::class)->buildElectronic($invoice);
    expect(app(CiiPreparationEvidence::class)->assess($this->owner, $invoice, $data, $sellerConnection,
        $report['audit_reference'])['live'])->toBeTrue();
    expect(fn () => app(\App\Services\SuperPdp\CiiPreparationGuards::class)->authorization(3, $invoice->id,
        CiiPreparationEvidence::hash($data), $report['audit_reference'], $sellerConnection, 'isolated-client', true))
        ->toThrow(RuntimeException::class);
    expect(config('superpdp_preparation'))->toBe($configuration)->and(config('superpdp_emission'))->toBe($emission)
        ->and($invoice->fresh()->getRawOriginal())->toBe($before);
});

it('reuses passed seller checks from a refused buyer report only within the original validity and context', function () {
    $this->post(route('invoices.store'), $this->body)->assertSessionHasNoErrors();
    $invoice = Invoice::sole();
    $report = ($this->evidence)($invoice, 'live', ['data' => []]);
    $data = app(InvoiceExportDataBuilder::class)->buildElectronic($invoice);
    $connection = Company::findOrFail(3)->superPdpConnection()->sole();
    $service = app(SandboxInvoiceEvidence::class);
    $reuse = fn ($candidate) => $service->reusableSellerChecks($invoice, $data, $connection, $candidate);
    expect($report['status'])->toBe('refused')
        ->and($reuse($report))->toBe(array_intersect_key($report['checks'], array_flip(['seller_identity', 'seller_session'])));
    $rotated = $report;
    $rotated['oauth_credential_sha256'] = str_repeat('a', 64);
    expect(fn () => $reuse($rotated))->toThrow(RuntimeException::class);
    $simulated = $report;
    $simulated['checks']['seller_identity']['source'] = 'simulated';
    expect(fn () => $reuse($simulated))->toThrow(RuntimeException::class);
    $old = $report;
    $old['checks']['seller_session']['observed_at'] = now()->subMinutes(16)->toIso8601String();
    expect(fn () => $reuse($old))->toThrow(RuntimeException::class);
    $this->travel(16)->minutes();
    expect(fn () => $reuse($report))->toThrow(RuntimeException::class);
    $this->travelBack();
});

it('refreshes the sandbox summary before finalization without French legal requirements or writes', function () {
    $body = $this->body;
    $body['items'] = [$body['items'][0]];
    $body['items'][0]['quantity'] = '1';
    $body['items'][0]['unit_price_ht'] = '100';
    // No SIRET, VAT number or French legal mentions on these sandbox parties.
    $this->mock(\App\Services\SuperPdp\SuperPdpEmissionEligibilityDiagnostic::class)
        ->shouldNotReceive('preview');
    DB::connection()->beforeExecuting(function ($sql) {
        if (! preg_match('/^\s*select\b/i', $sql)) {
            throw new RuntimeException('Le récapitulatif sandbox doit rester en lecture seule.');
        }
    });
    $this->get(route('invoices.create'))->assertOk()
        ->assertSee('data-summary-refresh', false)->assertSee('invoice-finalization-summary.js');
    $this->withHeaders(['Accept' => 'application/json', 'X-Requested-With' => 'XMLHttpRequest']);
    $this->post(route('invoices.electronic-summary'), $body)->assertOk()
        ->assertSee('Sandbox SUPER PDP')->assertSee(SandboxInvoiceProfile::NOTICE)
        ->assertSee('Burger Queen')->assertSee('Tricatel')
        ->assertSee('100.00')->assertSee('20.00')->assertSee('120.00')
        ->assertDontSee('Informations à corriger')->assertDontSee('SIRET')
        ->assertDontSee('Indemnité de recouvrement')->assertDontSee('Pénalités de retard')
        ->assertViewHas('summary', fn ($summary) => $summary['sandbox'] && $summary['errors'] === []);
    $body['items'][0]['quantity'] = '2';
    $this->post(route('invoices.electronic-summary'), $body)->assertOk()->assertSee('240.00');
    $body['items'][0]['quantity'] = 'invalid';
    $this->post(route('invoices.electronic-summary'), $body)->assertOk()
        ->assertSee('Informations à corriger')->assertSee('Indisponible');
    $body['due_date'] = '2020-01-01';
    $this->post(route('invoices.electronic-summary'), $body)
        ->assertUnprocessable()->assertJsonValidationErrors('due_date');
    expect(Invoice::count())->toBe(0);
});

it('rejects the sandbox summary outside its authorized runtime', function () {
    $this->app->instance('env', 'production');
    config(['app.env' => 'production']);
    $this->postJson(route('invoices.electronic-summary'), $this->body)
        ->assertUnprocessable()->assertJsonValidationErrors('emission_profile');
});

it('saves an incomplete sandbox draft and displays its editable summary without diagnosing a frozen document', function () {
    // Match Burger Queen's real sandbox profile: documentary details not entered yet.
    Company::findOrFail(3)->update(['address' => null, 'postal_code' => null, 'city' => null,
        'country_code' => null, 'vat_regime' => null, 'payment_terms' => null]);
    $this->mock(\App\Services\SuperPdp\SuperPdpEmissionEligibilityDiagnostic::class)
        ->shouldNotReceive('diagnose');
    $this->mock(SuperPdpInvoicePayloadBuilder::class, function ($mock) {
        $mock->shouldNotReceive('build');
        $mock->shouldNotReceive('buildFromData');
        $mock->shouldNotReceive('buildSandboxFromData');
    });
    $body = $this->body;
    $body['action'] = 'draft';
    $body['items'] = [$body['items'][0]];
    $body['items'][0]['quantity'] = '1';
    $body['items'][0]['unit_price_ht'] = '100';
    $this->post(route('invoices.store'), $body)->assertSessionHasNoErrors();
    $draft = Invoice::sole();
    $body['notes'] = 'Modification enregistrée depuis le formulaire';
    $this->put(route('invoices.update', $draft), $body)->assertSessionHasNoErrors()
        ->assertRedirect(route('invoices.show', $draft));
    $draft->refresh();
    expect($draft->isDraft())->toBeTrue()
        ->and($draft->party_snapshot)->toBeNull()->and($draft->emission_context)->toBeNull()
        ->and($draft->invoice_number)->toBeNull()->and($draft->notes)->toBe($body['notes'])
        ->and($draft->subtotal_ht)->toBe('100.00')->and($draft->total_tva)->toBe('20.00')
        ->and($draft->total_ttc)->toBe('120.00');
    $before = $draft->getRawOriginal();
    $this->get(route('invoices.show', $draft))->assertOk()
        ->assertSee('Facture mise à jour avec succès.')
        ->assertSee('Burger Queen')->assertSee('Tricatel')->assertSee('120.00')
        ->assertSee('Le brouillon est enregistré et reste modifiable.')
        ->assertDontSee('Le profil Sandbox SUPER PDP exige ses parties autorisées')
        ->assertViewHas('emissionDiagnostic', null)
        ->assertViewHas('finalizationSummary', fn ($summary) => $summary['sandbox']);
    expect($draft->fresh()->getRawOriginal())->toBe($before);
});

it('lists every missing seller documentary field and finalizes only after they are entered', function () {
    Company::findOrFail(3)->update(['address' => null, 'postal_code' => null, 'city' => null,
        'country_code' => null, 'vat_regime' => null]);
    $body = $this->body;
    $body['action'] = 'draft';
    $body['french_business_process_type'] = 'B1';
    $body['items'] = [$body['items'][0]];
    $body['items'][0]['quantity'] = '1';
    $body['items'][0]['unit_price_ht'] = '100';
    $this->post(route('invoices.store'), $body)
        ->assertSessionHasNoErrors();
    $draft = Invoice::sole();
    $before = $draft->getRawOriginal();
    $this->from(route('invoices.show', $draft))
        ->post(route('invoices.finalize', $draft), ['_token' => $this->csrf])
        ->assertSessionHasErrors(['seller.address', 'seller.postal_code', 'seller.city', 'seller.country_code', 'vat_regime']);
    expect($draft->fresh()->getRawOriginal())->toBe($before)
        ->and($draft->isDraft())->toBeTrue()->and($draft->party_snapshot)->toBeNull()
        ->and($draft->emission_context)->toBeNull()->and($draft->invoice_number)->toBeNull();
    $this->get(route('invoices.show', $draft))->assertOk()
        ->assertSee('Paramètres entreprise')->assertSee('adresse postale')->assertSee('code postal')
        ->assertSee('ville')->assertSee('pays')->assertSee('Régime de TVA non renseigné')
        ->assertDontSee('Le profil Sandbox SUPER PDP exige ses parties autorisées');
    Company::findOrFail(3)->update(['address' => 'Adresse de test', 'postal_code' => '75001',
        'city' => 'Paris', 'country_code' => 'FR', 'vat_regime' => 'subject_to_vat']);
    $this->post(route('invoices.finalize', $draft), ['_token' => $this->csrf])->assertSessionHasNoErrors();
    $draft->refresh();
    expect($draft->isIssued())->toBeTrue()->and($draft->emission_context['invoice_id'])->toBe($draft->id)
        ->and($draft->party_snapshot)->not->toBeNull()->and($draft->invoice_number)->toStartWith('SBX-');
    expect(app(SuperPdpInvoicePayloadBuilder::class)->build($draft)['totals']['total_with_vat'])->toBe('120.00');
});

it('keeps draft editing then freezes only stored data under a separate fresh test reference', function () {
    $this->post(route('invoices.store'), array_replace($this->body, ['action' => 'draft']))->assertSessionHasNoErrors();
    $invoice = Invoice::sole();
    $edited = $this->body;
    $edited['items'][0]['quantity'] = '3';
    $this->put(route('invoices.update', $invoice), $edited)->assertSessionHasNoErrors();
    $this->post(route('invoices.finalize', $invoice), ['_token' => $this->csrf])->assertSessionHasNoErrors();
    $invoice->refresh();
    $before = $invoice->getRawOriginal();
    $payload = app(SuperPdpInvoicePayloadBuilder::class)->build($invoice);
    Company::findOrFail(3)->update(['address' => 'Changed profile address']);
    $this->client->update(['address' => 'Changed client address']);
    expect(app(SuperPdpInvoicePayloadBuilder::class)->build($invoice))->toBe($payload);
    $this->put(route('invoices.update', $invoice), $edited)->assertForbidden();
    $this->post(route('invoices.finalize', $invoice), ['_token' => $this->csrf])->assertSessionHas('error');
    expect($invoice->fresh()->getRawOriginal())->toBe($before);
    $this->post(route('invoices.store'), $this->body)->assertSessionHasNoErrors();
    expect(Invoice::count())->toBe(2)->and(Invoice::orderByDesc('id')->first()->invoice_number)->not->toBe($invoice->invoice_number);
});

it('refuses production direct HTTP requests and access to a sandbox document', function () {
    $this->post(route('invoices.store'), $this->body)->assertSessionHasNoErrors();
    $invoice = Invoice::sole();
    $before = $invoice->getRawOriginal();
    $this->app->instance('env', 'production');
    $this->get(route('invoices.create'))->assertOk()->assertDontSee('value="'.SandboxInvoiceProfile::PROFILE.'"', false);
    $this->post(route('invoices.store'), $this->body)->assertSessionHasErrors('emission_profile');
    foreach (['invoices.show', 'invoices.electronic-preparation', 'invoices.edit'] as $route) {
        $this->get(route($route, $invoice))->assertForbidden();
    }
    $this->post(route('invoices.finalize', $invoice), ['_token' => $this->csrf])->assertForbidden();
    $this->post(route('invoices.request-cii-preparation', $invoice), ['_token' => $this->csrf])->assertForbidden();
    $this->post(route('invoices.request-electronic-emission', $invoice), ['_token' => $this->csrf])->assertForbidden();
    $this->app->instance('env', 'sandbox');
    expect($invoice->fresh()->getRawOriginal())->toBe($before);
});

it('requires the exact owner company client and provider bindings', function ($case) {
    match ($case) {
        'owner' => $this->actingAs($this->buyer),
        'client' => $this->client->update(['company_name' => 'Other']),
        'legal identifier' => Company::findOrFail(3)->update(['siret' => '73282932000074']),
        'provider' => Company::findOrFail(3)->superPdpConnection()->update(['superpdp_company_id' => 18171]),
    };
    $response = $this->post(route('invoices.store'), $this->body);
    if (in_array($case, ['owner', 'client'], true)) {
        $response->assertSessionHasErrors();
    } else {
        $response->assertForbidden();
    }
    expect(Invoice::count())->toBe(0);
})->with(['owner', 'client', 'legal identifier', 'provider']);

it('does not relax the French profile and ignores browser supplied frozen data or approvals', function () {
    $this->post(route('invoices.store'), array_replace($this->body, ['emission_profile' => 'fr_b2b_380_eur']))->assertSessionHasErrors();
    expect(Invoice::count())->toBe(0);
    $this->post(route('invoices.store'), $this->body + ['party_snapshot' => ['seller' => ['siret' => 'FAKE']],
        'emission_context' => ['approved' => true], 'authorization' => ['enabled' => true]])->assertSessionHasNoErrors();
    $invoice = Invoice::sole();
    expect($invoice->party_snapshot['seller']['siret'])->toBeNull()
        ->and($invoice->emission_context['profile'])->toBe(SandboxInvoiceProfile::PROFILE)
        ->and(config('superpdp_emission.authorization'))->toBeNull();
});

it('keeps CII HTTP and the French directory closed without scoped server evidence or authorization', function () {
    $this->post(route('invoices.store'), $this->body)->assertSessionHasNoErrors();
    $invoice = Invoice::sole();
    $before = $invoice->getRawOriginal();
    $this->post(route('invoices.request-cii-preparation', $invoice), ['_token' => $this->csrf])->assertStatus(303);
    $this->post(route('invoices.verify-destination', $invoice), ['_token' => $this->csrf])->assertStatus(422);
    expect(Storage::disk('invoice_cii')->allFiles())->toBe([])
        ->and($invoice->fresh()->getRawOriginal())->toBe($before)
        ->and(DB::table('electronic_invoice_attempts')->count())->toBe(0);
});

it('uses the existing sandbox CII checks for the exact frozen own lines and totals', function () {
    $this->post(route('invoices.store'), $this->body)->assertSessionHasNoErrors();
    $invoice = Invoice::sole();
    $payload = app(SuperPdpInvoicePayloadBuilder::class)->build($invoice);
    $xml = SandboxOwnInvoiceCii::xml($payload);
    app(CiiDocumentChecks::class)->assertInvoiceMatches($xml, $payload, $invoice);
    expect(fn () => app(CiiDocumentChecks::class)->assertInvoiceMatches(
        str_replace($invoice->invoice_number, 'SANDBOX-PREPARATION-BQ-TRICATEL', $xml), $payload, $invoice))->toThrow(RuntimeException::class);
});

it('records only typed sandbox proofs and rejects French forged stale or rotated evidence', function ($case) {
    $this->post(route('invoices.store'), $this->body)->assertSessionHasNoErrors();
    $invoice = Invoice::sole();
    $report = ($this->evidence)($invoice, $case === 'simulated' ? 'simulated' : 'live');
    $data = app(InvoiceExportDataBuilder::class)->buildElectronic($invoice);
    $connection = Company::findOrFail(3)->superPdpConnection()->sole();
    if (in_array($case, ['French kind', 'stale', 'wrong invoice'], true)) {
        match ($case) {
            'French kind' => $report['kind'] = 'ordinary',
            'stale' => $report['checked_at'] = now()->subMinutes(16)->toIso8601String(),
            'wrong invoice' => $report['source_sha256'] = str_repeat('a', 64),
        };
        unset($report['audit_reference']);
        $report['audit_reference'] = app(VerificationAuditStore::class)->store($this->owner, $invoice, $report);
    }
    if ($case === 'rotated token') {
        $connection->update(['access_token' => 'ROTATED-OFFLINE']);
    }
    $assess = fn () => app(CiiPreparationEvidence::class)->assess($this->owner, $invoice, $data, $connection, $report['audit_reference']);
    if (in_array($case, ['live', 'simulated'], true)) {
        expect($assess()['live'])->toBe($case === 'live');
    } else {
        expect($assess)->toThrow(RuntimeException::class);
    }
})->with(['live', 'simulated', 'French kind', 'stale', 'wrong invoice', 'rotated token']);

it('runs HTTP conversion and validation through the existing reservation once and keeps mocked CII non emitting', function () {
    $this->post(route('invoices.store'), $this->body)->assertSessionHasNoErrors();
    $invoice = Invoice::sole();
    $before = $invoice->getRawOriginal();
    $report = ($this->evidence)($invoice);
    $data = app(InvoiceExportDataBuilder::class)->buildElectronic($invoice);
    $payload = app(SuperPdpInvoicePayloadBuilder::class)->build($invoice);
    $xml = SandboxOwnInvoiceCii::xml($payload);
    config(['superpdp_preparation.web_enabled' => true, 'superpdp_preparation.live_enabled' => true,
        'superpdp_preparation.authorization' => ['approved_by' => 'ISOLATED-FIXTURE', 'approved_at' => now()->timestamp,
            'expires_at' => now()->addMinutes(10)->timestamp, 'user_id' => 3, 'invoice_id' => $invoice->id,
            'source_sha256' => CiiPreparationEvidence::hash($data), 'verification_reference' => $report['audit_reference'],
            'environment' => 'sandbox', 'oauth_client_id' => 'isolated-client', 'api_url' => 'https://api.superpdp.tech/v1.beta', 'provider_company_id' => 18172]]);
    $this->sdk->addResponses([
        ConvertInvoiceRequest::class => MockResponse::make($xml, 200, ['Content-Type' => 'application/xml']),
        CreateValidationReportRequest::class => MockResponse::make(PreparedCiiFixture::report($xml)),
    ]);
    $this->post(route('invoices.request-cii-preparation', $invoice), ['_token' => $this->csrf])->assertStatus(303)->assertSessionHas('cii_request_status', 'review');
    $this->expectedSdkCalls = 2;
    $slot = app(CiiPreparationRegistry::class)->consult($this->owner, $invoice);
    expect($slot['state'])->toBe('review_required')->and($slot['result']['status'])->toBe('prepared_simulation');
    $this->get(route('invoices.show', $invoice))->assertOk()->assertSee('Le CII disponible provient d’une simulation.');
    $this->post(route('invoices.request-cii-preparation', $invoice), ['_token' => $this->csrf])->assertStatus(303);
    expect($invoice->fresh()->getRawOriginal())->toBe($before)->and(DB::table('electronic_invoice_attempts')->count())->toBe(0);
});

it('uses OutgoingEmission for this new test profile and never duplicates accepted refused or uncertain SDK deposits', function ($outcome) {
    $this->post(route('invoices.store'), $this->body)->assertSessionHasNoErrors();
    $invoice = Invoice::sole();
    $before = $invoice->getRawOriginal();
    $artifact = ($this->validated)($invoice, ($this->webCiiProof)($invoice));
    $result = app(CiiPreparationRegistry::class)->consult($this->owner, $invoice);
    $download = $this->get(route('invoices.cii-download', [$invoice, $result['reservation_id']]))->assertOk();
    $xml = $download->getContent();
    $this->get(route('invoices.show', $invoice))->assertOk()->assertSee('Ce bouton réserve une tentative.')->assertDontSee($artifact['reference']);
    $this->post(route('invoices.request-electronic-emission', $invoice), ['_token' => $this->csrf, 'step' => 'reserve',
        'document_reference' => 'untrusted', 'cii_sha256' => str_repeat('0', 64)])->assertStatus(303);
    $grant = session('emission_confirmation.'.$invoice->id);
    $attempt = ElectronicInvoiceAttempt::sole();
    expect($attempt->reference)->toBe($grant['uuid'])->not->toBe($invoice->invoice_number)
        ->and($attempt->transport_started_at)->toBeNull()
        ->and(ElectronicInvoice::sole()->document_reference)->toBe($artifact['reference']);
    $this->sdk->assertNothingSent();
    $this->sdk->addResponses([CreateInvoiceRequest::class => function ($pending) use ($outcome, $attempt, $artifact, $xml) {
        expect(DB::transactionLevel())->toBe(0)->and($attempt->fresh()->transport_started_at)->not->toBeNull()
            ->and($pending->query()->get('external_id'))->toBe($attempt->reference)
            ->and($pending->body()->all())->toBe($xml)
            ->and(hash('sha256', $pending->body()->all()))->toBe($artifact['cii_sha256']);

        return match ($outcome) {
            'accepted' => MockResponse::make(['id' => 999, 'company_id' => 18172, 'direction' => 'out',
                'external_id' => $attempt->reference, 'created_at' => now()->toIso8601String()]),
            'rejected' => MockResponse::make(['http_status_code' => 400, 'message' => 'Refused'], 400),
            'unknown' => MockResponse::make([], 503),
        };
    }]);
    $body = ['_token' => $this->csrf, 'step' => 'confirm', 'confirm_emission' => '1',
        'attempt_reference' => $grant['uuid'], 'confirmation_token' => $grant['token']];
    $this->post(route('invoices.request-electronic-emission', $invoice), $body)->assertStatus(303);
    $this->post(route('invoices.request-electronic-emission', $invoice), $body)->assertStatus(303);
    $this->expectedSdkCalls = 1;
    expect($attempt->fresh()->status)->toBe($outcome)->and(ElectronicInvoiceAttempt::count())->toBe(1)
        ->and($invoice->fresh()->getRawOriginal())->toBe($before);
    $this->get(route('invoices.show', $invoice))->assertOk()->assertSee(SandboxInvoiceProfile::NOTICE);
})->with(['accepted', 'rejected', 'unknown']);

it('selects the exact approved revalidation of the CII recorded in the preparation journal', function () {
    $this->post(route('invoices.store'), $this->body)->assertSessionHasNoErrors();
    $invoice = Invoice::sole();
    [$original, $revalidated] = ($this->revalidated)($invoice);
    $registry = app(CiiPreparationRegistry::class);
    expect($registry->consult($this->owner, $invoice)['result']['artifact']['reference'])->toBe($original['reference']);
    $files = collect(Storage::disk('invoice_cii')->allFiles())
        ->mapWithKeys(fn ($file) => [$file => hash_file('sha256', Storage::disk('invoice_cii')->path($file))])->all();
    config(['superpdp_preparation.sandbox_client_id' => null, 'superpdp_preparation.web_enabled' => false]);

    $inspection = $this->get(route('invoices.show', $invoice))->assertOk()->viewData('emissionReadiness');
    expect($inspection['document_reference'])->toBe($revalidated['reference'])->and($inspection['can_send'])->toBeTrue();
    $this->post(route('invoices.request-electronic-emission', $invoice), ['_token' => $this->csrf, 'step' => 'reserve',
        'document_reference' => $original['reference']])->assertStatus(303);
    expect(ElectronicInvoice::sole()->document_reference)->toBe($revalidated['reference'])
        ->and(ElectronicInvoiceAttempt::sole()->transport_started_at)->toBeNull();
    expect(collect(Storage::disk('invoice_cii')->allFiles())
        ->mapWithKeys(fn ($file) => [$file => hash_file('sha256', Storage::disk('invoice_cii')->path($file))])->all())->toBe($files);
});

it('refuses a revalidation with stale or mismatched document lineage or qualification', function ($case) {
    $this->post(route('invoices.store'), $this->body)->assertSessionHasNoErrors();
    $invoice = Invoice::sole();
    ($this->revalidated)($invoice, $case);
    $inspection = app(InvoiceEmissionReadiness::class)->inspect($this->owner, $invoice);
    expect($inspection['document_reference'])->toBeNull()->and($inspection['can_send'])->toBeFalse();
    $this->post(route('invoices.request-electronic-emission', $invoice), ['_token' => $this->csrf, 'step' => 'reserve'])->assertStatus(422);
    expect(ElectronicInvoiceAttempt::count())->toBe(0);
})->with(['expired validation', 'simulated validation', 'expired directory', 'foreign parent owner', 'foreign parent invoice',
    'wrong parent fingerprint', 'different XML bytes', 'reused report', 'wrong proof fingerprint', 'wrong buyer identity',
    'wrong seller credential', 'wrong proof source']);

it('reports the exact sandbox preparation or approval blocker without reserving or calling the SDK', function ($case, $group, $message) {
    $this->post(route('invoices.store'), $this->body)->assertSessionHasNoErrors();
    $invoice = Invoice::sole();
    $artifact = ($this->validated)($invoice, ($this->webCiiProof)($invoice));
    $storage = Storage::disk('invoice_cii');
    $result = app(CiiPreparationRegistry::class)->consult($this->owner, $invoice);
    $journalPath = 'preparation-reservations/'.$result['reservation_id'].'.jsonl';
    $archivePath = substr($artifact['reference'], strlen('invoice-cii/'));

    if ($case === 'other archive') {
        $archive = app(PreparedCiiArchive::class)->readValidated($this->owner, $invoice, $artifact['reference']);
        $archive['manifest']['validation']['response_sha256'] = str_repeat('b', 64);
        $other = ($this->publishCii)($invoice, $archive['manifest'], $archive['xml']);
        config(['superpdp_emission.authorization.document_reference' => $other['reference']]);
    }
    match ($case) {
        'no approval' => config(['superpdp_emission.authorization' => null, 'superpdp_emission.sandbox_client_id' => null]),
        'no journal' => $storage->move($journalPath, $journalPath.'.saved'),
        'tampered XML' => $storage->put($archivePath.'/document.xml', '<tampered/>'),
        'other SHA-256' => config(['superpdp_emission.authorization.cii_sha256' => str_repeat('0', 64)]),
        'other OAuth client' => $this->owner->company->superPdpConnection()->update(['oauth_client_id' => 'different-client']),
        default => null,
    };

    $inspection = $this->get(route('invoices.show', $invoice))->assertOk()->assertSee($message)->viewData('emissionReadiness');
    expect($inspection['groups'][$group]['passed'])->toBeFalse()
        ->and($inspection['document_reference'])->toBeNull()->and($inspection['can_send'])->toBeFalse();
    if ($group === 'authorization') {
        expect($inspection['groups']['document']['passed'])->toBeTrue()->and($inspection['groups']['oauth']['passed'])->toBeTrue();
    }
    $this->post(route('invoices.request-electronic-emission', $invoice), ['_token' => $this->csrf, 'step' => 'reserve'])->assertStatus(422);
    expect(ElectronicInvoice::count())->toBe(0)->and(ElectronicInvoiceAttempt::count())->toBe(0);
})->with([
    ['no approval', 'authorization', 'autorisation serveur absente'],
    ['no journal', 'document', 'Aucun résultat CII enregistré'],
    ['tampered XML', 'document', 'Le résultat CII est inaccessible, altéré ou incompatible'],
    ['other archive', 'authorization', 'L’accord opérateur ne correspond pas'],
    ['other SHA-256', 'authorization', 'L’accord opérateur ne correspond pas'],
    ['other OAuth client', 'oauth', 'Une connexion sandbox correspondante'],
]);

it('does not fall back to a fresh preparation when the server reference is absent invalid or expired', function ($case) {
    $this->post(route('invoices.store'), $this->body)->assertSessionHasNoErrors();
    $invoice = Invoice::sole();
    ($this->validated)($invoice, ($this->evidence)($invoice));
    match ($case) {
        'absent' => config(['superpdp_emission.authorization.document_reference' => null]),
        'invalid' => config(['superpdp_emission.authorization.document_reference' => 'invoice-cii/v1/invalid']),
        'expired' => config(['superpdp_emission.authorization.expires_at' => now()->timestamp]),
    };
    $inspection = app(InvoiceEmissionReadiness::class)->inspect($this->owner, $invoice);
    expect($inspection['document_reference'])->toBeNull()->and($inspection['can_send'])->toBeFalse();
    $this->post(route('invoices.request-electronic-emission', $invoice), ['_token' => $this->csrf, 'step' => 'reserve'])->assertStatus(422);
    expect(ElectronicInvoiceAttempt::count())->toBe(0);
})->with(['absent', 'invalid', 'expired']);

it('refuses confirmation when evidence, approval or the preparation result changes after reservation', function ($case) {
    $this->post(route('invoices.store'), $this->body)->assertSessionHasNoErrors();
    $invoice = Invoice::sole();
    [, $revalidated] = ($this->revalidated)($invoice, $case === 'expired proof' ? 'expiring directory' : 'valid');
    $this->post(route('invoices.request-electronic-emission', $invoice), ['_token' => $this->csrf, 'step' => 'reserve'])->assertStatus(303);
    $grant = session('emission_confirmation.'.$invoice->id);
    if ($case === 'expired proof') {
        $this->travel(2)->minutes();
    } elseif ($case === 'missing journal') {
        $result = app(CiiPreparationRegistry::class)->consult($this->owner, $invoice);
        $journalPath = 'preparation-reservations/'.$result['reservation_id'].'.jsonl';
        expect(Storage::disk('invoice_cii')->move($journalPath, $journalPath.'.saved'))->toBeTrue();
    } else {
        $archive = app(PreparedCiiArchive::class)->readValidated($this->owner, $invoice, $revalidated['reference']);
        $manifest = $archive['manifest'];
        $manifest['validation']['response_sha256'] = str_repeat('a', 64);
        $other = ($this->publishCii)($invoice, $manifest, $archive['xml']);
        config(['superpdp_emission.authorization.document_reference' => $other['reference']]);
        expect(app(InvoiceEmissionReadiness::class)->inspect($this->owner, $invoice)['document_reference'])->toBe($other['reference']);
    }
    expect($grant['expires_at'])->toBeGreaterThan(now()->timestamp);
    $this->post(route('invoices.request-electronic-emission', $invoice), ['_token' => $this->csrf, 'step' => 'confirm',
        'confirm_emission' => '1', 'attempt_reference' => $grant['uuid'], 'confirmation_token' => $grant['token']])->assertStatus(303);
    $attempt = ElectronicInvoiceAttempt::sole();
    expect($attempt->status)->toBe('rejected')->and($attempt->error_code)->toBe('local_precondition_failed')
        ->and($attempt->transport_started_at)->toBeNull()
        ->and(ElectronicInvoice::sole()->document_reference)->toBe($revalidated['reference']);
})->with(['expired proof', 'different reference', 'missing journal']);

it('rejects a modified frozen document locally after reservation before any SDK send', function () {
    $this->post(route('invoices.store'), $this->body)->assertSessionHasNoErrors();
    $invoice = Invoice::sole();
    ($this->validated)($invoice, ($this->evidence)($invoice));
    $this->post(route('invoices.request-electronic-emission', $invoice), ['_token' => $this->csrf, 'step' => 'reserve'])->assertStatus(303);
    $grant = session('emission_confirmation.'.$invoice->id);
    DB::table('invoice_items')->where('invoice_id', $invoice->id)->update(['description' => 'Tampered isolated fixture']);
    $this->post(route('invoices.request-electronic-emission', $invoice), ['_token' => $this->csrf, 'step' => 'confirm', 'confirm_emission' => '1',
        'attempt_reference' => $grant['uuid'], 'confirmation_token' => $grant['token']])->assertStatus(303);
    expect(ElectronicInvoiceAttempt::sole()->status)->toBe('rejected')
        ->and(ElectronicInvoiceAttempt::sole()->error_code)->toBe('local_precondition_failed');
});

describe('local owner deposit authorization', function () {
    beforeEach(function () {
        config(['app.url' => 'http://127.0.0.1:8000', 'superpdp_emission.http_sandbox_owner_enabled' => true]);
        URL::forceRootUrl(config('app.url'));
        $migration = require database_path('migrations/2026_11_23_000001_create_sandbox_invoice_emission_controls.php');
        $migration->up();
        $this->post(route('invoices.store'), $this->body)->assertSessionHasNoErrors();
        $this->invoice = Invoice::sole();
        $this->artifact = ($this->validated)($this->invoice, ($this->webCiiProof)($this->invoice));
        config(['superpdp_emission.sandbox_enabled' => false, 'superpdp_emission.sandbox_client_id' => null, 'superpdp_emission.authorization' => null]);
        $this->sendAction = fn (string $step, array $body = []) => $this->post(route('invoices.request-electronic-emission', $this->invoice),
            $body + ['_token' => $this->csrf, 'step' => $step]);
        $this->consent = ['authorize_deposit' => '1', 'document_reference' => $this->artifact['reference'], 'cii_sha256' => $this->artifact['cii_sha256']];
        $this->grant = fn () => json_decode(DB::table('sandbox_invoice_emission_controls')->where('invoice_id', $this->invoice->id)->value('approval') ?? 'null', true);
        $this->confirmBody = fn (array $session) => ['confirm_emission' => '1', 'attempt_reference' => $session['uuid'], 'confirmation_token' => $session['token']];
    });

    it('qualifies the server document then authorizes, reserves and confirms once with a mocked SDK', function () {
        $before = $this->invoice->getRawOriginal();
        $this->get(route('invoices.show', $this->invoice))->assertOk()->assertSee('Autoriser le dépôt sandbox')->assertDontSee('Envoyer électroniquement');
        expect(($this->grant)())->toBeNull();
        ($this->sendAction)('authorize', $this->consent)->assertStatus(303)->assertSessionHasNoErrors();
        $approval = ($this->grant)();
        expect($approval)->toMatchArray(['user_id' => 3, 'company_id' => 3, 'invoice_id' => $this->invoice->id,
            'connection_id' => 1, 'provider_company_id' => 18172, 'oauth_client_id' => 'isolated-client',
            'document_reference' => $this->artifact['reference'], 'cii_sha256' => $this->artifact['cii_sha256']]);
        expect($approval['expires_at'] - $approval['approved_at'])->toBe(900)->and(ElectronicInvoiceAttempt::count())->toBe(0);
        ($this->sendAction)('reserve')->assertStatus(303)->assertSessionHasNoErrors();
        $session = session('emission_confirmation.'.$this->invoice->id);
        $attempt = ElectronicInvoiceAttempt::sole();
        $this->sdk->assertNothingSent();
        $xml = app(PreparedCiiArchive::class)->readValidated($this->owner, $this->invoice, $this->artifact['reference'])['xml'];
        $this->sdk->addResponses([CreateInvoiceRequest::class => function ($pending) use ($attempt, $xml) {
            expect($pending->body()->all())->toBe($xml)->and($pending->query()->get('external_id'))->toBe($attempt->reference)
                ->and(DB::transactionLevel())->toBe(0)->and($attempt->fresh()->transport_started_at)->not->toBeNull();

            return MockResponse::make([], 503);
        }]);
        ($this->sendAction)('confirm', ($this->confirmBody)($session))->assertStatus(303);
        $this->expectedSdkCalls = 1;
        $this->travel(1)->minutes();
        ($this->sendAction)('confirm', ($this->confirmBody)($session))->assertStatus(303);
        expect($attempt->fresh()->status)->toBe('unknown')->and(ElectronicInvoiceAttempt::count())->toBe(1)
            ->and($this->invoice->fresh()->getRawOriginal())->toBe($before);
        $this->get(route('invoices.show', $this->invoice))->assertOk()->assertDontSee('Autoriser le dépôt sandbox');
    });

    it('revokes before any SDK call and allows a fresh owner grant only on the original unclaimed attempt', function () {
        ($this->sendAction)('authorize', $this->consent)->assertStatus(303);
        ($this->sendAction)('reserve')->assertStatus(303);
        $first = session('emission_confirmation.'.$this->invoice->id);
        ($this->sendAction)('revoke')->assertStatus(303);
        expect(($this->grant)())->toBeNull();
        $this->travel(1)->minutes();
        ($this->sendAction)('confirm', ($this->confirmBody)($first))->assertForbidden();
        ($this->sendAction)('authorize', $this->consent)->assertStatus(303);
        ($this->sendAction)('reserve')->assertStatus(303);
        $second = session('emission_confirmation.'.$this->invoice->id);
        expect($second['uuid'])->toBe($first['uuid'])->and($second['token'])->not->toBe($first['token'])
            ->and(ElectronicInvoiceAttempt::sole()->transport_started_at)->toBeNull();
    });

    it('requires a new explicit confirmation with the same unclaimed UUID after session loss', function (string $cause) {
        ($this->sendAction)('authorize', $this->consent)->assertStatus(303)->assertSessionHasNoErrors();
        ($this->sendAction)('reserve')->assertStatus(303)->assertSessionHasNoErrors();
        $key = 'emission_confirmation.'.$this->invoice->id;
        $old = session($key);
        $attempt = ElectronicInvoiceAttempt::sole();
        $oldHistory = $attempt->history;
        if ($cause === 'logout') {
            $this->post(route('logout'), ['_token' => $this->csrf])->assertRedirect('/');
        } else {
            // A session store can return empty data for the old cookie after expiry.
            session()->flush();
            session()->regenerateToken();
        }
        $this->actingAs($this->owner);
        $this->csrf = session()->token();
        expect(session($key))->toBeNull();
        ($this->sendAction)('confirm', ($this->confirmBody)($old))->assertForbidden();
        expect($attempt->fresh()->history)->toBe($oldHistory);
        $this->sdk->assertNothingSent();

        $this->travel(1)->minutes();
        $this->get(route('invoices.show', $this->invoice))->assertOk()->assertSee('Envoyer électroniquement');
        ($this->sendAction)('reserve')->assertStatus(303)->assertSessionHasNoErrors();
        $fresh = session($key);
        expect($fresh['uuid'])->toBe($old['uuid'])->and($fresh['token'])->not->toBe($old['token']);
        ($this->sendAction)('confirm', ($this->confirmBody)($old))->assertForbidden();
        expect($attempt->fresh()->transport_started_at)->toBeNull();
        $this->sdk->assertNothingSent();

        $this->sdk->addResponses([CreateInvoiceRequest::class => MockResponse::make([
            'id' => 987, 'company_id' => 18172, 'direction' => 'out',
            'external_id' => $fresh['uuid'], 'created_at' => now()->toIso8601String(),
        ])]);
        ($this->sendAction)('confirm', ($this->confirmBody)($fresh))->assertStatus(303);
        $this->expectedSdkCalls = 1;
        expect($attempt->fresh()->status)->toBe('accepted')->and(ElectronicInvoiceAttempt::count())->toBe(1);
    })->with(['logout', 'expired session']);

    it('cannot renew or reuse a confirmation after reconnecting once transport has been claimed', function (string $state) {
        ($this->sendAction)('authorize', $this->consent)->assertStatus(303)->assertSessionHasNoErrors();
        ($this->sendAction)('reserve')->assertStatus(303)->assertSessionHasNoErrors();
        $key = 'emission_confirmation.'.$this->invoice->id;
        $old = session($key);
        $attempt = ElectronicInvoiceAttempt::sole();
        if ($state === 'pending') {
            $attempt->update(['transport_started_at' => now(), 'claim_token' => (string) \Illuminate\Support\Str::uuid()]);
        } else {
            $this->sdk->addResponses([CreateInvoiceRequest::class => MockResponse::make([], 503)]);
            ($this->sendAction)('confirm', ($this->confirmBody)($old))->assertStatus(303);
            $this->expectedSdkCalls = 1;
        }
        $this->post(route('logout'), ['_token' => $this->csrf])->assertRedirect('/');
        $this->actingAs($this->owner);
        $this->csrf = session()->token();
        $this->travel(1)->minutes();
        ($this->sendAction)('reserve')->assertUnprocessable();
        ($this->sendAction)('confirm', ($this->confirmBody)($old))->assertForbidden();
        expect(session($key))->toBeNull()->and($attempt->fresh()->status)->toBe($state)
            ->and(ElectronicInvoiceAttempt::count())->toBe(1);
    })->with(['pending', 'unknown']);

    it('refuses missing consent, foreign users and changed archive selections', function ($case) {
        if ($case === 'foreign user') {
            $this->actingAs($this->buyer);
        }
        $body = match ($case) {
            'no consent' => array_diff_key($this->consent, ['authorize_deposit' => true]),
            'changed digest' => array_replace($this->consent, ['cii_sha256' => str_repeat('0', 64)]),
            default => $this->consent,
        };
        $response = ($this->sendAction)('authorize', $body);
        match ($case) {
            'foreign user' => $response->assertForbidden(),
            'no consent' => $response->assertSessionHasErrors('authorize_deposit'),
            default => $response->assertStatus(303)->assertSessionHas('emission_request_messages', ['Le CII a changé. Rechargez la facture avant de l’autoriser.']),
        };
        expect(($this->grant)())->toBeNull()->and(ElectronicInvoiceAttempt::count())->toBe(0);
    })->with(['no consent', 'foreign user', 'changed digest']);

    it('does not authorize outside the enabled local scope', function ($case) {
        if ($case === 'disabled') {
            config(['superpdp_emission.http_sandbox_owner_enabled' => false]);
        } else {
            URL::forceRootUrl('http://simpledevis.example:8000');
        }
        ($this->sendAction)('authorize', $this->consent)->assertForbidden();
        expect(($this->grant)())->toBeNull()->and(ElectronicInvoiceAttempt::count())->toBe(0);
    })->with(['disabled', 'foreign origin']);

    it('offers proof renewal for expired local evidence without opening approval or deposit', function () {
        $this->travel(16)->minutes();
        $this->get(route('invoices.show', $this->invoice))->assertOk()->assertSee('Renouveler les preuves des parties')
            ->assertDontSee('Autoriser le dépôt sandbox');
        ($this->sendAction)('authorize', $this->consent)->assertStatus(303);
        expect(($this->grant)())->toBeNull()->and(ElectronicInvoiceAttempt::count())->toBe(0);
    });

    it('checks expiry and the seller credential again under the dispatch lock', function ($case) {
        if ($case === 'expiry') {
            $oauthExpiry = now()->addMinutes(7);
            $this->owner->company->superPdpConnection()->update(['access_token_expires_at' => $oauthExpiry]);
        }
        ($this->sendAction)('authorize', $this->consent)->assertStatus(303);
        if ($case === 'expiry') {
            expect(($this->grant)()['expires_at'])->toBe($oauthExpiry->subMinutes(5)->timestamp);
        }
        ($this->sendAction)('reserve')->assertStatus(303);
        $session = session('emission_confirmation.'.$this->invoice->id);
        if ($case === 'expiry') {
            $this->travel(3)->minutes();
        } else {
            $this->owner->company->superPdpConnection()->update(['access_token' => 'ROTATED-SYNTHETIC']);
        }
        ($this->sendAction)('confirm', ($this->confirmBody)($session))->assertStatus(303);
        expect(ElectronicInvoiceAttempt::sole()->status)->toBe('rejected')->and(ElectronicInvoiceAttempt::sole()->transport_started_at)->toBeNull();
    })->with(['expiry', 'credential change']);

    it('validates the identical archived bytes through a mocked validation endpoint', function (bool $mockAtTransport) {
        $this->travel(16)->minutes();
        config(['superpdp_preparation.web_enabled' => true, 'superpdp_preparation.live_enabled' => true,
            'superpdp_preparation.web_owner_authorization' => true]);
        $report = ($this->webCiiProof)($this->invoice);
        unset($report['audit_reference']);
        foreach (['seller_identity' => 'companies/me', 'seller_session' => 'oauth2_sessions/me',
            'seller_directory' => 'directory_entries', 'buyer_destination' => 'directory_entries'] as $key => $path) {
            $buyer = $key === 'buyer_destination';
            $report['sdk_provenance'][$key] = ['method' => 'GET', 'endpoint' => SandboxEmissionAuthorization::API_URL.'/'.$path,
                'http_status' => 200, 'connection_id' => $buyer ? 2 : 1, 'provider_company_id' => $buyer ? 18171 : 18172,
                'credential_sha256' => hash('sha256', $buyer ? 'OFFLINE-ACCESS-4' : 'OFFLINE-ACCESS-3')] + $report['checks'][$key];
        }
        app(VerificationAuditStore::class)->storeSandboxParties($this->owner, $this->invoice, $report);
        $xml = app(PreparedCiiArchive::class)->readValidated($this->owner, $this->invoice, $this->artifact['reference'])['xml'];
        $files = Storage::disk('invoice_cii')->allFiles('v1/validated');
        $this->get(route('invoices.show', $this->invoice))->assertOk()->assertSee('Revalider le CII archivé');
        $validate = fn () => $this->post(route('invoices.revalidate-emission-cii', $this->invoice), ['_token' => $this->csrf, 'revalidate_cii' => '1']);
        if ($mockAtTransport) {
            // Test the positive provenance branch with the real SDK request pipeline and an entirely offline PSR response.
            // The Guzzle stack below has only MockHandler, with one allowed response and no network fallback.
            $mock = new MockHandler([function ($request) use ($xml) {
                expect((string) $request->getUri())->toBe(SandboxEmissionAuthorization::API_URL.'/validation_reports')
                    ->and($request->getMethod())->toBe('POST')->and((string) $request->getBody())->toContain($xml)
                    ->and(DB::transactionLevel())->toBe(0);

                return new \GuzzleHttp\Psr7\Response(200, ['Content-Type' => 'application/json'], json_encode(PreparedCiiFixture::report($xml), JSON_THROW_ON_ERROR));
            }]);
            $sender = new class($mock) extends GuzzleSender
            {
                public function __construct(private readonly MockHandler $mock)
                {
                    parent::__construct();
                }

                protected function defaultHandlerStack(): HandlerStack
                {
                    return HandlerStack::create($this->mock);
                }
            };
            MockClient::destroyGlobal();
            Config::setSenderResolver(fn () => $sender);
            Config::allowStrayRequests();
            try {
                $validate()->assertStatus(303)->assertSessionHas('emission_request_messages', ['La validation du CII archivé est à jour. Le document et son empreinte sont identiques.']);
                $validate()->assertStatus(303)->assertSessionHas('emission_request_messages', ['La validation du CII archivé est à jour. Le document et son empreinte sont identiques.']);
            } finally {
                Config::preventStrayRequests();
            }
            expect($mock->count())->toBe(0);
            $reference = DB::table('sandbox_invoice_emission_controls')->value('revalidation_reference');
            $newArchive = app(PreparedCiiArchive::class)->readValidated($this->owner, $this->invoice, $reference);
            expect($newArchive['xml'])->toBe($xml)->and($newArchive['manifest']['cii_sha256'])->toBe($this->artifact['cii_sha256'])
                ->and($newArchive['manifest']['revalidated_from'])->toBe($this->artifact['reference'])
                ->and(ElectronicInvoiceAttempt::count())->toBe(0);
            $this->get(route('invoices.show', $this->invoice))->assertOk()->assertSee('Autoriser le dépôt sandbox')->assertSee($reference);

            return;
        }
        $this->sdk->addResponses([CreateValidationReportRequest::class => function ($pending) use ($xml) {
            expect($pending->getUrl())->toBe(SandboxEmissionAuthorization::API_URL.'/validation_reports')
                ->and($pending->body()->all()[0]->value)->toBe($xml)->and(DB::transactionLevel())->toBe(0);

            return MockResponse::make(PreparedCiiFixture::report($xml));
        }]);
        $validate()->assertStatus(303)->assertSessionHas('emission_request_messages', ['La revalidation du CII archivé n’a pas abouti. Vérifiez les preuves et l’état de l’envoi.']);
        $this->expectedSdkCalls = 1;
        expect(Storage::disk('invoice_cii')->allFiles('v1/validated'))->toBe($files)
            ->and(DB::table('sandbox_invoice_emission_controls')->count())->toBe(0)->and(ElectronicInvoiceAttempt::count())->toBe(0);
    })->with(['SDK marks the response as simulated' => [false], 'offline PSR transport' => [true]]);
});

it('generates short unique sandbox references for the replacement totals without rewriting frozen history', function () {
    $body = $this->body;
    $body['items'] = [['description' => 'Prestation de test SimpleDevis', 'quantity' => '1',
        'unit_price_ht' => '100', 'tva_rate' => '20', 'tax_treatment' => 'taxable', 'unit_code' => 'C62']];
    $this->post(route('invoices.store'), $body)->assertSessionHasNoErrors();
    $first = Invoice::sole();
    $before = $first->getRawOriginal();
    $this->post(route('invoices.store'), $body)->assertSessionHasNoErrors();
    $second = Invoice::orderByDesc('id')->first();
    foreach ([$first, $second] as $invoice) {
        expect($invoice->invoice_number)->toMatch('/\ASBX-[0-9A-HJKMNP-TV-Z]{26}\z/D')
            ->and(mb_strlen($invoice->invoice_number))->toBe(30)
            ->and($invoice->subtotal_ht)->toBe('100.00')->and($invoice->total_tva)->toBe('20.00')
            ->and($invoice->total_ttc)->toBe('120.00');
        $payload = app(SuperPdpInvoicePayloadBuilder::class)->build($invoice);
        expect($payload['seller']['electronic_address']['value'])->toBe('315143296_18172')
            ->and($payload['buyer']['electronic_address']['value'])->toBe('315143296_18171');
    }
    expect($first->invoice_number)->not->toBe($second->invoice_number)
        ->and($first->fresh()->getRawOriginal())->toBe($before)
        ->and(DB::table('invoice_counters')->count())->toBe(0);
    // In-memory historical fixture only: capture must retain an old 40-character reference.
    $legacy = clone $first;
    $legacy->emission_context = array_replace($legacy->emission_context,
        ['test_reference' => 'SBX-ea09521e-ab70-4f90-aa63-8268d743d151']);
    expect(SandboxInvoiceProfile::capture($legacy, Company::findOrFail(3), $this->client)['test_reference'])
        ->toBe('SBX-ea09521e-ab70-4f90-aa63-8268d743d151');
});

it('checks the electronic number length at the transactional finalization boundary', function ($route, $length) {
    // Controlled generator output exercises the 35/36-character boundary on both HTTP paths.
    \Illuminate\Support\Str::createUlidsUsing(fn () => str_repeat('X', $length - 4));
    try {
        $body = $this->body;
        if ($route === 'draft') {
            $body['action'] = 'draft';
            $this->post(route('invoices.store'), $body)->assertSessionHasNoErrors();
            $draft = Invoice::sole();
            $before = $draft->getRawOriginal();
            $response = $this->post(route('invoices.finalize', $draft), ['_token' => $this->csrf]);
        } else {
            $response = $this->post(route('invoices.store'), $body);
        }
        if ($length > 35) {
            $response->assertSessionHasErrors('invoice_number');
            if ($route === 'draft') {
                expect($draft->fresh()->getRawOriginal())->toBe($before)
                    ->and($draft->fresh()->party_snapshot)->toBeNull()->and($draft->fresh()->emission_context)->toBeNull();
            } else {
                expect(Invoice::count())->toBe(0)->and(DB::table('invoice_items')->count())->toBe(0);
            }
        } else {
            $response->assertSessionHasNoErrors();
            expect(Invoice::sole()->isIssued())->toBeTrue()->and(mb_strlen(Invoice::sole()->invoice_number))->toBe(35);
        }
    } finally {
        \Illuminate\Support\Str::createUlidsNormally();
    }
})->with([['direct', 35], ['direct', 36], ['draft', 35], ['draft', 36]]);

it('offers the profile and freezes a new own multi rate test invoice without consuming the French counter', function () {
    $this->get(route('invoices.create'))->assertOk()->assertSee('Sandbox SUPER PDP');
    $this->post(route('invoices.store'), $this->body)->assertSessionHasNoErrors()->assertRedirect(route('invoices.index'));
    $invoice = Invoice::sole();
    expect($invoice->invoice_number)->toStartWith('SBX-')->and($invoice->total_ttc)->toBe('230.00')
        ->and($invoice->party_snapshot['seller']['siret'])->toBeNull()->and(DB::table('invoice_counters')->count())->toBe(0);
    $payload = app(SuperPdpInvoicePayloadBuilder::class)->build($invoice);
    expect(array_column($payload['lines'], 'invoiced_quantity'))->toBe(['2.50', '4.00'])
        ->and($payload['seller']['legal_registration_identifier']['value'])->toBe('000000002')
        ->and($payload['buyer']['electronic_address']['value'])->toBe('315143296_18171');
    $this->get(route('invoices.show', $invoice))->assertOk()->assertSee(SandboxInvoiceProfile::NOTICE);
    $this->get(route('invoices.electronic-preparation', $invoice))->assertOk()->assertSee(SandboxInvoiceProfile::NOTICE);
});
