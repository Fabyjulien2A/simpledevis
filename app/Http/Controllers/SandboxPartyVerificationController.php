<?php

namespace App\Http\Controllers;

use App\Models\Invoice;
use App\Services\SuperPdp\Emission\OwnerSandboxEmission;
use App\Services\SuperPdp\SandboxPartyVerification;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Throwable;

final class SandboxPartyVerificationController extends Controller
{
    public function __construct(private readonly SandboxPartyVerification $verification) {}

    public function seller(Request $request, Invoice $invoice, OwnerSandboxEmission $emission): RedirectResponse
    {
        $back = redirect()->route('invoices.electronic-preparation', $invoice, 303);
        $renew = $request->boolean('renew_evidence');
        if ($renew) {
            $emission->assertScope($request->user(), $invoice);
        }
        try {
            $this->verification->verifySeller($request->user(), $invoice, $renew);
        } catch (HttpExceptionInterface $exception) {
            throw $exception;
        } catch (Throwable) {
            return $back->with('sandbox_parties_error', 'La vérification vendeur n’a pas abouti. Vérifiez votre connexion SUPER PDP puis réessayez.');
        }

        return $back;
    }

    public function buyer(Request $request, Invoice $invoice, string $challenge): Response
    {
        try {
            $state = $this->verification->buyerStatus($request->user(), $invoice, $challenge);
        } catch (HttpExceptionInterface $exception) {
            throw $exception;
        } catch (Throwable) {
            $state = 'error';
        }

        return response()->view('invoices.sandbox-party-tricatel', ['state' => $state])
            ->header('Cache-Control', 'private, no-store')
            ->header('Referrer-Policy', 'no-referrer');
    }

    public function confirmBuyer(Request $request, Invoice $invoice, string $challenge): RedirectResponse
    {
        $back = redirect()->to($request->fullUrl(), 303)->header('Referrer-Policy', 'no-referrer');
        try {
            $this->verification->verifyBuyer($request->user(), $invoice, $challenge);
        } catch (HttpExceptionInterface $exception) {
            if ($exception->getStatusCode() !== 422) {
                throw $exception;
            }

            return $back->with('sandbox_parties_error', 'Renouvelez la connexion SUPER PDP depuis le compte Tricatel, puis réessayez.');
        } catch (Throwable) {
            return $back->with('sandbox_parties_error', 'La vérification de Tricatel n’a pas abouti.');
        }

        return $back;
    }
}
