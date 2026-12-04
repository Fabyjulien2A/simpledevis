<?php

namespace App\Services\SuperPdp\Emission;

use App\Models\Company;
use App\Models\Invoice;
use App\Models\User;
use App\Services\SuperPdp\CiiPreparationGuards;
use App\Services\SuperPdp\InvoiceCiiPreparationRequest;
use App\Services\SuperPdp\SandboxInvoiceProfile;
use RuntimeException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Throwable;

/** Local inspection without reservation or transport. */
class InvoiceEmissionReadiness
{
    public function __construct(private readonly OutgoingEmission $outgoing,
        private readonly CiiPreparationGuards $oauth, private readonly SandboxEmissionAuthorization $authorization,
        private readonly SandboxEmissionPrerequisites $prerequisites, private readonly HttpEmission $http,
        private readonly OwnerSandboxEmission $ownerEmission, private readonly OwnerSandboxRevalidation $revalidation,
        private readonly InvoiceCiiPreparationRequest $preparation) {}

    public function owned(User $actor, Invoice $invoice): Invoice
    {
        abort_unless($actor->exists && $invoice->user_id === $actor->id, 403);
        $stored = $invoice->newQuery()->findOrFail($invoice->id);
        abort_unless($stored->user_id === $actor->id, 403);
        abort_unless($stored->isIssued(), 404);
        $company = Company::on($stored->getConnectionName())->where('user_id', $actor->id)->first();
        abort_unless(in_array($stored->getRawOriginal('company_id'), [null, $company?->id], true), 403);

        return $stored;
    }

