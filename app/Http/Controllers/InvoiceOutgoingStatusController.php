<?php

namespace App\Http\Controllers;

use App\Services\SuperPdp\Emission\SandboxOutgoingStatusSync;
use App\Services\SuperPdp\ReadOnlyOAuthPrerequisiteException;
use App\Services\SuperPdp\SandboxOAuthUnavailable;
use Illuminate\Cache\RateLimiter;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Throwable;

final class InvoiceOutgoingStatusController extends Controller
{
    public function __invoke(Request $request, int $invoice, SandboxOutgoingStatusSync $sync): RedirectResponse
    {
        $actor = $request->user();
        $back = redirect()->route('invoices.show', $invoice, 303);
        try {
            $record = $sync->recordForSync($actor, $invoice);
            // The sandbox's default array cache is process-local.
            $cache = Cache::store('file');
            $limiter = new RateLimiter($cache);
            $key = 'sandbox-outgoing-status:'.$actor->id;
            $cache->lock($key.':rate-lock', 10)->block(1, function () use ($limiter, $key): void {
                if ($limiter->tooManyAttempts($key, 3)) {
                    abort(429, 'Trop de demandes de synchronisation. Veuillez réessayer.', ['Retry-After' => (string) $limiter->availableIn($key)]);
                }
                $limiter->hit($key, 60);
            });
            $result = $sync->synchronize($actor, $record);
            if ($result === null) {
                return $back->with('error', 'Une synchronisation est déjà en cours pour cette facture.');
            }

            $message = $result['processed'] === 0
                ? 'Aucun nouvel événement SUPER PDP.'
                : 'Synchronisation terminée. '.($result['processed'] === 1 ? '1 nouvel événement.' : $result['processed'].' nouveaux événements.');
            if ($result['has_after']) {
                $message .= ' D’autres événements restent à synchroniser.';
            }

            return $back->with('success', $message);
        } catch (HttpExceptionInterface|ModelNotFoundException $exception) {
            throw $exception;
        } catch (ReadOnlyOAuthPrerequisiteException $exception) {
            $message = in_array($exception->reason, [
                'access_token_expiry_missing', 'access_token_expired', 'access_token_expiring_soon', 'access_token_missing',
            ], true) ? SandboxOAuthUnavailable::RENEW : SandboxOAuthUnavailable::RECONNECT;

            return $back->with('error', $message);
        } catch (SandboxOAuthUnavailable $exception) {
            return $back->with('error', $exception->getMessage());
        } catch (Throwable) {
            return $back->with('error', 'Synchronisation des statuts temporairement indisponible.');
        }
    }
}
