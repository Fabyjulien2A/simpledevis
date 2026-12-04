<?php

use App\Models\User;

beforeEach(function () {
    $this->owner = User::factory()->create();
    $company = $this->owner->company()->create(['company_name' => 'Entreprise de test']);
    $this->purchase = $company->supplierInvoices()->create([
        'superpdp_invoice_id' => 10, 'direction' => 'in', 'invoice_number' => 'TEST-10', 'invoice_date' => '2026-11-03',
        'supplier_name' => 'Fournisseur de test', 'total_ht' => '0.25', 'total_vat' => '0.05', 'total_ttc' => '0.30',
    ]);
    $this->paymentData = ['paid_at' => '2026-11-04', 'method' => 'wire'];
    $this->actingAs($this->owner);
});

it('directs a new account to its business settings from purchases', function () {
    $new = User::factory()->create();
    $this->actingAs($new)->get(route('supplier-invoices.index'))->assertRedirect(route('company.edit'));
    $this->get(route('company.edit'))->assertOk()->assertSee('role="alert"', false)
        ->assertSee('Renseignez votre entreprise pour accéder à vos factures fournisseurs.');
});

it('applies the exact cent balance for additions changes and deletions of supplier payments', function () {
    $purchase = $this->purchase;
    $store = route('supplier-invoices.payments.store', $purchase);
    $show = route('supplier-invoices.show', $purchase);
    $this->post($store, ['amount' => '0.10'] + $this->paymentData)->assertRedirect($show)->assertSessionHasNoErrors();
    $first = $purchase->payments()->sole();
    $this->post($store, ['amount' => '0.20'] + $this->paymentData)->assertRedirect($show)->assertSessionHasNoErrors();
    expect($purchase->fresh()->paid_amount)->toBe('0.30')->and($purchase->fresh()->remaining_amount)->toBe('0.00')
        ->and($purchase->fresh()->payment_status)->toBe('paid');
    $editing = route('supplier-invoices.show', ['supplierInvoice' => $purchase, 'modifier_paiement' => $first->id]);
    $this->get($editing)->assertOk()->assertSee('Modifier le règlement du')
        ->assertSee('name="_method" value="PUT"', false)->assertSee('max="0.10"', false);
    $this->post($store, ['amount' => '0.01'] + $this->paymentData)->assertRedirect($show)->assertSessionHasErrors('amount');
    $this->put(route('supplier-invoices.payments.update', [$purchase, $first]), ['amount' => '0.11'] + $this->paymentData)
        ->assertRedirect($editing)->assertSessionHasErrors('amount');
    $this->put(route('supplier-invoices.payments.update', [$purchase, $first]), ['amount' => '0.05'] + $this->paymentData)
        ->assertRedirect($show)->assertSessionHasNoErrors();
    expect($purchase->fresh()->paid_amount)->toBe('0.25')->and($purchase->fresh()->remaining_amount)->toBe('0.05');
    $this->delete(route('supplier-invoices.payments.destroy', [$purchase, $first]))->assertRedirect($show);
    expect($purchase->fresh()->paid_amount)->toBe('0.20')->and($purchase->fresh()->remaining_amount)->toBe('0.10')
        ->and($purchase->fresh()->payment_status)->toBe('partial');
});

it('keeps supplier payments scoped to the invoice and its owner', function () {
    $purchase = $this->purchase;
    $payment = $purchase->payments()->create(['amount' => '0.10'] + $this->paymentData);
    $another = $purchase->replicate();
    $another->superpdp_invoice_id = 11;
    $another->save();
    $this->delete(route('supplier-invoices.payments.destroy', [$another, $payment]))->assertNotFound();
    $other = User::factory()->create();
    $other->company()->create(['company_name' => 'Autre entreprise']);
    $this->actingAs($other)->put(route('supplier-invoices.payments.update', [$purchase, $payment]),
        ['amount' => '0.20'] + $this->paymentData)->assertForbidden();
    expect($payment->fresh()->amount)->toBe('0.10');
});
