<?php

use App\Models\SupplierInvoice;
use App\Models\User;
use Illuminate\Support\Facades\Http;

it('shows dated contradictory and late purchase events without changing historical or financial data', function () {
    expect(config('database.default'))->toBe('sqlite')
        ->and(config('database.connections.sqlite.database'))->toBe(':memory:');
    Http::preventStrayRequests();
    $this->withoutVite();
    $owner = User::factory()->create();
    $company = $owner->company()->create(['company_name' => 'Acheteur fictif']);
    $invoice = SupplierInvoice::forceCreate([
        'company_id' => $company->id, 'invoice_number' => 'EVENT-DISPLAY-FIXTURE',
        'invoice_date' => '2026-11-10', 'supplier_name' => 'Fournisseur fictif',
        'superpdp_invoice_id' => 901, 'direction' => 'in',
        'status' => 'processing', 'total_ht' => 100, 'total_vat' => 20, 'total_ttc' => 120,
        'payment_status' => 'partial', 'paid_amount' => 30, 'remaining_amount' => 90,
    ]);
    $invoice->payments()->create(['amount' => 30, 'paid_at' => '2026-11-11', 'method' => 'virement']);
    foreach ([
        [20, 'fr:203', '2026-11-12', 'Disponible pour le destinataire'],
        [21, 'fr:205', '2026-11-13', 'Approbation annoncée'],
        [22, 'fr:210', '2026-11-11', 'Refus arrivé tardivement'],
        [23, 'fr:212', '2026-11-14', 'Encaissement déclaré'],
        [24, 'fr:999', '2026-11-15', '<message fournisseur>'],
    ] as [$id, $code, $date, $message]) {
        $invoice->events()->create(['superpdp_event_id' => $id, 'event_type' => 'Libellé historique',
            'status' => $code, 'event_date' => $date, 'payload' => ['status_code' => $code, 'status_text' => $message]]);
    }
    $snapshot = fn () => [$invoice->fresh()->getRawOriginal(), $invoice->events()->get()->toArray(), $invoice->payments()->get()->toArray()];
    $before = $snapshot();

    $response = $this->actingAs($owner)->get(route('supplier-invoices.show', $invoice))->assertOk()
        ->assertSeeInOrder(['Dernier événement de suivi', 'Approuvée'])
        ->assertSeeInOrder(['Refus arrivé tardivement', 'Mise à disposition', 'Approbation annoncée', 'Paiement déclaré'])
        ->assertSee('fr:999')->assertSee('<message fournisseur>')->assertDontSee('<message fournisseur>', false)
        ->assertSee('15/11/2026 à 01:00')
        ->assertDontSee('Facture rejetée')->assertDontSee('En traitement');
    expect($response->getContent())->toMatch('/Dernier événement de suivi.*?bg-green-100 text-green-700.*?Approuvée/s')
        ->and($response->getContent())->toMatch('/bg-blue-100 text-blue-700.*?fr:203/s');

    $pdfHtml = view('supplier-invoices.pdf', ['supplierInvoice' => $invoice->fresh()->load('items', 'events'), 'company' => $company])->render();
    expect($pdfHtml)->toContain('Mise à disposition', 'Approuvée', 'Refusée', 'fr:999', 'Approbation annoncée')
        ->not->toContain('Facture rejetée', 'En traitement');
    expect($snapshot())->toBe($before);
    Http::assertNothingSent();
});
