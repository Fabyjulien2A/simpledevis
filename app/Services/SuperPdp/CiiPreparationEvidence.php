<?php

namespace App\Services\SuperPdp;

use App\Models\Invoice;
use App\Models\SuperPdpConnection;
use App\Models\User;
use App\Services\SuperPdp\Emission\SandboxEmissionAuthorization;
use App\Services\SuperPdp\Verification\VerificationAuditStore;
use RuntimeException;

/** Reuses immutable party evidence. No GET, refresh, inferred route or send permission. */
final class CiiPreparationEvidence
{
    public function __construct(private readonly VerificationAuditStore $audits) {}

    public function assess(User $actor, Invoice $invoice, array $data, SuperPdpConnection $connection, string $reference): array
    {
        return $this->assessReport($invoice, $data, $connection, $this->audits->read($actor, $invoice, $reference));
    }

    public function latestProduction(User $actor, Invoice $invoice, array $data, SuperPdpConnection $connection): array
    {
        $report = $this->audits->latestQualifiedParties($actor, $invoice);
        if ($report === null || ! $this->assessReport($invoice, $data, $connection, $report, environment: 'production')['live']) {
            throw new RuntimeException('Vérifiez les parties de la facture pour obtenir des preuves récentes.');
        }

        return $report;
    }

    public function assessProduction(User $actor, Invoice $invoice, array $data, SuperPdpConnection $connection, string $reference): array
    {
        return $this->assessReport($invoice, $data, $connection, $this->audits->read($actor, $invoice, $reference), environment: 'production');
    }

    public function latestSandbox(User $actor, Invoice $invoice, array $data, array $payload, SuperPdpConnection $connection): array
    {
        abort_unless($actor->exists && auth()->id() === $actor->id && $actor->id === $invoice->user_id, 403);
        SandboxInvoiceProfile::assertRuntime();
        $report = $this->audits->latestSandboxParties($actor, $invoice);
        if (! SandboxInvoiceProfile::is($invoice) || $report === null
            || ($report['payload_sha256'] ?? null) !== self::hash($payload)) {
            throw new RuntimeException('Aucun rapport sandbox complet ne correspond à cette facture figée.');
        }
        $assessed = $this->assessReport($invoice, $data, $connection, $report, ['seller_directory']);
        if (! $assessed['live']) {
            throw new RuntimeException('Des preuves sandbox réelles sont requises.');
        }
        $firstObservation = min(array_map(fn ($check) => strtotime($check['observed_at']),
            array_intersect_key($report['checks'], array_flip(['buyer_destination', 'seller_identity', 'seller_session', 'seller_directory']))));
        $expiresAt = $report['expires_at'] ?? null;
        if (! is_int($expiresAt) || $expiresAt <= now()->timestamp || $expiresAt > $firstObservation + 900) {
            throw new RuntimeException('Fresh party evidence required (maximum 15 minutes).');
        }

        return $report;
    }

    private function assessReport(Invoice $invoice, array $data, SuperPdpConnection $connection, array $report, array $additionalChecks = [], string $environment = 'sandbox'): array
    {
        if (SandboxInvoiceProfile::is($invoice)) {
            app(SandboxInvoiceEvidence::class)->assertReport($invoice, $data, $connection, $report);
        } elseif (($report['kind'] ?? null) === SandboxInvoiceEvidence::KIND) {
            throw new RuntimeException('Une preuve sandbox ne qualifie pas une facture française.');
        }
        if ($environment === 'production' && (SandboxInvoiceProfile::is($invoice) || ($report['kind'] ?? null) !== 'invoice_parties'
            || ($report['contract_version'] ?? null) !== SuperPdpInvoicePayloadValidator::SCHEMA_VERSION
            || ($report['oauth_binding'] ?? null) !== [
                'connection_id' => $connection->id, 'credential_sha256' => $connection->credentialGeneration(),
                'company_id' => $connection->company_id, 'provider_company_id' => $connection->superpdp_company_id,
                'environment' => $connection->environment, 'oauth_client_id' => $connection->oauth_client_id, 'api_url' => $connection->api_url,
                'access_expires_at' => $connection->access_token_expires_at?->timestamp,
            ])) {
            throw new RuntimeException('La preuve ne correspond plus à la connexion SUPER PDP.');
        }
        if (($report['status'] ?? null) !== 'passed' || ($report['expected_environment'] ?? null) !== $environment
            || $connection->environment !== $environment
            || ($report['expected_provider_company_id'] ?? null) !== $connection->superpdp_company_id
            || ($report['expected_oauth_client_id'] ?? null) !== $connection->oauth_client_id
            || ($report['expected_api_url'] ?? null) !== SandboxEmissionAuthorization::API_URL
            || ($report['source_sha256'] ?? null) !== self::hash($data)
            || ($report['party_snapshot_sha256'] ?? null) !== hash('sha256', $data['party_snapshot'])
            || ($report['emission_context_sha256'] ?? null) !== hash('sha256', $data['emission_context'])) {
            throw new RuntimeException('Party evidence does not match the historical invoice or sandbox company.');
        }
        $this->fresh($report['checked_at'] ?? null);
        $live = true;
        foreach (['buyer_destination', 'seller_identity', 'seller_session', ...$additionalChecks] as $key) {
            $check = $report['checks'][$key] ?? [];
            $source = $check['source'] ?? null;
            if (($check['status'] ?? null) !== 'passed' || ! in_array($source, ['live', 'simulated', 'cached'], true)
                || ($check['verified'] ?? null) !== ($source === 'live')
                || ! is_string($check['response_sha256'] ?? null) || ! preg_match('/\A[a-f0-9]{64}\z/D', $check['response_sha256'])) {
                throw new RuntimeException('Complete matching party evidence required.');
            }
            $this->fresh($check['observed_at'] ?? null);
            $live = $live && $source === 'live';
        }

        return ['live' => $live, 'report' => $report];
    }

    public static function hash(array $data): string
    {
        return hash('sha256', json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }

    public function fresh(mixed $value): void
    {
        if (! is_string($value) || ! preg_match('/\A[0-9]{4}-[0-9]{2}-[0-9]{2}T/', $value)
            || ($time = strtotime($value)) === false || $time > now()->timestamp || $time < now()->subMinutes(15)->timestamp) {
            throw new RuntimeException('Fresh party evidence required (maximum 15 minutes).');
        }
    }
}
