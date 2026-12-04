<?php

use App\Models\User;
use Illuminate\Support\Facades\Http;

it('classifies declared sales and collections without sending or persisting them', function (array $facts, string $transaction, string $payment) {
    Http::preventStrayRequests();
    $owner = User::factory()->create();
    $owner->company()->create(['company_name' => 'Entreprise fictive']);
    $this->actingAs($owner)->get(route('electronic-invoicing.reporting.show'))->assertOk();

    $this->post(route('electronic-invoicing.reporting.assess'), $facts + [
        'scope' => 'within', 'buyer_tax_status' => 'taxable', 'buyer_establishment' => 'france',
        'vat_due_on_collection' => 'yes',
    ])->assertOk()->assertViewHas('result', compact('transaction', 'payment'));

    $this->assertDatabaseCount('invoices', 0);
    $this->assertDatabaseCount('payments', 0);
    Http::assertNothingSent();
})->with([
    [[], 'domestic_invoice', 'collection'],
    [['buyer_establishment' => 'abroad'], 'international_b2b', 'collection'],
    [['buyer_establishment' => 'unknown'], 'review', 'review'],
    [['buyer_tax_status' => 'non_taxable', 'vat_due_on_collection' => 'no'], 'b2c', 'outside'],
    [['buyer_tax_status' => 'unknown'], 'review', 'review'],
    [['vat_due_on_collection' => 'unknown'], 'domestic_invoice', 'review'],
    [['scope' => 'outside'], 'outside', 'outside'],
    [['scope' => 'unknown'], 'review', 'review'],
]);

it('keeps invoice assessment revisions private and preserves earlier facts on correction or retry', function () {
    Http::preventStrayRequests();
    $owner = User::factory()->create();
    $company = $owner->company()->create(['company_name' => 'Entreprise fictive']);
    $client = $owner->clients()->create(['company_name' => 'Client fictif', 'client_type' => 'professional']);
    $invoice = $owner->invoices()->create(['client_id' => $client->id, 'document_status' => 'issued', 'invoice_number' => 'TEST-2026-1',
        'date' => '2026-11-09', 'status' => 'non_payee', 'subtotal_ht' => 100, 'total_tva' => 20, 'total_ttc' => 120]);
    $show = route('invoices.reporting-assessment', $invoice);
    $save = route('invoices.save-reporting-assessment', $invoice);
    $values = ['scope' => 'within', 'buyer_tax_status' => 'taxable', 'buyer_establishment' => 'abroad',
        'vat_due_on_collection' => 'yes', 'period_start' => '2026-11-01', 'period_end' => '2026-11-30', 'revision' => 0];
    $originalInvoice = $invoice->fresh()->getRawOriginal();
    $this->actingAs($owner)->get($show)->assertOk()->assertSee('Enregistrer l’évaluation');
    $this->post($save, ['period_end' => '2026-10-31'] + $values)->assertSessionHasErrors('period_end');
    $this->post($save, $values + ['company_id' => 999, 'result' => ['payment' => 'outside']])->assertRedirect($show)->assertSessionHasNoErrors();
    $this->post($save, $values)->assertRedirect($show)->assertSessionHasNoErrors();
    $first = $invoice->reportingAssessments()->sole();
    expect($first->company_id)->toBe($company->id)->and($first->revision)->toBe(1)
        ->and($first->result)->toBe(['transaction' => 'international_b2b', 'payment' => 'collection']);

    $this->post($save, ['buyer_tax_status' => 'non_taxable'] + $values)->assertRedirect($show)->assertSessionHasErrors('revision');
    $this->post($save, ['buyer_tax_status' => 'non_taxable', 'revision' => 1] + $values)->assertRedirect($show)->assertSessionHasNoErrors();
    $this->get($show)->assertOk()->assertSee('Version 2')->assertSee('Version 1')->assertSee('Données de transaction B2C');
    expect($first->fresh()->getRawOriginal())->toBe($first->getRawOriginal())
        ->and($invoice->fresh()->getRawOriginal())->toBe($originalInvoice);

    $other = User::factory()->create();
    $other->company()->create(['company_name' => 'Autre entreprise']);
    $this->actingAs($other)->get($show)->assertForbidden();
    $this->post($save, $values)->assertForbidden();
    $migration = require database_path('migrations/2026_11_30_000001_create_invoice_reporting_assessments.php');
    expect(fn () => $migration->down())->toThrow(RuntimeException::class);
    $this->assertDatabaseCount('invoice_reporting_assessments', 2);
    Http::assertNothingSent();
});

it('refuses undeclared facts and access without an account company', function () {
    $url = route('electronic-invoicing.reporting.assess');
    $this->post($url)->assertRedirect(route('login'));
    $actor = User::factory()->create();
    $this->actingAs($actor)->post($url)->assertNotFound();
    $actor->company()->create(['company_name' => 'Entreprise fictive']);
    $this->post($url)->assertSessionHasErrors(['scope', 'buyer_tax_status', 'buyer_establishment', 'vat_due_on_collection']);
});

