<?php

namespace App\Services\SuperPdp;

use App\Models\Company;
use App\Models\Invoice;
use App\Models\SuperPdpConnection;
use App\Models\User;
use App\Services\InvoiceExportDataBuilder;
use App\Services\SuperPdp\Verification\TricatelPublicationScope;
use App\Services\SuperPdp\Verification\VerificationAuditStore;
use Bluerock\SuperPdp\Requests\Companies\GetCompanyMeRequest;
use Bluerock\SuperPdp\Requests\DirectoryEntries\ListDirectoryEntriesRequest;
use Bluerock\SuperPdp\Requests\Sessions\GetSessionMeRequest;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

final class SandboxPartyVerification
{
    public function __construct(
        private readonly SandboxEvidenceReader $reader,
        private readonly SandboxInvoiceEvidence $evidence,
        private readonly VerificationAuditStore $audits,
        private readonly InvoiceExportDataBuilder $source,
        private readonly SuperPdpInvoicePayloadBuilder $payload,
    ) {}

    public function sellerStatus(User $actor, Invoice $invoice): array
    {
        if (! SandboxInvoiceProfile::available() || ! $this->eligible($invoice) || $actor->id !== $invoice->user_id) {
            return ['state' => 'unavailable'];
        }
        try {
            $report = $this->audits->latestSandboxParties($actor, $invoice);
            $state = $this->sellerState($invoice, $report);
            $result = ['state' => $state];
            if (in_array($state, ['pending_buyer', 'passed'], true)) {
                $result['expires_at'] = $report['expires_at'];
            }
            if ($state === 'pending_buyer') {
                $result['approval_link'] = URL::temporarySignedRoute('invoices.sandbox-parties.tricatel',
                    Carbon::createFromTimestamp($report['expires_at']), ['invoice' => $invoice, 'challenge' => $report['id']]);
            }

            return $result;
        } catch (Throwable) {
            return ['state' => 'error'];
        }
    }

    public function verifySeller(User $actor, Invoice $invoice, bool $renew = false): void
    {
        SandboxInvoiceProfile::assertRuntime();
        abort_unless(auth()->id() === 3 && $actor->id === 3 && $actor->exists, 403);
        abort_unless($this->eligible($invoice), 404);
        $this->reader->assertDatabase($invoice->getConnection());
        $this->audits->withSandboxPartiesLock($actor, $invoice, function () use ($actor, $invoice, $renew) {
            $previous = $this->audits->latestSandboxParties($actor, $invoice);
            $state = $this->sellerState($invoice, $previous);
            if ($state === 'pending_buyer' || ($state === 'passed' && ! $renew)) {
                return;
            }
            $this->audits->storeSandboxParties($actor, $invoice, [
                'schema_version' => 1, 'kind' => SandboxInvoiceEvidence::KIND, 'id' => (string) Str::uuid(),
                'user_id' => 3, 'invoice_id' => $invoice->id, 'status' => 'error', 'emission_ready' => false,
            ]);
            $sourceHash = $this->sourceHash($invoice);
            $payloadHash = CiiPreparationEvidence::hash($this->payload->build($invoice));
            $connection = $this->reader->connection(3);
            $assertScope = function () use ($invoice, $sourceHash, $payloadHash, $connection) {
                $this->assertUnchanged($invoice, $sourceHash, $connection);
                if ($payloadHash !== CiiPreparationEvidence::hash($this->payload->build($invoice))) {
                    throw new RuntimeException('Le document sandbox a changé.');
                }
            };
            $assertScope();
            $company = $this->reader->read(new GetCompanyMeRequest, $connection, $assertScope);
            $session = $this->reader->read(new GetSessionMeRequest, $connection, $assertScope);
            $directory = $this->reader->read(new ListDirectoryEntriesRequest, $connection, $assertScope);
            $assertScope();
            $report = $this->evidence->sellerReport($actor, $invoice, $company, $session, $directory);
            if (in_array(false, array_column($report['checks'], 'verified'), true)) {
                $report['status'] = 'refused';
            }
            $report['seller_identity'] = ['number_scheme' => 'sandbox', 'number' => $connection->directory_identifier];
            $report['payload_sha256'] = $payloadHash;
            $report['sdk_provenance'] = ['seller_identity' => $company->provenance($connection),
                'seller_session' => $session->provenance($connection), 'seller_directory' => $directory->provenance($connection)];
            $report['expires_at'] = min(strtotime($company->observedAt), strtotime($session->observedAt),
                strtotime($directory->observedAt)) + 900;
            $this->audits->storeSandboxParties($actor, $invoice, $report);
        });
    }

