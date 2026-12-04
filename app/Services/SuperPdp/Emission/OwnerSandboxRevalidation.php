<?php

namespace App\Services\SuperPdp\Emission;

use App\Models\ElectronicInvoice;
use App\Models\Invoice;
use App\Models\User;
use App\Services\InvoiceExportDataBuilder;
use App\Services\SuperPdp\CiiPreparationEvidence;
use App\Services\SuperPdp\CiiPreparationGuards;
use App\Services\SuperPdp\CiiWebPreparationAuthorization;
use App\Services\SuperPdp\PreparedCiiArchive;
use App\Services\SuperPdp\SandboxCiiPreparationGateway;
use App\Services\SuperPdp\SuperPdpInvoicePayloadBuilder;
use App\Services\SuperPdp\Verification\VerificationAuditStore;
use RuntimeException;

final class OwnerSandboxRevalidation
{
    public function __construct(private readonly OwnerSandboxEmission $emission,
        private readonly SandboxEmissionPrerequisites $prerequisites, private readonly PreparedCiiArchive $archives,
        private readonly VerificationAuditStore $audits, private readonly CiiPreparationEvidence $evidence,
        private readonly CiiPreparationGuards $guards, private readonly InvoiceExportDataBuilder $source,
        private readonly SuperPdpInvoicePayloadBuilder $builder) {}

    /** Qualification only. No remote call or state change. */
    public function context(User $actor, Invoice $invoice, array $artifact): array
    {
        $connection = $this->emission->connection($actor, $invoice);
        $this->guards->ownerWebActivation();
        $data = $this->source->buildElectronic($invoice);
        $payload = $this->builder->buildFromData($data);
        $report = $this->evidence->latestSandbox($actor, $invoice, $data, $payload, $connection);
        $archive = $this->archives->readValidated($actor, $invoice, $artifact['reference']);
        $scopedReport = array_replace($report, ['cii_archive_reference' => $artifact['reference'], 'cii_sha256' => $artifact['cii_sha256']]);
        $this->prerequisites->assertRevalidationProofs($invoice, $connection,
            $archive['manifest'] + ['revalidated_from' => $artifact['reference']], $scopedReport);

        return [$connection, $data, $payload, $report, $archive['xml'], $scopedReport];
    }

    public function revalidate(User $actor, Invoice $invoice): void
    {
        $this->emission->assertScope($actor, $invoice);
        $this->audits->withSandboxPartiesLock($actor, $invoice, function () use ($actor, $invoice) {
            $this->assertNoReservation($actor, $invoice);
            $artifact = $this->prerequisites->preparedArtifact($actor, $invoice);
            [$connection, $data, $payload, $report, $xml, $scopedReport] = $this->context($actor, $invoice, $artifact);
            $current = $this->emission->reference($actor, $invoice, $artifact['reference']);
            try {
                $this->prerequisites->qualifiedDocument($actor, $invoice, $current, $connection);

                return;
            } catch (RuntimeException) {
                // The archived bytes are already verified locally. Only their validation is renewed.
            }
            $authorization = CiiWebPreparationAuthorization::issue($actor, $invoice, $data, $payload, $connection, $report, $artifact['cii_sha256']);
            $gateway = SandboxCiiPreparationGateway::forInvoice($actor, $invoice, CiiPreparationEvidence::hash($data), $report['audit_reference'],
                authorization: $authorization);
            $validation = $gateway->validate($xml);
            if ($validation->source !== 'live') {
                throw new RuntimeException('Une validation sandbox réelle est requise.');
            }
            $invoice->getConnection()->transaction(function () use ($actor, $invoice, $artifact, $scopedReport, $validation) {
                User::on($invoice->getConnectionName())->whereKey($actor->id)->lockForUpdate()->firstOrFail();
                $stored = $invoice->newQuery()->whereKey($invoice->id)->lockForUpdate()->firstOrFail();
                $this->assertNoReservation($actor, $stored);
                $currentArtifact = $this->prerequisites->preparedArtifact($actor, $stored);
                [, , , $report] = $this->context($actor, $stored, $currentArtifact);
                if ($artifact !== $currentArtifact || $report['audit_reference'] !== $scopedReport['audit_reference']) {
                    throw new RuntimeException('La facture ou ses preuves ont changé pendant la revalidation.');
                }
                unset($scopedReport['audit_reference']);
                $evidence = $this->audits->store($actor, $stored, $scopedReport);
                $result = $this->archives->storeRevalidated($actor, $stored, $artifact['reference'], $validation, $evidence);
                $this->prerequisites->qualifiedDocument($actor, $stored, $result['reference'], $this->emission->connection($actor, $stored));
                $this->emission->recordRevalidation($actor, $stored, $result['reference']);
            });
        });
    }

    private function assertNoReservation(User $actor, Invoice $invoice): void
    {
        $approval = $this->emission->approval($actor, $invoice);
        if (($approval['expires_at'] ?? 0) > now()->timestamp
            || ElectronicInvoice::on($invoice->getConnectionName())->where('invoice_id', $invoice->id)->exists()) {
            throw new RuntimeException('Révoquez l’autorisation avant la revalidation. Une tentative existante doit être examinée.');
        }
    }
}