it('projects the applicable period for transactions and payments', function (string $date, string $regime, string $flow, array $expected) {
    $period = (new \App\Services\SuperPdp\EReportingCalendar)->period(\Carbon\CarbonImmutable::parse($date), $regime, $flow);
    expect(array_values($period))->toBe($expected);
})->with([
    ['2026-11-10', 'normal_monthly', 'transaction', ['2026-11-01', '2026-11-10', null, '2026-11-20']],
    ['2028-02-20', 'normal_monthly', 'transaction', ['2028-02-11', '2028-02-20', null, '2028-03-01']],
    ['2026-12-21', 'normal_monthly', 'transaction', ['2026-12-21', '2026-12-31', null, '2027-01-10']],
    ['2026-11-21', 'normal_monthly', 'payment', ['2026-11-01', '2026-11-30', null, '2026-12-10']],
    ['2026-11-21', 'normal_quarterly', 'transaction', ['2026-11-01', '2026-11-30', null, '2026-12-10']],
    ['2026-12-25', 'franchise', 'transaction', ['2026-11-01', '2026-12-31', '2027-01-25', '2027-01-30']],
    ['2026-12-25', 'franchise', 'payment', ['2026-11-01', '2026-12-31', '2027-01-25', '2027-01-30']],
    ['2027-01-25', 'franchise', 'payment', ['2027-01-01', '2027-02-28', '2027-03-25', '2027-03-30']],
    ['2026-09-25', 'simplified', 'transaction', ['2026-09-01', '2026-09-30', '2026-10-25', '2026-10-30']],
]);

it('exports the latest local assessments and confines the review to the authenticated company', function () {
    Http::preventStrayRequests();
    $owner = User::factory()->create();
    $foreign = User::factory()->create();
    foreach ([$owner, $foreign] as $actor) {
        $company = $actor->company()->create(['company_name' => 'Entreprise fictive']);
        $client = $actor->clients()->create(['company_name' => 'Client fictif']);
        $invoice = $actor->invoices()->create(['client_id' => $client->id, 'document_status' => 'issued',
            'invoice_number' => 'FIXTURE-'.$actor->id, 'date' => '2026-11-09', 'status' => 'non_payee',
            'subtotal_ht' => 100, 'total_tva' => 20, 'total_ttc' => 120]);
        foreach (['b2c', 'international_b2b'] as $revision => $category) {
            $invoice->reportingAssessments()->create(['company_id' => $company->id, 'revision' => $revision + 1,
                'period_start' => '2026-11-01', 'period_end' => '2026-11-30',
                'facts' => ['fixture' => true], 'result' => ['transaction' => $category, 'payment' => 'collection']]);
        }
        $invoice->payments()->create(['amount' => '48.20', 'paid_at' => '2026-11-21']);
    }
    $url = route('electronic-invoicing.reporting.period');
    $this->actingAs($owner)->get($url)->assertOk()->assertSee('Calculer les totaux');
    $args = ['date' => '2026-11-09', 'regime' => 'normal_monthly', 'format' => 'json'];
    $this->get(route('electronic-invoicing.reporting.period', $args + ['flow' => 'transaction']))->assertOk()
        ->assertJsonPath('totals', [['date' => '2026-11-09', 'category' => 'international_b2b', 'count' => 1, 'amount' => '120.00']]);
    $this->get(route('electronic-invoicing.reporting.period', $args + ['flow' => 'payment']))->assertOk()
        ->assertJsonPath('totals', [['date' => '2026-11-21', 'category' => 'collection', 'count' => 1, 'amount' => '48.20']]);
    $invoice = $owner->invoices()->sole();
    $payment = $invoice->payments()->sole();
    foreach (['5.50', '20.00'] as $rate) {
        $invoice->items()->create(['description' => 'Ligne', 'quantity' => 1, 'unit_price_ht' => 50, 'line_total_ht' => 50, 'tva_rate' => $rate]);
    }
    $view = route('invoices.reporting-payment', [$invoice, $payment]);
    $save = route('invoices.save-reporting-payment', [$invoice, $payment]);
    $this->get($view)->assertOk()->assertSee('Enregistrer la ventilation');
    $this->post($save, ['revision' => 0, 'splits' => [['rate' => '2.10', 'amount' => '48.20']]])->assertSessionHasErrors('splits');
    $this->post($save, ['revision' => 0, 'splits' => [['rate' => '20.00', 'amount' => '48.19']]])->assertSessionHasErrors('splits');
    $splits = [['rate' => '20.00', 'amount' => '18.20'], ['rate' => '5.50', 'amount' => '30.00']];
    $this->post($save, ['revision' => 0, 'splits' => $splits])->assertRedirect($view)->assertSessionHasNoErrors();
    $this->post($save, ['revision' => 0, 'splits' => $splits])->assertRedirect($view)->assertSessionHasNoErrors();
    expect($payment->reportingAllocations()->count())->toBe(1);
    $this->get(route('electronic-invoicing.reporting.period', $args + ['flow' => 'payment']))->assertOk()
        ->assertJsonPath('totals', [
            ['date' => '2026-11-21', 'category' => 'allocated_collection', 'count' => 1, 'amount' => '18.20', 'vat_rate' => '20.00'],
            ['date' => '2026-11-21', 'category' => 'allocated_collection', 'count' => 1, 'amount' => '30.00', 'vat_rate' => '5.50'],
        ]);
    $corrected = [['rate' => '5.50', 'amount' => '8.20'], ['rate' => '20.00', 'amount' => '40.00']];
    $this->from($view)->post($save, ['revision' => 0, 'splits' => $corrected])->assertRedirect($view)->assertSessionHasErrors('revision');
    $this->get($view)->assertOk()->assertSee('value="18.20"', false)->assertDontSee('value="40.00"', false);
    $this->post($save, ['revision' => 1, 'splits' => $corrected])->assertRedirect($view)->assertSessionHasNoErrors();
    $this->get($view)->assertOk()->assertSee('Version 1')->assertSee('Version 2');
    $this->get(route('invoices.reporting-assessment', $invoice))->assertOk()->assertSee('Ventilé');
    $this->post(route('invoices.markAsUnpaid', $invoice))->assertStatus(409);
    expect($payment->fresh()->amount)->toBe('48.20')->and($payment->reportingAllocations()->count())->toBe(2);
    $migration = require database_path('migrations/2026_11_30_000002_create_payment_reporting_allocations.php');
    expect(fn () => $migration->down())->toThrow(RuntimeException::class);
    $otherPayment = $foreign->invoices()->sole()->payments()->sole();
    $this->get(route('invoices.reporting-payment', [$invoice, $otherPayment]))->assertNotFound();
    $this->actingAs($foreign)->get($view)->assertForbidden();
    $this->post($save, ['revision' => 2, 'splits' => $corrected])->assertForbidden();
    $this->actingAs($owner);
    $export = json_decode($this->get(route('profile.export'))->assertOk()->streamedContent(), true, flags: JSON_THROW_ON_ERROR);
    expect(array_column($export['invoices'][0]['payments'][0]['reporting_allocations'], 'amounts', 'revision'))->toEqual([
        1 => ['20.00' => '18.20', '5.50' => '30.00'], 2 => ['20.00' => '40.00', '5.50' => '8.20'],
    ]);
    $this->get(route('electronic-invoicing.reporting.period', ['date' => '2027-01-01', 'regime' => 'simplified', 'flow' => 'transaction']))
        ->assertSessionHasErrors('regime');
    Http::assertNothingSent();
});