    public function buyerStatus(User $actor, Invoice $invoice, string $challenge): string
    {
        $this->assertBuyer($actor, $invoice);
        $report = $this->audits->latestSandboxParties(User::findOrFail(3), $invoice);
        abort_unless(($report['id'] ?? null) === $challenge, 404);

        return $this->reportState($invoice, $report);
    }

    public function verifyBuyer(User $actor, Invoice $invoice, string $challenge): void
    {
        $company = $this->assertBuyer($actor, $invoice);
        $this->reader->assertDatabase($invoice->getConnection());
        // The owner model selects the audit namespace only. The session remains Tricatel's.
        $owner = User::findOrFail(3);
        $this->audits->withSandboxPartiesLock($owner, $invoice, function () use ($actor, $company, $owner, $invoice, $challenge) {
            $report = $this->audits->latestSandboxParties($owner, $invoice);
            abort_unless(($report['id'] ?? null) === $challenge, 404);
            if ($this->reportState($invoice, $report) !== 'pending_buyer') {
                return;
            }
            $connection = $this->reader->connection(4);
            TricatelPublicationScope::assertOwnedCompany($actor, $company, $connection);
            abort_unless($this->reader->ready($connection), 422);
            unset($report['audit_reference']);
            $this->audits->storeSandboxParties($owner, $invoice, array_replace($report, ['status' => 'error']));
            $assertScope = function () use ($invoice, $report, $connection) {
                if (now()->timestamp >= $report['expires_at']) {
                    throw new RuntimeException('Les preuves vendeur ont expiré.');
                }
                $this->assertUnchanged($invoice, $report['source_sha256'], $connection);
            };
            $proof = $this->reader->read(new ListDirectoryEntriesRequest, $connection, $assertScope);
            $assertScope();
            $report = $this->evidence->withBuyer($report, $proof, $connection);
            if ($report['checks']['buyer_destination']['verified'] !== true) {
                $report['status'] = 'refused';
            }
            $report['buyer_oauth_credential_sha256'] = hash('sha256', $connection->access_token);
            $report['sdk_provenance']['buyer_destination'] = $proof->provenance($connection);
            $report['expires_at'] = min($report['expires_at'], strtotime($proof->observedAt) + 900);
            $this->audits->storeSandboxParties($owner, $invoice, $report);
        });
    }

    private function assertBuyer(User $actor, Invoice $invoice): Company
    {
        SandboxInvoiceProfile::assertRuntime();
        abort_unless(auth()->id() === 4 && $actor->id === 4 && $actor->exists, 403);
        abort_unless($this->eligible($invoice), 404);
        $company = $actor->company()->whereKey(4)->firstOrFail();
        TricatelPublicationScope::assertOwnedCompany($actor, $company);

        return $company;
    }

    private function eligible(Invoice $invoice): bool
    {
        return $invoice->user_id === 3 && ! in_array($invoice->id, [81, 83], true)
            && $invoice->isIssued() && SandboxInvoiceProfile::is($invoice)
            && in_array($invoice->getRawOriginal('company_id'), [null, 3], true)
            && ($invoice->emission_context['buyer_company_id'] ?? null) === 4;
    }

    private function sourceHash(Invoice $invoice): string
    {
        $stored = $invoice->newQuery()->findOrFail($invoice->id);
        abort_unless($this->eligible($stored), 404);

        return CiiPreparationEvidence::hash($this->source->buildElectronic($stored));
    }

    private function assertUnchanged(Invoice $invoice, string $sourceHash, SuperPdpConnection $connection): void
    {
        $this->reader->assertDatabase($invoice->getConnection());
        $fresh = $this->reader->connection($connection->company_id);
        if (auth()->id() !== $fresh->company_id || ! $this->reader->ready($fresh)
            || ! hash_equals($connection->access_token, $fresh->access_token)
            || ! hash_equals($sourceHash, $this->sourceHash($invoice))) {
            throw new RuntimeException('Le contexte sandbox a changé.');
        }
    }

    private function reportState(Invoice $invoice, ?array $report): string
    {
        if ($report === null) {
            return 'needed';
        }
        if (! in_array($report['status'], ['pending_buyer', 'passed'], true)) {
            return 'error';
        }
        if (now()->timestamp >= $report['expires_at'] || $report['source_sha256'] !== $this->sourceHash($invoice)) {
            return 'expired';
        }

        return $report['status'];
    }

    private function sellerState(Invoice $invoice, ?array $report): string
    {
        $state = $this->reportState($invoice, $report);
        if (in_array($state, ['pending_buyer', 'passed'], true)) {
            $connection = $this->reader->connection(3);
            if (! $this->reader->ready($connection)
                || $report['oauth_credential_sha256'] !== hash('sha256', $connection->access_token)) {
                return 'expired';
            }
            $this->evidence->assertReport($invoice, $this->source->buildElectronic($invoice), $connection, $report);
        }

        return $state;
    }
}
