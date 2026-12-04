<?php

namespace App\Services\SuperPdp\Emission;

use App\Models\ElectronicInvoice;
use App\Models\ElectronicInvoiceAttempt;
use App\Models\Invoice;
use App\Models\SuperPdpConnection;
use App\Models\User;
use App\Services\InvoiceExportDataBuilder;
use App\Services\SuperPdp\CiiDocumentChecks;
use App\Services\SuperPdp\CiiPreparationEvidence;
use App\Services\SuperPdp\CiiPreparationGuards;
use App\Services\SuperPdp\PreparedCiiArchive;
use App\Services\SuperPdp\SandboxInvoiceProfile;
use App\Services\SuperPdp\SuperPdpInvoicePayloadBuilder;
use Bluerock\SuperPdp\Requests\InvoiceEvents\ListInvoiceEventsRequest;
use Bluerock\SuperPdp\Requests\Invoices\CreateInvoiceRequest;
use Bluerock\SuperPdp\Requests\Invoices\GetInvoiceRequest;
use Bluerock\SuperPdp\Requests\Invoices\ListInvoicesRequest;
use Bluerock\SuperPdp\SuperPdpConnector;
use RuntimeException;
use Saloon\Http\PendingRequest;
use Saloon\Http\Response;
use Throwable;

final class ProductionEmissionTransport implements EmissionPrerequisites, EmissionTransport, OutgoingInvoiceInventory
{
    private ?string $generation = null;

    private array $confirmation = [];

    public function __construct(private readonly User $owner, private readonly Invoice $invoice) {}

    public function mode(): string
    {
        return 'production';
    }

    public static function enabled(Invoice $invoice, string $operation): bool
    {
        return ! app()->environment('sandbox') && ! SandboxInvoiceProfile::is($invoice) && $invoice->isIssued()
            && config('services.superpdp.environment') === 'production'
            && config('services.superpdp.api_url') === SandboxEmissionAuthorization::API_URL
            && config('superpdp_emission.production_'.$operation.'_enabled') === true;
    }

    public function assertRegistryReady(): void
    {
        abort_unless(self::enabled($this->invoice, 'send') || self::enabled($this->invoice, 'reads'), 404);
        $this->connection();
    }

    public function assertRegistryScope(ElectronicInvoice $record): void
    {
        $connection = $this->connection();
        if ($record->invoice_id !== $this->invoice->id || $record->dispatch_key !== 'superpdp:'.$this->invoice->id
            || $record->execution_mode !== 'production' || $record->environment !== 'production'
            || $record->provider_company_id !== $connection->superpdp_company_id) {
            throw new RuntimeException('Registre de dépôt français hors périmètre.');
        }
    }

    public function authorize(User $actor, Invoice $invoice, string $reference): EmissionDocument
    {
        abort_unless(self::enabled($invoice, 'send') && $actor->id === $this->owner->id && $invoice->id === $this->invoice->id, 403);
        $connection = $this->connection();
        $packet = app(PreparedCiiArchive::class)->readValidated($actor, $invoice, $reference);
        $manifest = $packet['manifest'];
        $data = app(InvoiceExportDataBuilder::class)->buildElectronic($invoice);
        $payload = app(SuperPdpInvoicePayloadBuilder::class)->buildFromData($data);
        if (($manifest['environment'] ?? null) !== 'production' || ($manifest['api_url'] ?? null) !== $connection->api_url
            || ($manifest['oauth_client_id'] ?? null) !== $connection->oauth_client_id
            || ($manifest['provider_company_id'] ?? null) !== $connection->superpdp_company_id
            || ($manifest['source_sha256'] ?? null) !== CiiPreparationEvidence::hash($data)
            || ($manifest['payload_sha256'] ?? null) !== CiiPreparationEvidence::hash($payload)
            || ($manifest['validation']['source'] ?? null) !== 'live' || ($manifest['validation']['status'] ?? null) !== 'passed') {
            throw new RuntimeException('Le document CII ne correspond plus à la facture ou à l’entreprise.');
        }
        $checks = app(CiiDocumentChecks::class);
        $checks->assertInvoiceMatches($packet['xml'], $payload, $invoice);
        $checks->assertReport($manifest['validation']['report'] ?? [], $packet['xml']);
        app(CiiPreparationEvidence::class)->latestProduction($actor, $invoice, $data, $connection);

        return new EmissionDocument($actor->id, $invoice->id, $reference, $packet['xml'], $connection->superpdp_company_id,
            'production', 'validated_private_document');
    }

    public function confirmationBinding(ElectronicInvoiceAttempt $attempt): array
    {
        $record = $this->record();
        return ['reference' => $attempt->reference, 'archive' => $record->document_reference,
            'hash' => $record->cii_sha256, 'generation' => $this->connection()->credentialGeneration(),
            'session' => HttpEmissionConfirmation::sessionFingerprint()];
    }

    public function confirm(ElectronicInvoice $record, ElectronicInvoiceAttempt $attempt, array $grant): void
    {
        if ($record->getConnection()->transactionLevel() < 1 || $attempt->electronic_invoice_id !== $record->id
            || ($grant['expires'] ?? 0) <= now()->timestamp
            || ($grant['binding']['session'] ?? null) === null || ($grant['binding'] ?? null) !== $this->confirmationBinding($attempt)) {
            throw new RuntimeException('Confirmation de dépôt expirée ou hors périmètre.');
        }
        $this->confirmation = $grant;
    }

    public function assertConfirmed(ElectronicInvoiceAttempt $attempt): void
    {
        abort_unless(($this->confirmation['expires'] ?? 0) > now()->timestamp
            && ($this->confirmation['binding'] ?? null) === $this->confirmationBinding($attempt), 403);
    }

