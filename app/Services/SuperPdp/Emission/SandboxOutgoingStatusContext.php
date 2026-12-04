<?php

namespace App\Services\SuperPdp\Emission;

use App\Models\Company;
use App\Models\ElectronicInvoice;
use App\Models\Invoice;
use App\Models\SuperPdpConnection;
use App\Models\User;
use App\Services\SuperPdp\SandboxDatabaseIsolation;
use App\Services\SuperPdp\SandboxEvidenceReader;
use App\Services\SuperPdp\SuperPdpScopeMismatch;
use Illuminate\Database\Connection;
use Illuminate\Support\Str;

/** Internal authorization for reading statuses of one persisted sandbox invoice. */
final class SandboxOutgoingStatusContext
{
    private ?array $binding = null;

    private function __construct(
        private readonly int $invoiceId,
        public readonly ?SandboxOutgoingStatusBatchRun $batch,
        private readonly array $expectedBinding,
    ) {}

    public static function assertConsole(): void
    {
        SandboxDatabaseIsolation::assertConfiguredScope();
        if (! app()->runningInConsole() || auth()->check()) {
            throw new SuperPdpScopeMismatch('Le suivi interne exige un contexte console sans utilisateur authentifié.');
        }
    }

    public static function lockKey(int $invoiceId): string
    {
        return 'simpledevis:sandbox:outgoing-status:'.$invoiceId;
    }

    public static function assertInvoiceLock(Connection $db, int $invoiceId): void
    {
        $lock = $db->selectOne('SELECT IS_USED_LOCK(?) = CONNECTION_ID() AS owned', [self::lockKey($invoiceId)], false);
        if ((string) $lock?->owned !== '1') {
            throw new SuperPdpScopeMismatch('Verrou de suivi perdu.');
        }
    }

    public static function forLockedInvoice(int $invoiceId, ?SandboxOutgoingStatusBatchRun $batch = null, array $expectedBinding = []): self
    {
        $context = new self($invoiceId, $batch, $expectedBinding);
        $context->invoice();

        return $context;
    }

    public function ownerFor(Invoice $invoice): User
    {
        $stored = $this->invoice();
        if ($invoice->getKey() !== $stored->id || $invoice->user_id !== $stored->user_id) {
            throw new SuperPdpScopeMismatch('Le propriétaire du suivi sortant a changé.');
        }

        return $stored->user()->firstOrFail();
    }

    public function requestTimeout(bool $renewal = false): float
    {
        self::assertConsole();
        $timeout = $this->batch?->requestTimeout($renewal) ?? 30;
        self::assertConsoleInvoice($this->invoiceId, $this->batch);
        self::assertInvoiceLock(ElectronicInvoice::resolveConnection(SandboxDatabaseIsolation::CONNECTION), $this->invoiceId);

        return $timeout;
    }

    public static function assertConsoleInvoice(int $invoiceId, ?SandboxOutgoingStatusBatchRun $batch): void
    {
        if ($batch !== null) {
            $batch->assertPilotScope($invoiceId);
        } else {
            $pilotId = SandboxOutgoingStatusBatchRun::configuredPilotInvoiceId();
            if ($pilotId !== null && $invoiceId !== $pilotId) {
                throw new SandboxOutgoingStatusStopped('pilot_scope');
            }
        }
    }

    public function assertPilotRenewalScope(): void
    {
        self::assertConsoleInvoice($this->invoiceId, $this->batch);
        if ($this->batch?->pilotInvoiceId !== null) {
            $record = ElectronicInvoice::on(SandboxDatabaseIsolation::CONNECTION)->where('invoice_id', $this->invoiceId)->sole();
            self::resolveBinding($this, $record);
        }
    }

    private function assertBinding(array $binding): void
    {
        $this->binding ??= $binding;
        if ($this->binding !== $binding || array_diff_assoc($this->expectedBinding, $binding) !== []) {
            throw new SuperPdpScopeMismatch('Le rattachement du suivi sortant a changé.');
        }
    }

    public static function assertSandboxScope(?ElectronicInvoice $record = null): void
    {
        SandboxDatabaseIsolation::assertConfiguredScope();
        if (config('services.superpdp.environment') !== 'sandbox'
            || config('services.superpdp.api_url') !== SandboxEmissionAuthorization::API_URL
            || ! in_array($record?->getConnectionName(), [null, SandboxDatabaseIsolation::CONNECTION], true)) {
            throw new SuperPdpScopeMismatch('Le suivi sortant sandbox est indisponible.');
        }
        app(SandboxEvidenceReader::class)->assertDatabase($record?->getConnection()
            ?? ElectronicInvoice::resolveConnection(SandboxDatabaseIsolation::CONNECTION));
    }

