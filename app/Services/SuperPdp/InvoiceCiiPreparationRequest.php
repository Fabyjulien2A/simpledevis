<?php

namespace App\Services\SuperPdp;

use App\Models\Invoice;
use App\Models\User;
use App\Services\InvoiceExportDataBuilder;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Throwable;

/** Sandbox opt-in only. The existing producer owns all conversions and reservations. */
final class InvoiceCiiPreparationRequest
{
    public function __construct(
        private readonly SuperPdpEmissionEligibilityDiagnostic $diagnostic,
        private readonly CiiPreparationReadiness $readiness,
        private readonly InvoiceExportDataBuilder $source,
        private readonly CiiPreparationGuards $guards,
        private readonly CiiPreparationEvidence $evidence,
        private readonly CiiPreparationRegistry $registry,
    ) {}

    public function canPrepare(User $actor, Invoice $invoice): bool
    {
        if ($this->registry->consult($actor, $invoice) !== null) {
            return false;
        }

        return $this->readiness->inspect($actor, $invoice, $this->diagnostic->prepareLocal($actor, $invoice))['can_prepare'];
    }

    public function prepare(User $actor, Invoice $invoice): array
    {
        abort_unless($invoice->user_id === $actor->id, 403);
        $invoice = $invoice->newQuery()->findOrFail($invoice->id);
        abort_unless($actor->exists && $invoice->user_id === $actor->id, 403);
        abort_unless($invoice->isIssued(), 404);
        if ($this->guards->productionContext($invoice)) {
            return $this->prepareProduction($actor, $invoice);
        }
        $company = $actor->company()->first();
        abort_unless($company !== null && $company->user_id === $actor->id, 403);
        // In the current schema invoices belong to a company through their owner.
        abort_unless(in_array($invoice->getRawOriginal('company_id'), [null, $company->id], true), 403);

        $productionAttempted = false;
        try {
            // The HTTP body provides no approval, reference, identity, hash or document data.
            $prepared = $this->diagnostic->prepareLocal($actor, $invoice);
            $inspection = $this->readiness->inspect($actor, $invoice, $prepared);
            $messages = [];
            foreach ($inspection['groups'] as $group) {
                foreach ($group['messages'] as $message) {
                    $messages[] = $group['label'].' : '.$message;
                }
            }
            if ($messages !== []) {
                return $this->result('refused', array_values(array_unique($messages)));
            }

            // Re-read and recheck immediately before considering an operation or stored result.
            $data = $this->source->buildElectronic($invoice);
            $hash = CiiPreparationEvidence::hash($data);
            if ($hash !== $inspection['source_sha256']) {
                return $this->result('refused', ['Les données figées ont changé pendant le contrôle. Aucune préparation déclenchée.']);
            }
            $reference = $inspection['verification_reference'];
            $ownerAuthorization = $this->guards->usesOwnerAuthorization($invoice);
            $client = $this->guards->configuration();
            $connection = $ownerAuthorization
                ? app(SandboxEvidenceReader::class)->connection($actor->id)
                : $company->superPdpConnection()->firstOrFail();
            abort_unless($connection->company_id === $company->id, 403);
            $this->guards->connection($connection, $client);
            if (! $ownerAuthorization) {
                $proofs = $this->evidence->assess($actor, $invoice, $data, $connection, $reference);
                $this->guards->authorization($actor->id, $invoice->id, $hash, $reference, $connection, $client, $proofs['live']);
            }

            // GET-safe registry read: do not reserve, expire, quarantine or reconvert anything.
            $previous = $this->registry->consult($actor, $invoice);
            if ($previous !== null) {
                if ($previous['state'] === 'completed' && $previous['result'] !== null) {
                    return $this->result('existing', ['Un résultat vérifié est déjà disponible dans la section Document CII. Aucune nouvelle conversion déclenchée.']);
                }

                return $this->result($previous['state'] === 'running' ? 'in_progress' : 'review', [
                    $previous['state'] === 'running'
                        ? 'Une préparation est déjà en cours. Aucune nouvelle conversion déclenchée.'
                        : 'La préparation précédente est interrompue ou incertaine et doit être examinée. Aucune relance automatique.',
                ]);
            }

            try {
                $this->guards->webActivation();
            } catch (\RuntimeException) {
                return $this->result('closed', ['Les prérequis sont réunis, mais le parcours HTTP de préparation réelle reste fermé. Aucun appel SUPER PDP ni document généré.']);
            }
            $gateway = null;
            if ($ownerAuthorization) {
                $payload = $prepared['prepared_data']['document'];
                $report = $this->evidence->latestSandbox($actor, $invoice, $data, $payload, $connection);
                if ($report['audit_reference'] !== $reference) {
                    return $this->result('refused', ['Les preuves ont changé pendant le contrôle. Aucune préparation déclenchée.']);
                }
                $approval = CiiWebPreparationAuthorization::issue($actor, $invoice, $data, $payload, $connection, $report);
                $gateway = SandboxCiiPreparationGateway::forInvoice($actor, $invoice, $hash, $reference, authorization: $approval);
            }

            // All authorization data comes from the server. The owner grant lives only in this gateway.
            $productionAttempted = true;
            $producer = app(InvoiceCiiPreparation::class);
            $result = $gateway === null
                ? $producer->produce($actor, $invoice, $reference)
                : $producer->produce($actor, $invoice, $reference, $gateway);
            if (($result['status'] ?? null) === 'prepared_validated') {
                return $this->result('prepared', ['Le document CII a été préparé et sa validation a réussi. Consultez le résultat et son téléchargement privé ci-dessous. Aucun envoi de facture effectué.']);
            }
            if (($result['reason'] ?? null) === 'preparation_in_progress') {
                return $this->result('in_progress', ['Une préparation est déjà en cours. Aucune nouvelle conversion déclenchée.']);
            }
            if (($result['status'] ?? null) === 'prepared_simulation') {
                return $this->result('review', ['Un document de simulation uniquement est disponible. Sa conformité réelle n’est pas établie ; aucune relance automatique ni émission.']);
            }

            return $this->result('review', [($result['status'] ?? null) === 'prepared_pending_validation'
                ? 'Le document CII est conservé, mais sa validation a échoué ou est indisponible. Consultez le résultat ; aucune relance automatique ni émission.'
                : 'La préparation est bloquée, interrompue ou incertaine et doit être examinée dans la section Document CII. Aucune relance automatique ni émission.']);
        } catch (HttpExceptionInterface $exception) {
            throw $exception;
        } catch (Throwable) {
            if ($productionAttempted) {
                return $this->result('review', ['Le résultat de préparation est incertain et doit être examiné. Consultez la section Document CII ; aucune relance automatique ni émission.']);
            }

            return $this->result('refused', ['Les prérequis ou le résultat existant ne peuvent pas être vérifiés. Aucune préparation déclenchée. Consultez les contrôles de la section Document CII.']);
        }
    }