    public function inspect(User $actor, Invoice $invoice): array
    {
        $invoice = $this->owned($actor, $invoice);
        $groups = ['document' => ['label' => 'Document CII validé', 'messages' => []],
            'oauth' => ['label' => 'Connexion OAuth sandbox', 'messages' => []],
            'authorization' => ['label' => 'Autorisation d’émission', 'messages' => []],
            'evidence' => ['label' => 'Preuves vendeur, session et destination', 'messages' => []],
            'transport' => ['label' => 'Transport d’émission depuis l’interface', 'messages' => [
                'Le transport web reste fermé. Aucun dépôt ne peut être effectué depuis cette interface.',
                'Une autorisation distincte liée à l’UUID de la tentative réservée sera nécessaire avant tout dépôt.',
            ]]];
        if (OwnerSandboxEmission::selected($invoice) && app()->environment('sandbox') && config('app.env') === 'sandbox') {
            return $this->inspectOwner($actor, $invoice, $groups);
        }
        $reference = null;
        $httpAvailable = $this->http->available();
        if ($httpAvailable) {
            $groups['transport']['messages'] = [];
        }
        $usesPreparationResult = SandboxInvoiceProfile::is($invoice)
            && app()->environment('sandbox') && config('app.env') === 'sandbox';
        $artifact = null;
        if ($usesPreparationResult) {
            try {
                $artifact = $this->prerequisites->preparedArtifact($actor, $invoice);
            } catch (RuntimeException $error) {
                $groups['document']['messages'][] = $error->getMessage();
            }
        }
        $company = Company::on($invoice->getConnectionName())->where('user_id', $actor->id)->first();
        $connection = $company?->superPdpConnection()->first();
        $oauthPassed = false;
        try {
            $client = $usesPreparationResult ? config('services.superpdp.client_id') : config('superpdp_emission.sandbox_client_id');
            if ((! $httpAvailable && (! app()->environment('sandbox') || config('app.env') !== 'sandbox'))
                || config('services.superpdp.environment') !== 'sandbox' || config('services.superpdp.api_url') !== SandboxEmissionAuthorization::API_URL
                || ! is_string($client) || $client === '' || config('services.superpdp.client_id') !== $client || $connection === null) {
                throw new RuntimeException;
            }
            $this->oauth->connection($connection, $client);
            $oauthPassed = true;
        } catch (Throwable) {
            $groups['oauth']['messages'][] = 'Une connexion sandbox correspondante, un client OAuth explicitement autorisé et un jeton valable plus de cinq minutes sont requis. Aucun renouvellement automatique.';
        }
        $approvedReference = null;
        try {
            $approval = $this->authorization->approval();
            $candidate = $approval['document_reference'] ?? null;
            if (! is_string($candidate) || ($approval['user_id'] ?? null) !== $actor->id
                || ($approval['invoice_id'] ?? null) !== $invoice->id) {
                throw new RuntimeException('Sandbox authorization scope mismatch.');
            }
            EmissionDocument::assertReference($candidate, $actor->id, $invoice->id);
            $approvedReference = $candidate;
        } catch (Throwable) {
            $groups['authorization']['messages'][] = 'Émission désactivée ou autorisation serveur absente, expirée ou invalide. Sa durée maximale est de quinze minutes ; elle est distincte de l’autorisation CII.';
        }
        if ($artifact !== null && $approvedReference !== null) {
            try {
                $matches = $this->prerequisites->matchesPreparedArtifact($actor, $invoice, $artifact,
                    $approvedReference, $approval['cii_sha256'] ?? '');
            } catch (Throwable) {
                $matches = false;
            }
            if (! $matches) {
                $approvedReference = null;
                $groups['authorization']['messages'][] = 'L’accord opérateur ne correspond pas à la référence d’archive et à l’empreinte SHA-256 du CII préparé.';
            }
        }
        if ($approvedReference !== null && $oauthPassed && (! $usesPreparationResult || $artifact !== null)) {
            try {
                $reference = $this->prerequisites->authorize($actor, $invoice, $approvedReference)->reference;
            } catch (Throwable $error) {
                $groups['evidence']['messages'][] = match ($error->getMessage()) {
                    'Fresh timestamped real evidence required (maximum 15 minutes).' => 'Le document ou les preuves ont plus de quinze minutes, ou leur date est invalide.',
                    'Simulated cached or incomplete evidence refused.', 'Real sandbox verification evidence required.' => 'Les preuves vendeur, session et destination doivent être réelles, complètes et correspondre aux empreintes de cette facture.',
                    'Sandbox authorization scope mismatch.', 'Sandbox document authorization mismatch.' => 'L’autorisation d’émission ne correspond pas au propriétaire, à la facture, au CII ou à son empreinte.',
                    'Sandbox company or OAuth connection scope mismatch.' => 'L’accord opérateur ne correspond pas à l’entreprise ou à sa connexion OAuth.',
                    default => 'Les contrôles existants d’émission refusent le document, les preuves ou leur rattachement. Consultez les prérequis de préparation ; aucun contournement des identifiants légaux ou de fr_siren.',
                };
            }
        } else {
            $groups['evidence']['messages'][] = 'Les preuves réelles du vendeur, de sa session et de la destination ne peuvent pas être qualifiées avant la validation du document, du contexte OAuth et de l’autorisation d’émission.';
        }
        if (! $usesPreparationResult && $reference === null) {
            $groups['document']['messages'][] = 'Aucun CII privé validé et compatible avec l’autorisation d’émission actuelle.';
        }
        $status = $this->status($actor, $invoice);
        foreach ($groups as &$group) {
            $group['passed'] = $group['messages'] === [];
        }
        unset($group);

        $unclaimed = $status['awaiting_confirmation'] ?? false;
        $inSession = $status['confirmation_in_session'] ?? false;

        return ['groups' => $groups, 'status' => $status,
            'can_review' => $httpAvailable && $status['state'] === 'pending',
            'can_send' => $httpAvailable && ($status['state'] === 'none' || ($unclaimed && ! $inSession))
                && ! in_array(false, array_column($groups, 'passed'), true),
            'can_confirm' => $httpAvailable && $unclaimed && $inSession,
            'document_reference' => $reference];
    }