    public function send(EmissionDocument $document, string $reference): array
    {
        $response = $this->request(CreateInvoiceRequest::class, function () use ($document, $reference) {
            $record = $this->record();
            $attempt = $record->attempts()->latest('number')->firstOrFail();
            $this->assertConfirmed($attempt);
            if ($attempt->reference !== $reference || $attempt->status !== 'pending'
                || $attempt->transport_started_at === null || $attempt->claim_token === null || $record->getConnection()->transactionLevel() !== 0
                || $record->document_reference !== $document->reference || $attempt->cii_sha256 !== $document->sha256) {
                throw new RuntimeException('Tentative de dépôt française non confirmée.');
            }
            if ($this->authorize($this->owner, $this->invoice, $document->reference)->sha256 !== $document->sha256) {
                throw new RuntimeException('Le document archivé a changé.');
            }
        }, fn ($connector) => $connector->invoice()->send($document->xml, 'application/xml', $reference, false));

        return ['status' => $response->status(), 'body' => $response->body()];
    }

    public function lookup(int $invoiceId): array
    {
        return EmissionJson::object($this->read(GetInvoiceRequest::class, fn () => $this->assertRemoteScope($invoiceId),
            fn ($connector) => $connector->invoice()->show($invoiceId))->body());
    }

    public function original(int $invoiceId): string
    {
        $request = new GetInvoiceRequest($invoiceId);
        $request->query()->add('format', 'original');
        $request->headers()->add('Accept', 'application/xml');
        $xml = $this->read(GetInvoiceRequest::class, fn () => $this->assertRemoteScope($invoiceId),
            fn ($connector) => $connector->send($request))->body();
        if ($xml === '' || strlen($xml) > 5242880) {
            throw new RuntimeException('Original distant non vérifiable.');
        }

        return $xml;
    }

    public function outgoingPage(?int $before, int $limit): array
    {
        return EmissionJson::object($this->read(ListInvoicesRequest::class, function () use ($before, $limit) {
            $record = $this->record();
            abort_unless($record->status === 'unknown' && $record->provider_invoice_id === null && $limit >= 1 && $limit <= 100
                && ($before === null || $before > 0), 403);
        }, fn ($connector) => $connector->invoice()->index(direction: 'out', order: 'desc', endingBeforeId: $before, limit: $limit))->body());
    }

    public function events(int $invoiceId, ?int $cursor): array
    {
        $record = $this->record();
        $remote = $this->lookup($invoiceId);
        $attempt = $record->attempts()->latest('number')->firstOrFail();
        abort_unless(($remote['id'] ?? null) === $invoiceId && ($remote['company_id'] ?? null) === $record->provider_company_id
            && ($remote['direction'] ?? null) === 'out' && ($remote['external_id'] ?? null) === $attempt->reference, 403);

        return EmissionJson::object($this->read(ListInvoiceEventsRequest::class, fn () => $this->assertRemoteScope($invoiceId, true),
            fn ($connector) => $connector->invoiceEvent()->index($invoiceId, $cursor, 100))->body());
    }

    private function record(): ElectronicInvoice
    {
        $record = ElectronicInvoice::on($this->invoice->getConnectionName())->where('invoice_id', $this->invoice->id)->sole();
        $this->assertRegistryScope($record);

        return $record;
    }

    private function assertRemoteScope(int $id, bool $accepted = false): void
    {
        $record = $this->record();
        abort_unless($id > 0 && ($record->provider_invoice_id === $id
            || (! $accepted && $record->status === 'unknown' && $record->provider_invoice_id === null))
            && in_array($record->status, $accepted ? ['accepted'] : ['accepted', 'unknown'], true), 403);
    }

    private function connection(): SuperPdpConnection
    {
        $invoice = $this->invoice->newQuery()->findOrFail($this->invoice->id);
        abort_unless($this->owner->exists && auth()->id() === $this->owner->id && $invoice->user_id === $this->owner->id
            && $invoice->isIssued(), 403);
        $connection = app(CiiPreparationGuards::class)->productionConnection($invoice, requirePreparation: false);
        $this->generation ??= $connection->id.':'.$connection->credentialGeneration();
        if ($this->generation !== $connection->id.':'.$connection->credentialGeneration()) {
            throw new RuntimeException('La connexion a changé pendant l’opération.');
        }

        return $connection;
    }

    private function read(string $class, callable $guard, callable $operation): Response
    {
        abort_unless(self::enabled($this->invoice, 'reads'), 404);
        $response = $this->request($class, $guard, $operation);
        if ($response->status() !== 200) {
            throw new RuntimeException('Lecture SUPER PDP indisponible.');
        }

        return $response;
    }

    private function request(string $class, callable $guard, callable $operation): Response
    {
        $connector = SuperPdpConnector::withToken($this->connection()->access_token, SandboxEmissionAuthorization::ORIGIN);
        $connector->tries = 1;
        $connector->config()->merge(['verify' => true, 'allow_redirects' => false, 'timeout' => 30, 'connect_timeout' => 5]);
        $connector->middleware()->onRequest(function (PendingRequest $request) use ($class, $guard) {
            $write = $class === CreateInvoiceRequest::class;
            abort_unless(self::enabled($this->invoice, $write ? 'send' : 'reads')
                && $request->getRequest()::class === $class && $request->getMethod()->value === ($write ? 'POST' : 'GET')
                && str_starts_with($request->getUrl(), SandboxEmissionAuthorization::API_URL.'/'), 403);
            $this->connection();
            $guard();
        });
        try {
            return $operation($connector);
        } catch (\Saloon\Exceptions\Request\RequestException $exception) {
            return $exception->getResponse();
        } catch (Throwable) {
            throw new RuntimeException('Résultat SUPER PDP indisponible.');
        }
    }
}