    private function prepareProduction(User $actor, Invoice $invoice): array
    {
        try {
            $previous = $this->registry->consult($actor, $invoice);
            if ($previous !== null) {
                return match ($previous['state']) {
                    'completed' => $this->result('existing', ['Le CII est disponible dans la section Document CII.']),
                    'running' => $this->result('in_progress', ['La préparation du CII est en cours.']),
                    default => $this->result('review', ['Examinez le résultat de la préparation précédente.']),
                };
            }

            $connection = $this->guards->productionConnection($invoice);
            $data = $this->source->buildElectronic($invoice);
            $report = $this->evidence->latestProduction($actor, $invoice, $data, $connection);
            $gateway = SandboxCiiPreparationGateway::forProduction($actor, $invoice, CiiPreparationEvidence::hash($data), $report['audit_reference']);
            $result = app(InvoiceCiiPreparation::class)->produce($actor, $invoice, $report['audit_reference'], $gateway);

            return match ($result['status']) {
                'prepared_validated' => $this->result('prepared', ['Le CII validé est disponible dans la section Document CII.']),
                'blocked' => ($result['reason'] ?? null) === 'preparation_in_progress'
                    ? $this->result('in_progress', ['La préparation du CII est en cours.'])
                    : $this->result('review', ['Consultez l’état de la préparation du CII.']),
                default => $this->result('review', ['Consultez le résultat de la validation dans la section Document CII.']),
            };
        } catch (HttpExceptionInterface $exception) {
            throw $exception;
        } catch (Throwable) {
            return $this->result('refused', ['Vérifiez la connexion et les preuves des parties avant de préparer le CII.']);
        }
    }

    private function result(string $status, array $messages): array
    {
        return ['status' => $status, 'messages' => $messages];
    }
}
