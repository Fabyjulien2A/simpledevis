<?php

namespace App\Http\Controllers;

use App\Services\SuperPdp\SandboxOAuthTokenRefresh;
use App\Services\SuperPdp\SandboxOAuthUnavailable;
use App\Services\SuperPdp\SuperPdpInvoiceService;
use App\Services\SuperPdp\SuperPdpOAuthService;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;
use RuntimeException;
use Throwable;

class SuperPdpController extends Controller
{
    public function __construct(
        private readonly SuperPdpOAuthService $oauthService,
        private readonly SuperPdpInvoiceService $invoiceService
    ) {}

    /**
     * Affiche la page de configuration SUPER PDP.
     */
    public function index(SandboxOAuthTokenRefresh $refresh): View
    {
        $company = auth()->user()->company;

        abort_unless(
            $company,
            404,
            'Aucune entreprise associée à ce compte.'
        );

        $connection = $company->superPdpConnection;
        $connectionState = $refresh->webStatus($connection) ?? $this->oauthService->productionWebStatus($connection);

        $receivedInvoicesCount = $company
            ->supplierInvoices()
            ->count();

        return view('electronic-invoicing.index', compact(
            'company',
            'connection',
            'connectionState',
            'receivedInvoicesCount'
        ));
    }

    public function refreshConnection(Request $request, SandboxOAuthTokenRefresh $refresh): RedirectResponse
    {
        abort_unless($refresh->webAvailable(), 404);

        $back = redirect()->route('electronic-invoicing.index', status: 303);
        try {
            $result = $refresh->runForWeb($request->user());
        } catch (Throwable) {
            return $back->with('error', 'Impossible de renouveler cette connexion SUPER PDP. Vérifiez son état dans cette page.');
        }

        if ($result['status'] === 'refused_or_uncertain') {
            return $back->with('error', 'Le renouvellement SUPER PDP a échoué. Reconnectez votre entreprise pour autoriser de nouveau SimpleDevis.');
        }

        if (! $result['token_valid_for_documentary_test']) {
            return $back->with('error', 'Le nouveau jeton SUPER PDP expire trop tôt. Réessayez dans un instant.');
        }

        return $back->with('success', $result['status'] === 'already_valid'
            ? 'Votre connexion SUPER PDP est déjà active.'
            : 'Votre connexion SUPER PDP a été renouvelée.');
    }

    /**
     * Redirige l'utilisateur vers l'autorisation SUPER PDP.
     */
    public function connect(): RedirectResponse
    {
        $user = auth()->user();
        $company = $user->company;

        abort_unless(
            $company,
            404,
            'Aucune entreprise associée à ce compte.'
        );

        try {
            // The service validates the owned company and its explicit sandbox
            // binding, or requires the existing French SIRET identity.
            $authorizationUrl = $this->oauthService
                ->getAuthorizationUrl(
                    $company,
                    $user->email
                );

            return redirect()->away($authorizationUrl, 303);
        } catch (Throwable $exception) {
            report($exception);

            return redirect()
                ->route('electronic-invoicing.index')
                ->with(
                    'error',
                    'Impossible de démarrer la connexion à SUPER PDP.'
                );
        }
    }

    /**
     * Traite le retour OAuth de SUPER PDP.
     */
    public function callback(Request $request): RedirectResponse
    {
        if ($request->filled('error')) {
            $this->oauthService->cancelAuthorization();

            return redirect()->route('electronic-invoicing.index')
                ->with('error', 'Autorisation SUPER PDP refusée ou annulée. Recommencez la connexion.');
        }

        if (! $request->filled('code') || ! $request->filled('state')
            || ! is_string($request->input('code')) || ! is_string($request->input('state'))) {
            $this->oauthService->cancelAuthorization();

            return redirect()->route('electronic-invoicing.index')->with('error', 'Retour OAuth incomplet. Recommencez la connexion.');
        }

        $validated = $request->validate([
            'code' => ['required', 'string'],
            'state' => ['required', 'string'],
        ]);

        try {
            $this->oauthService->exchangeAuthorizationCode(
                $validated['code'],
                $validated['state']
            );

            return redirect()
                ->route('electronic-invoicing.index')
                ->with(
                    'success',
                    'Votre entreprise est maintenant connectée à SUPER PDP.'
                );
        } catch (RuntimeException $exception) {
            report($exception);

            return redirect()
                ->route('electronic-invoicing.index')
                ->with('error', $exception->getMessage());
        } catch (Throwable $exception) {
            report($exception);

            return redirect()
                ->route('electronic-invoicing.index')
                ->with(
                    'error',
                    'Une erreur inattendue est survenue pendant la connexion.'
                );
        }
    }

    /**
     * Synchronise les nouvelles factures SUPER PDP.
     */
    public function syncInvoices(): RedirectResponse
    {
        $company = auth()->user()->company;

        abort_unless(
            $company,
            404,
            'Aucune entreprise associée à ce compte.'
        );

        $connection = $company->superPdpConnection;

        $sandbox = app()->environment('sandbox');
        if (! $connection || (! $sandbox && $connection->status !== 'connected')) {
            return redirect()
                ->route('electronic-invoicing.index')
                ->with(
                    'error',
                    $sandbox ? SandboxOAuthUnavailable::RECONNECT : 'Connectez d’abord votre entreprise à SUPER PDP.'
                );
        }

        try {
            $count = $this->invoiceService->synchronize($connection);

            $message = $count > 0
                ? "{$count} facture(s) synchronisée(s) avec succès."
                : 'Aucune nouvelle facture à synchroniser.';

            return redirect()
                ->route('supplier-invoices.index')
                ->with('success', $message);
        } catch (SandboxOAuthUnavailable $exception) {
            return redirect()->route('electronic-invoicing.index')->with('error', $exception->getMessage());
        } catch (Throwable $exception) {
            if ($sandbox) {
                return redirect()->route('electronic-invoicing.index')->with('error', SandboxOAuthUnavailable::UNAVAILABLE);
            }
            logger()->warning('Synchronisation manuelle SUPER PDP impossible.', [
                'connection_id' => $connection->id,
                'error_type' => $exception::class,
                'http_status' => $exception instanceof RequestException ? $exception->response->status() : null,
            ]);
            $message = $exception instanceof RequestException
                ? 'SUPER PDP a refusé la récupération des factures.'
                : 'Impossible de synchroniser les factures SUPER PDP.';

            return redirect()->route('electronic-invoicing.index')->with('error', $message);
        }
    }

    /**
     * Déconnecte SUPER PDP dans SimpleDevis.
     *
     * La révocation distante du token sera ajoutée plus tard.
     */
    public function disconnect(): RedirectResponse
    {
        $this->oauthService->cancelAuthorization();
        $company = auth()->user()->company;

        abort_unless(
            $company,
            404,
            'Aucune entreprise associée à ce compte.'
        );

        $connection = $company->superPdpConnection;

        if ($connection) {
            $connection->update([
                'access_token' => null,
                'refresh_token' => null,
                'access_token_expires_at' => null,
                'reception_enabled' => false,
                'status' => 'disconnected',
            ]);
        }

        return redirect()
            ->route('electronic-invoicing.index')
            ->with(
                'success',
                'La connexion SUPER PDP a été désactivée dans SimpleDevis.'
            );
    }
}
