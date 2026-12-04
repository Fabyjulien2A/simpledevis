<?php

namespace App\Services\SuperPdp;

use App\Models\Invoice;
use App\Models\SuperPdpConnection;
use App\Models\User;
use RuntimeException;

/** Explicit owner consent, carried by a single gateway for one POST. */
final readonly class CiiWebPreparationAuthorization
{
    private function __construct(
        private array $scope,
        private int $approvedAt,
        private int $expiresAt,
        private ?string $validationSha256,
    ) {}

    public static function issue(User $actor, Invoice $invoice, array $data, array $payload,
        SuperPdpConnection $connection, array $report, ?string $validationSha256 = null): self
    {
        abort_unless($actor->exists && $actor->id === 3 && auth()->id() === $actor->id, 403);
        $now = now()->timestamp;
        $authorization = new self(self::scope($invoice, $data, $payload, $connection, $report), $now,
            min($now + 900, $report['expires_at'], $connection->access_token_expires_at->timestamp - 300), $validationSha256);
        $authorization->assertCurrent($invoice, $data, $payload, $connection, $report);

        return $authorization;
    }

    public function assertOperation(?string $validationSha256): void
    {
        if ($this->validationSha256 !== null && $this->validationSha256 !== $validationSha256) {
            throw new RuntimeException('Seul le CII archivé autorisé peut être revalidé.');
        }
    }

    public function assertCurrent(Invoice $invoice, array $data, array $payload, SuperPdpConnection $connection, array $report): void
    {
        $guards = app(CiiPreparationGuards::class);
        $client = $guards->ownerWebActivation();
        app(SandboxEvidenceReader::class)->assertDatabase($invoice->getConnection());
        $guards->connection($connection, $client);
        $now = now()->timestamp;
        if (auth()->id() !== 3 || $invoice->user_id !== 3 || ! $invoice->isIssued()
            || ! $guards->usesOwnerAuthorization($invoice)
            || ! in_array($invoice->getRawOriginal('company_id'), [null, 3], true)
            || $connection->company_id !== 3 || $connection->id !== 1 || $connection->superpdp_company_id !== 18172
            || $connection->directory_identifier !== '000000002'
            || $this->scope !== self::scope($invoice, $data, $payload, $connection, $report)
            || $now < $this->approvedAt || $now >= $this->expiresAt
            || $this->expiresAt > min($report['expires_at'], $connection->access_token_expires_at->timestamp - 300)) {
            throw new RuntimeException('L’autorisation de préparation CII a expiré ou son périmètre a changé.');
        }
    }

    private static function scope(Invoice $invoice, array $data, array $payload, SuperPdpConnection $connection, array $report): array
    {
        return [
            'user_id' => $invoice->user_id, 'company_id' => $connection->company_id, 'connection_id' => $connection->id,
            'invoice_id' => $invoice->id, 'source_sha256' => CiiPreparationEvidence::hash($data),
            'payload_sha256' => CiiPreparationEvidence::hash($payload),
            'party_snapshot_sha256' => hash('sha256', $data['party_snapshot']),
            'emission_context_sha256' => hash('sha256', $data['emission_context']),
            'verification_reference' => $report['audit_reference'],
            'provider_company_id' => $connection->superpdp_company_id, 'environment' => $connection->environment,
            'oauth_client_id' => $connection->oauth_client_id, 'api_url' => $connection->api_url,
        ];
    }
}
