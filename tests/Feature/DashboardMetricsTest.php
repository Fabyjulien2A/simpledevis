<?php

use App\Models\Invoice;
use App\Models\SupplierInvoice;
use App\Models\User;
use Illuminate\Support\Facades\DB;

it('aggregates only the current accounts invoices and purchases without per invoice queries', function () {
    $customer = User::factory()->create();
    $other = User::factory()->create();
    $date = now()->toDateString();
    foreach ([$customer, $other] as $owner) {
        $company = $owner->company()->create(['company_name' => 'Entreprise fictive']);
        $client = $owner->clients()->create(['company_name' => 'Client fictif']);
        $invoice = Invoice::forceCreate(['user_id' => $owner->id, 'client_id' => $client->id,
            'invoice_number' => 'FIXTURE-'.$owner->id, 'date' => $date, 'document_status' => 'issued',
            'status' => 'partiellement_payee', 'subtotal_ht' => '100.00', 'total_tva' => '20.00', 'total_ttc' => '120.00']);
        $invoice->payments()->create(['amount' => '40.00', 'paid_at' => $date]);
        $invoice->creditNotes()->forceCreate(['user_id' => $owner->id, 'date' => $date, 'status' => 'issued',
            'reason' => 'Avoir fictif', 'subtotal_ht' => '10.00', 'total_tva' => '2.00', 'total_ttc' => '12.00']);
        foreach ([null, '8.00'] as $index => $remaining) {
            SupplierInvoice::forceCreate(['company_id' => $company->id, 'invoice_number' => 'ACHAT-'.$index,
                'invoice_date' => $date, 'superpdp_invoice_id' => 100 * $owner->id + $index,
                'direction' => 'in', 'supplier_name' => 'Fournisseur fictif',
                'total_ht' => '10.00', 'total_vat' => '2.00', 'total_ttc' => '12.00', 'remaining_amount' => $remaining]);
        }
    }
    DB::enableQueryLog();
    try {
        $response = $this->actingAs($customer)->get(route('dashboard'))->assertOk();
        expect($response->viewData('amountToCollect'))->toBe(68.0)
            ->and((float) $response->viewData('supplierAmountRemaining'))->toBe(20.0)
            ->and((float) $response->viewData('monthlyRevenue'))->toBe(108.0);

        $queries = array_column(DB::getQueryLog(), 'query');
        expect(collect($queries)->filter(fn ($query) => str_contains($query, ' as "payments_sum_amount"')))->toHaveCount(1);
        expect(collect($queries)->filter(fn ($query) => str_contains($query, '"payments"."invoice_id" = ?')))->toBeEmpty();
    } finally {
        DB::disableQueryLog();
        DB::flushQueryLog();
    }
});
