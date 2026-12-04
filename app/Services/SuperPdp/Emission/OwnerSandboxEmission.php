<?php

namespace App\Services\SuperPdp\Emission;

use App\Models\ElectronicInvoice;
use App\Models\Invoice;
use App\Models\SuperPdpConnection;
use App\Models\User;
use App\Services\SuperPdp\SandboxDatabaseIsolation;
use App\Services\SuperPdp\SandboxEvidenceReader;
use App\Services\SuperPdp\SandboxInvoiceProfile;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/** Owner consent is stored in the isolated SQL database and read afresh at every boundary. */
final class OwnerSandboxEmission
{
    public function __construct(private readonly SandboxEvidenceReader $reader) {}

    public static function selected(Invoice $invoice): bool
    {
        return config('superpdp_emission.http_sandbox_owner_enabled') === true && SandboxInvoiceProfile::is($invoice);
    }

    public function assertScope(User $actor, Invoice $invoice): void
    {
        HttpEmission::assertSandboxRuntime();
        abort_unless(self::selected($invoice) && config('app.url') === 'http://127.0.0.1:8000'
            && request()->getSchemeAndHttpHost() === 'http://127.0.0.1:8000'
            && request()->server('REMOTE_ADDR') === '127.0.0.1'
            && auth()->id() === $actor->id && $actor->exists && $actor->id === 3
            && $invoice->user_id === $actor->id && $invoice->isIssued()
            && ! in_array($invoice->id, [81, 83], true)
            && in_array($invoice->getRawOriginal('company_id'), [null, 3], true)
            && ($invoice->emission_context['buyer_company_id'] ?? null) === 4
            && $invoice->getConnection()->getName() === SandboxDatabaseIsolation::CONNECTION
            && $invoice->getConnection()->getDatabaseName() === SandboxDatabaseIsolation::DATABASE, 403);
        $this->reader->assertDatabase($invoice->getConnection());
    }

    public function connection(User $actor, Invoice $invoice): SuperPdpConnection
    {
        $this->assertScope($actor, $invoice);
        $connection = $this->reader->connection($actor->id);
        if (! $this->reader->ready($connection)) {
            $this->refuse('Renouvelez la connexion OAuth sandbox du vendeur.');
        }

        return $connection;
    }

    public function approval(User $actor, Invoice $invoice): ?array
    {
        $this->assertScope($actor, $invoice);
        $value = $this->control($invoice)->value('approval');

        return $value === null ? null : EmissionJson::object($value);
    }

    public function reference(User $actor, Invoice $invoice, string $original): string
    {
        $this->assertScope($actor, $invoice);

        return $this->control($invoice)->value('revalidation_reference') ?? $original;
    }

    public function issue(User $actor, Invoice $invoice, string $expectedReference, string $expectedSha256): void
    {
        $this->assertScope($actor, $invoice);
        $invoice->getConnection()->transaction(function () use ($actor, $invoice, $expectedReference, $expectedSha256) {
            $stored = $this->lock($actor, $invoice);
            $connection = $this->connection($actor, $stored);
            $prerequisites = app(SandboxEmissionPrerequisites::class);
            $artifact = $prerequisites->preparedArtifact($actor, $stored);
            $reference = $this->reference($actor, $stored, $artifact['reference']);
            if ($reference !== $expectedReference || ! hash_equals($artifact['cii_sha256'], $expectedSha256)
                || ! $prerequisites->matchesPreparedArtifact($actor, $stored, $artifact, $reference, $artifact['cii_sha256'])) {
                $this->refuse('Le CII a changé. Rechargez la facture avant de l’autoriser.');
            }
            $this->assertUnsubmitted($stored, $reference);
            $document = $prerequisites->qualifiedDocument($actor, $stored, $reference, $connection);
            $current = $this->approval($actor, $stored);
            if (($current['expires_at'] ?? 0) > now()->timestamp) {
                $this->refuse('Une autorisation est déjà active. Révoquez-la pour en créer une autre.');
            }
            $now = now()->timestamp;
            $approval = [
                'id' => (string) Str::uuid(), 'approved_by' => 'sandbox_owner',
                'approved_at' => $now, 'expires_at' => min($now + 900, $connection->access_token_expires_at->timestamp - 300),
                'user_id' => $actor->id, 'company_id' => $connection->company_id, 'invoice_id' => $stored->id,
                'connection_id' => $connection->id, 'provider_company_id' => $connection->superpdp_company_id,
                'environment' => $connection->environment, 'api_url' => $connection->api_url,
                'oauth_client_id' => $connection->oauth_client_id, 'credential_sha256' => hash('sha256', $connection->access_token),
                'document_reference' => $document->reference, 'cii_sha256' => $document->sha256,
            ];
            $this->table($stored)->updateOrInsert(['invoice_id' => $stored->id], ['approval' => json_encode($approval, JSON_THROW_ON_ERROR)]);
        });
    }

    public function revoke(User $actor, Invoice $invoice): void
    {
        $this->assertScope($actor, $invoice);
        $invoice->getConnection()->transaction(function () use ($actor, $invoice) {
            $stored = $this->lock($actor, $invoice);
            $this->assertUnsubmitted($stored);
            $this->control($stored)->update(['approval' => null]);
        });
    }

    public function assertUnsubmitted(Invoice $invoice, ?string $reference = null): void
    {
        $records = ElectronicInvoice::on($invoice->getConnectionName())->where('invoice_id', $invoice->id)->limit(2)->get();
        if ($records->isEmpty()) {
            return;
        }
        $record = $records->first();
        $attempt = $record->attempts()->latest('number')->first();
        if ($records->count() !== 1 || $record->dispatch_key !== 'superpdp:'.$invoice->id || $record->execution_mode !== 'sandbox'
            || $record->environment !== 'sandbox' || $record->status !== 'pending' || $record->provider_invoice_id !== null
            || $attempt?->status !== 'pending' || $attempt->transport_started_at !== null || $attempt->claim_token !== null
            || ($reference !== null && $record->document_reference !== $reference)) {
            $this->refuse('Une tentative a déjà été prise en charge ou doit être examinée.');
        }
    }

    public function recordRevalidation(User $actor, Invoice $invoice, string $reference): void
    {
        $this->assertScope($actor, $invoice);
        $this->table($invoice)->updateOrInsert(['invoice_id' => $invoice->id], ['revalidation_reference' => $reference, 'approval' => null]);
    }

    private function lock(User $actor, Invoice $invoice): Invoice
    {
        User::on($invoice->getConnectionName())->whereKey($actor->id)->lockForUpdate()->firstOrFail();
        $stored = $invoice->newQuery()->whereKey($invoice->id)->lockForUpdate()->firstOrFail();
        $this->assertScope($actor, $stored);

        return $stored;
    }

    private function table(Invoice $invoice): Builder
    {
        return $invoice->getConnection()->table('sandbox_invoice_emission_controls');
    }

    private function control(Invoice $invoice): Builder
    {
        return $this->table($invoice)->where('invoice_id', $invoice->id);
    }

    private function refuse(string $message): never
    {
        throw ValidationException::withMessages(['emission' => $message]);
    }
}