    public static function resolveBinding(User|self $actor, ElectronicInvoice $record, bool $lock = false): array
    {
        self::assertSandboxScope($record);
        if ($actor instanceof User) {
            abort_unless($actor->exists && auth()->id() === $actor->id, 403);
        }
        $db = SandboxDatabaseIsolation::CONNECTION;
        $invoice = Invoice::on($db)->lock($lock ? true : null)->findOrFail($record->invoice_id);
        $owner = $actor instanceof self ? $actor->ownerFor($invoice) : $actor;
        abort_unless($invoice->user_id === $owner->id, 403);
        $current = ElectronicInvoice::on($db)->where('invoice_id', $invoice->id)->lock($lock ? true : null)->sole();
        $company = Company::on($db)->where('user_id', $owner->id)->lock($lock ? true : null)->sole();
        abort_unless(in_array($invoice->getRawOriginal('company_id'), [null, $company->id], true), 403);
        $connection = $company->superPdpConnection()->lock($lock ? true : null)->sole();
        $connection->assertOAuthContext('sandbox', (string) config('services.superpdp.client_id'), SandboxEmissionAuthorization::API_URL);
        $attempt = $current->attempts()->latest('number')->lock($lock ? true : null)->first();
        $id = $current->provider_invoice_id;
        $provider = $current->provider_company_id;
        if (! $invoice->isIssued() || $current->dispatch_key !== 'superpdp:'.$invoice->id
            || $current->execution_mode !== 'sandbox' || $current->environment !== 'sandbox'
            || $current->status !== 'accepted' || $id === null || $id <= 0 || $provider === null || $provider <= 0
            || $current->provider_binding_key !== "sandbox:$provider:$id" || $connection->superpdp_company_id !== $provider
            || ($current->event_cursor !== null && $current->event_cursor < 0)
            || $current->id !== $record->id || $current->invoice_id !== $record->invoice_id
            || $id !== $record->provider_invoice_id || $provider !== $record->provider_company_id
            || $attempt?->status !== 'accepted' || $attempt->provider_invoice_id !== $id
            || ! Str::isUuid($attempt->reference) || ! is_string($current->cii_sha256)
            || ! preg_match('/\A[a-f0-9]{64}\z/D', $current->cii_sha256) || $attempt->cii_sha256 !== $current->cii_sha256) {
            throw new SuperPdpScopeMismatch('Le registre sortant sandbox ne correspond pas à une tentative acceptée.');
        }

        $binding = [
            'owner' => $owner->id, 'company' => $company->id, 'invoice' => $invoice->id, 'record' => $current->id,
            'provider_company' => $provider, 'remote_invoice' => $id, 'attempt' => $attempt->id,
            'attempt_reference' => $attempt->reference, 'document_hash' => $current->cii_sha256,
            'connection' => $connection->id, 'client' => $connection->oauth_client_id,
        ];
        if ($actor instanceof self) {
            $actor->assertBinding($binding);
        }

        return [$binding, $company, $connection, $current->event_cursor];
    }

    public function assertOAuthCompany(Company $company, SuperPdpConnection $connection): void
    {
        self::assertConsole();
        if ($this->binding === null || config('superpdp_sandbox.outgoing_status_read_enabled') !== true) {
            throw new SuperPdpScopeMismatch('Le rattachement du suivi sortant doit être validé avant l’accès OAuth.');
        }

        self::assertSandboxScope();
        $record = ElectronicInvoice::on(SandboxDatabaseIsolation::CONNECTION)->findOrFail($this->binding['record']);
        [$current, $ownerCompany, $ownerConnection] = self::resolveBinding($this, $record);
        if ($company->id !== $ownerCompany->id || $company->user_id !== $current['owner']
            || $connection->company_id !== $company->id || $connection->id !== $ownerConnection->id
            || $connection->superpdp_company_id !== $current['provider_company']) {
            throw new SuperPdpScopeMismatch('La connexion OAuth ne correspond pas à la facture du suivi sortant.');
        }
    }

    private function invoice(): Invoice
    {
        self::assertConsole();
        $this->batch?->assertOwned();
        $query = Invoice::on(SandboxDatabaseIsolation::CONNECTION);
        $db = $query->getModel()->getConnection();
        self::assertInvoiceLock($db, $this->invoiceId);
        self::assertConsoleInvoice($this->invoiceId, $this->batch);
        $invoice = $query->findOrFail($this->invoiceId);
        if (! $invoice->isIssued()) {
            throw new SuperPdpScopeMismatch('La facture du suivi sortant doit être définitive.');
        }

        return $invoice;
    }
}
