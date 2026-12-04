<?php

namespace App\Http\Controllers;

use App\Models\Invoice;
use App\Services\SuperPdp\Verification\InvoicePartyVerification;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Throwable;

final class InvoicePartyVerificationController extends Controller
{
    public function __invoke(Request $request, Invoice $invoice, InvoicePartyVerification $verification): RedirectResponse
    {
        $actor = $request->user();
        abort_unless($invoice->user_id === $actor->id, 403);
        abort_unless($invoice->isIssued() && $verification->webAvailable($invoice), 404);

        try {
            $report = $verification->verify($actor, $invoice, 'production');
            $message = match ($report['status']) {
                'refused' => 'Le contrôle des parties a échoué. Vérifiez la connexion et les informations de facturation.',
                'ambiguous' => 'Les résultats sont ambigus. Vérifiez les informations figées et l’adresse déclarée.',
                default => 'Une preuve valide manque. Vérifiez la connexion et les informations de facturation.',
            };
            if ($verification->current($actor, $invoice) !== null) {
                return redirect()->route('invoices.electronic-preparation', $invoice);
            }
        } catch (HttpException $exception) {
            throw $exception;
        } catch (Throwable) {
            $message = 'Le rapport de vérification est momentanément indisponible.';
        }

        return redirect()->route('invoices.electronic-preparation', $invoice)->with('party_verification_error', $message);
    }
}