    private function inspectOwner(User $actor, Invoice $invoice, array $groups): array
    {
        $status = $this->status($actor, $invoice);
        $result = ['status' => $status, 'can_send' => false, 'can_review' => false, 'can_confirm' => false,
            'can_authorize' => false, 'can_revoke' => false, 'can_revalidate' => false, 'renew_evidence' => false, 'can_prepare' => false,
            'document_reference' => null, 'owner_document' => null, 'approval_expires_at' => null];
        $active = false;
        $scopeReady = false;
        $approvalStoreReady = false;
        $artifact = $qualified = $connection = $approval = null;
        try {
            $this->ownerEmission->assertScope($actor, $invoice);
            $scopeReady = true;
            $groups['transport']['messages'] = [];
        } catch (Throwable) {
            $groups['transport']['messages'] = ['L’autorisation par le propriétaire est réservée au compte vendeur habilité dans le sandbox local.'];
        }
        if ($scopeReady) {
            try {
                $artifact = $this->prerequisites->preparedArtifact($actor, $invoice);
            } catch (RuntimeException $error) {
                $groups['document']['messages'][] = $error->getMessage();
            }
            try {
                $connection = $this->ownerEmission->connection($actor, $invoice);
            } catch (Throwable) {
                $groups['oauth']['messages'][] = 'Vérifiez la connexion OAuth sandbox du vendeur. Le jeton doit rester valable plus de cinq minutes.';
            }
            if ($artifact !== null && $connection !== null) {
                try {
                    $reference = $this->ownerEmission->reference($actor, $invoice, $artifact['reference']);
                    if (! $this->prerequisites->matchesPreparedArtifact($actor, $invoice, $artifact, $reference, $artifact['cii_sha256'])) {
                        throw new RuntimeException('Le CII revalidé ne correspond plus à l’archive de préparation.');
                    }
                    $qualified = $this->prerequisites->qualifiedDocument($actor, $invoice, $reference, $connection);
                } catch (Throwable) {
                    $groups['evidence']['messages'][] = 'La validation du CII ou les preuves vendeur, session et destination sont expirées ou incompatibles. Vérifiez les parties, puis revalidez le CII archivé.';
                }
            }
            try {
                $approval = $this->ownerEmission->approval($actor, $invoice);
                $approvalStoreReady = true;
                $active = ($approval['expires_at'] ?? 0) > now()->timestamp;
                $result['approval_expires_at'] = $active ? $approval['expires_at'] : null;
            } catch (Throwable) {
                $groups['authorization']['messages'][] = 'Le registre d’autorisation sandbox est indisponible. Vérifiez que la migration sandbox a été appliquée.';
            }
        }
        if ($artifact === null || $connection === null) {
            $groups['evidence']['messages'][] = 'Un CII privé validé et une connexion OAuth sandbox sont requis pour vérifier les preuves.';
        }
        if (! $active) {
            $groups['authorization']['messages'][] = 'Le propriétaire doit autoriser explicitement le dépôt de ce CII.';
        }
        $unclaimed = $status['awaiting_confirmation'] ?? false;
        $mayChange = $scopeReady && ($status['state'] === 'none' || $unclaimed);
        if ($scopeReady && $status['state'] === 'none' && $artifact === null && $connection !== null && $approvalStoreReady && ! $active) {
            try {
                $result['can_prepare'] = $this->preparation->canPrepare($actor, $invoice);
            } catch (Throwable) {
                // The detailed preflight remains available for an invalid or inaccessible preparation.
            }
        }
        $result['can_review'] = $scopeReady && $status['state'] === 'pending';
        $result['can_revoke'] = $mayChange && $active;
        if ($mayChange && $qualified !== null && $approvalStoreReady && ! $active) {
            $result['can_authorize'] = true;
            $result['owner_document'] = ['reference' => $qualified->reference, 'sha256' => $qualified->sha256];
        }
        if ($mayChange && $qualified !== null && $active) {
            try {
                $this->prerequisites->withAuthorization($this->authorization->forHttp($actor, $invoice))
                    ->authorize($actor, $invoice, $qualified->reference);
                $result['document_reference'] = $qualified->reference;
                $matches = ($status['owner_approval_id'] ?? null) === $approval['id']
                    && ($status['confirmation_in_session'] ?? false);
                $result['can_send'] = $status['state'] === 'none' || ($unclaimed && ! $matches);
                $result['can_confirm'] = $unclaimed && $matches;
            } catch (Throwable) {
                $groups['authorization']['messages'][] = 'L’autorisation ne correspond plus au CII ou à la connexion OAuth. Révoquez-la avant de continuer.';
            }
        }
        if ($mayChange && $unclaimed && $qualified === null && $artifact !== null) {
            $groups['evidence']['messages'][] = 'La revalidation est bloquée par une tentative déjà réservée.';
        }
        if ($approvalStoreReady && $artifact !== null && $connection !== null && $qualified === null && ! $active && $status['state'] === 'none') {
            try {
                $this->revalidation->context($actor, $invoice, $artifact);
                $result['can_revalidate'] = true;
            } catch (Throwable) {
                $result['renew_evidence'] = true;
                $groups['evidence']['messages'][] = 'Des preuves récentes de Burger Queen et de Tricatel sont nécessaires avant la revalidation. Vérifiez aussi que la préparation web sandbox est activée.';
            }
        }
        foreach ($groups as &$group) {
            $group['passed'] = $group['messages'] === [];
        }

        return $result + ['groups' => $groups];
    }

    private function status(User $actor, Invoice $invoice): array
    {
        try {
            return $this->outgoing->consult($actor, $invoice, HttpEmissionConfirmation::sessionFingerprint());
        } catch (HttpExceptionInterface $error) {
            throw $error;
        } catch (Throwable) {
            return ['state' => 'review', 'label' => 'Statut d’émission indisponible, examen requis.', 'date' => null,
                'simulation' => false, 'messages' => ['Le registre sortant ne peut pas être consulté. Aucun nouvel envoi autorisé.']];
        }
    }
}
