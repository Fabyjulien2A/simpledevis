<?php

namespace App\Http\Controllers;

use App\Models\ElectronicInvoice;
use App\Models\Invoice;
use App\Services\SuperPdp\CiiPreparationRegistry;
use App\Services\SuperPdp\Emission\HttpEmissionConfirmation;
use App\Services\SuperPdp\Emission\OutgoingEmission;
use App\Services\SuperPdp\Emission\ProductionEmissionTransport;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Throwable;

final class ProductionInvoiceEmissionController
{
    public function __invoke(Request $request, Invoice $invoice, string $operation, CiiPreparationRegistry $registry): RedirectResponse
    {
        $owner = $request->user();
        abort_unless($invoice->user_id === $owner->id, 403);
        abort_unless(in_array($operation, ['reserve', 'confirm', 'refresh'], true)
            && ProductionEmissionTransport::enabled($invoice, $operation === 'refresh' ? 'reads' : 'send'), 404);
        $back = redirect()->route('invoices.electronic-preparation', $invoice, 303);
        $transport = new ProductionEmissionTransport($owner, $invoice);
        $service = new OutgoingEmission($transport, $transport);
        $key = 'production-emission.'.$invoice->id;
        try {
            if ($operation === 'reserve') {
                $result = $registry->consult($owner, $invoice);
                abort_unless(($result['state'] ?? null) === 'completed' && ($result['result']['status'] ?? null) === 'prepared_validated'
                    && HttpEmissionConfirmation::sessionFingerprint() !== null, 409);
                $attempt = $service->reserve($owner, $invoice, $result['result']['artifact']['reference']);
                if ($attempt->status === 'pending' && $attempt->transport_started_at === null) {
                    $request->session()->put($key, ['expires' => now()->addMinutes(15)->timestamp, 'binding' => $transport->confirmationBinding($attempt)]);
                }

                return $back;
            }

            $record = ElectronicInvoice::on($invoice->getConnectionName())->where('invoice_id', $invoice->id)->sole();
            $transport->assertRegistryScope($record);
            $attempt = $record->attempts()->latest('number')->firstOrFail();
            if ($operation === 'confirm') {
                $grant = $request->session()->get($key);
                abort_unless(is_array($grant), 403);
                if (($grant['expires'] ?? 0) <= now()->timestamp) {
                    $request->session()->forget($key);

                    return $back->with('production_emission_error', 'La confirmation a expiré. Demandez à nouveau l’envoi.');
                }
                $service->dispatch($owner, $record, $attempt->id, fn ($locked, $current) => $transport->confirm($locked, $current, $grant));
                $request->session()->forget($key);
            } elseif ($attempt->status === 'accepted') {
                $service->syncEvents($owner, $record);
            } else {
                $attempt = $service->recoverInterrupted($owner, $record, $attempt->id);
                if ($attempt->status === 'unknown') {
                    $service->reconcile($owner, $record, $attempt->id);
                }
            }

            return $back;
        } catch (HttpExceptionInterface $exception) {
            throw $exception;
        } catch (Throwable) {
            if ($operation === 'confirm') {
                $request->session()->forget($key);
            }

            return $back->with('production_emission_error', 'Vérifiez le document, la connexion et l’état du dépôt avant de poursuivre.');
        }
    }
}
