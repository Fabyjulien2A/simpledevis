<?php

namespace App\Http\Controllers;

use App\Models\Invoice;
use App\Models\Payment;
use App\Services\SuperPdp\SandboxInvoiceProfile;
use Brick\Math\BigDecimal;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Validation\ValidationException;

final class PaymentReportingAllocationController
{
    public function show(Request $request, Invoice $invoice, Payment $payment): Response
    {
        $rates = $this->rates($request, $invoice, $payment);
        $current = $payment->reportingAllocations()->latest('revision')->first();
        $history = $payment->reportingAllocations()->latest('revision')->simplePaginate(10);

        return response()->view('electronic-invoicing.reporting-payment', compact('invoice', 'payment', 'rates', 'current', 'history'))
            ->header('Cache-Control', 'private, no-store');
    }

    public function save(Request $request, Invoice $invoice, Payment $payment): RedirectResponse
    {
        $rates = $this->rates($request, $invoice, $payment);
        $values = $request->validate([
            'revision' => 'required|integer|min:0', 'splits' => ['required', 'array', 'max:'.count($rates)],
            'splits.*' => 'required|array:rate,amount', 'splits.*.rate' => 'required|string|distinct',
            'splits.*.amount' => ['nullable', 'regex:/\A[0-9]{1,10}(?:\.[0-9]{1,2})?\z/'],
        ]);
        $saved = $invoice->getConnection()->transaction(function () use ($request, $invoice, $payment, $values) {
            $locked = $invoice->newQuery()->whereKey($invoice->id)->lockForUpdate()->firstOrFail();
            $payment = $locked->payments()->whereKey($payment->id)->lockForUpdate()->firstOrFail();
            $rates = $this->rates($request, $locked, $payment);
            $total = BigDecimal::zero();
            $amounts = [];
            foreach ($values['splits'] as $part) {
                if (! in_array($part['rate'], $rates, true)) {
                    throw ValidationException::withMessages(['splits' => 'Utilisez les taux figurant sur la facture.']);
                }
                $amount = BigDecimal::of($part['amount'] ?? '0')->toScale(2);
                if ($amount->isPositive()) {
                    $amounts[$part['rate']] = (string) $amount;
                    $total = $total->plus($amount);
                }
            }
            if ($amounts === [] || ! $total->isEqualTo($payment->amount)) {
                throw ValidationException::withMessages(['splits' => 'La ventilation doit correspondre exactement au montant encaissé.']);
            }
            ksort($amounts);
            $current = $payment->reportingAllocations()->latest('revision')->first();
            if ($current?->amounts === $amounts) {
                return true;
            }
            $revision = $current?->revision ?? 0;
            if ((int) $values['revision'] !== $revision) {
                return false;
            }
            $payment->reportingAllocations()->create(['revision' => $revision + 1, 'amounts' => $amounts]);

            return true;
        });

        $redirect = redirect()->route('invoices.reporting-payment', [$invoice, $payment]);

        return $saved ? $redirect->with('status', 'Ventilation enregistrée.')
            : $redirect->withErrors(['revision' => 'Une autre version a été enregistrée. Consultez les montants actuels avant de les corriger.']);
    }

    private function rates(Request $request, Invoice $invoice, Payment $payment): array
    {
        abort_unless($invoice->user_id === $request->user()->id, 403);
        abort_unless($invoice->isIssued() && ! app()->environment('sandbox') && ! SandboxInvoiceProfile::is($invoice)
            && $payment->invoice_id === $invoice->id, 404);
        $company = $request->user()->company()->firstOrFail();
        abort_unless(in_array($invoice->getRawOriginal('company_id'), [null, $company->id], true), 403);
        $current = $invoice->reportingAssessments()->where('company_id', $company->id)->latest('revision')->first();
        abort_unless(($current?->result['payment'] ?? null) === 'collection', 409,
            'Confirmez d’abord l’exigibilité à l’encaissement dans le dossier e-reporting de la facture.');

        return $invoice->items()->get(['tva_rate'])->pluck('tva_rate')->filter(fn ($rate) => $rate !== null)->unique()->sort()->values()->all();
    }
}