it('keeps credit notes and exact recorded refunds visible for period review without netting the gross totals', function () {
    Http::preventStrayRequests();
    $this->travelTo(\Carbon\CarbonImmutable::parse('2026-11-21 12:00:00'));
    $owner = User::factory()->create();
    $foreign = User::factory()->create();
    foreach ([$owner, $foreign] as $actor) {
        $actor->company()->create(['company_name' => 'Entreprise fictive']);
        $client = $actor->clients()->create(['company_name' => 'Client fictif']);
        $invoice = $actor->invoices()->create(['client_id' => $client->id, 'document_status' => 'issued',
            'invoice_number' => 'FACT-'.$actor->id, 'date' => '2026-11-09', 'status' => 'non_payee', 'total_ttc' => '0.40']);
        foreach (['0.10', '0.20'] as $amount) {
            $invoice->payments()->create(['amount' => $amount, 'paid_at' => '2026-11-20']);
        }
        $this->actingAs($actor)->post(route('credit-notes.store', $invoice), ['reason' => 'Annulation fictive'])->assertSessionHas('success');
        $note = $invoice->creditNotes()->sole();
        $this->post(route('credit-notes.refund', $note))->assertSessionHas('success');
        $this->post(route('credit-notes.refund', $note))->assertSessionHas('error');
        expect($note->fresh()->refunded_amount)->toBe('0.30');
    }

    $args = ['date' => '2026-11-21', 'regime' => 'normal_monthly', 'format' => 'json'];
    $note = $owner->invoices()->sole()->creditNotes()->sole();
    $entry = ['date' => '2026-11-21', 'credit_note_number' => $note->credit_note_number, 'invoice_number' => 'FACT-'.$owner->id];
    $this->actingAs($owner)->get(route('electronic-invoicing.reporting.period', $args + ['flow' => 'payment']))->assertOk()
        ->assertJsonPath('adjustments_to_review.0', $entry + ['amount' => '0.30'])
        ->assertJsonCount(1, 'adjustments_to_review')->assertJsonPath('totals.0.amount', '0.30');
    $this->get(route('electronic-invoicing.reporting.period', $args + ['flow' => 'transaction']))->assertOk()
        ->assertJsonPath('adjustments_to_review.0.amount', '0.40')->assertJsonCount(1, 'adjustments_to_review');
    Http::assertNothingSent();
});
