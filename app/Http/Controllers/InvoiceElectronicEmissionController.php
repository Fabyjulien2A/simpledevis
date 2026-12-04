<?php

namespace App\Http\Controllers;

use App\Models\Invoice;
use App\Services\SuperPdp\Emission\HttpEmission;
use App\Services\SuperPdp\Emission\InvoiceEmissionReadiness;
use App\Services\SuperPdp\Emission\OwnerSandboxEmission;
use App\Services\SuperPdp\Emission\OwnerSandboxRevalidation;
use App\Services\SuperPdp\InvoiceCiiPreparationRequest;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Throwable;

/** Two explicit POST steps and local recovery; no automatic refresh or retry. */
final class InvoiceElectronicEmissionController extends Controller
{
    public function __invoke(Request $request, Invoice $invoice, InvoiceEmissionReadiness $readiness, HttpEmission $emission,
        OwnerSandboxEmission $ownerEmission, InvoiceCiiPreparationRequest $preparation): RedirectResponse
    {
        $invoice = $readiness->owned($request->user(), $invoice);
        $key = 'emission_confirmation.'.$invoice->id;
        if ($request->input('step') === 'prepare') {
            $ownerEmission->assertScope($request->user(), $invoice);
            $ownerEmission->assertUnsubmitted($invoice);
            $result = $preparation->prepare($request->user(), $invoice);

            return $this->backToEmission($invoice, $result['messages']);
        }
        if (in_array($request->input('step'), ['authorize', 'revoke'], true)) {
            $ownerEmission->assertScope($request->user(), $invoice);
            if ($request->input('step') === 'authorize') {
                $selection = $request->validate(['authorize_deposit' => 'required|accepted', 'document_reference' => 'required|string|max:512',
                    'cii_sha256' => 'required|regex:/\A[a-f0-9]{64}\z/D']);
            }
            try {
                if ($request->input('step') === 'authorize') {
                    $ownerEmission->issue($request->user(), $invoice, $selection['document_reference'], $selection['cii_sha256']);
                    $message = 'Dépôt autorisé. Vous pouvez réserver une tentative et la confirmer séparément.';
                } else {
                    $ownerEmission->revoke($request->user(), $invoice);
                    $request->session()->forget($key);
                    $message = 'Autorisation de dépôt révoquée.';
                }
            } catch (HttpExceptionInterface $error) {
                throw $error;
            } catch (ValidationException $error) {
                $message = $error->getMessage();
            } catch (Throwable) {
                $message = 'Impossible d’enregistrer cette action. Consultez les prérequis d’émission.';
            }

            return $this->backToEmission($invoice, [$message]);
        }
        if ($emission->available()) {
            if ($request->input('step') === 'review') {
                $emission->review($request->user(), $invoice);
                $messages = ['Registre local examiné. Aucun dépôt ni aucune relance effectués.'];
            } elseif ($request->input('step') === 'reserve') {
                $inspection = $readiness->inspect($request->user(), $invoice);
                abort_unless($inspection['can_send'], 422);
                $reservation = $emission->reserve($request->user(), $invoice, $inspection['document_reference']);
                if ($reservation['token'] !== null) {
                    $request->session()->put($key, ['uuid' => $reservation['attempt']->reference,
                        'token' => $reservation['token'], 'expires_at' => $reservation['expires_at']]);
                }
                $messages = ['Tentative réservée. Confirmez explicitement cette tentative avant son expiration.'];
            } else {
                $request->validate(['confirm_emission' => 'required|accepted', 'attempt_reference' => 'required|uuid', 'confirmation_token' => 'required|string|max:128']);
                $attempt = $emission->confirm($request->user(), $invoice, $request->string('attempt_reference')->toString(), $request->string('confirmation_token')->toString());
                if ($attempt->status !== 'pending') {
                    $request->session()->forget($key);
                }
                $messages = [match ($attempt->status) {
                    'accepted' => $emission->simulated() ? 'Simulation de dépôt acceptée. Aucun dépôt réel.' : 'Dépôt sandbox accepté par SUPER PDP.',
                    'rejected' => 'Dépôt refusé. Aucun nouvel envoi automatique.',
                    default => 'Résultat incertain ou interrompu : examen requis, aucune relance automatique.',
                }];
            }

            return $this->backToEmission($invoice, $messages);
        }
        $messages = [];
        if (! in_array($request->input('confirm_emission'), ['1', 1, true, 'yes', 'on'], true)) {
            $messages[] = 'Confirmez explicitement la demande d’envoi électronique avant tout dépôt.';
        } else {
            $inspection = $readiness->inspect($request->user(), $invoice);
            foreach ($inspection['groups'] as $group) {
                foreach ($group['messages'] as $message) {
                    $messages[] = $group['label'].' : '.$message;
                }
            }
            $messages[] = 'Aucun dépôt effectué : le transport HTTP reste désactivé dans cette configuration, même après confirmation.';
        }

        return $this->backToEmission($invoice, array_values(array_unique($messages)));
    }

    public function revalidate(Request $request, Invoice $invoice, InvoiceEmissionReadiness $readiness,
        OwnerSandboxEmission $ownerEmission, OwnerSandboxRevalidation $revalidation): RedirectResponse
    {
        $invoice = $readiness->owned($request->user(), $invoice);
        $ownerEmission->assertScope($request->user(), $invoice);
        $request->validate(['revalidate_cii' => 'required|accepted']);
        try {
            $revalidation->revalidate($request->user(), $invoice);
            $message = 'La validation du CII archivé est à jour. Le document et son empreinte sont identiques.';
        } catch (HttpExceptionInterface $error) {
            throw $error;
        } catch (Throwable) {
            $message = 'La revalidation du CII archivé n’a pas abouti. Vérifiez les preuves et l’état de l’envoi.';
        }

        return $this->backToEmission($invoice, [$message]);
    }

    private function backToEmission(Invoice $invoice, array $messages): RedirectResponse
    {
        return redirect()->to(route('invoices.show', $invoice).'#electronic-emission', 303)
            ->with('emission_request_messages', $messages);
    }
}
