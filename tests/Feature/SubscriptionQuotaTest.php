<?php

use App\Models\User;
use Illuminate\Support\Facades\Http;

it('applies the same account quotas to creation duplication and conversion', function (bool $subscribed) {
    Http::preventStrayRequests();
    $owner = User::factory()->create();
    $other = User::factory()->create();
    if ($subscribed) {
        $owner->subscriptions()->create([
            'type' => 'default', 'stripe_id' => 'sub_quota_fixture', 'stripe_status' => 'active',
        ]);
    }
    for ($i = 1; $i <= $owner->freeClientsLimit(); $i++) {
        $owner->clients()->create(['company_name' => 'Client '.$i]);
    }
    $client = $owner->clients()->firstOrFail();
    for ($i = 1; $i <= $owner->freeQuotesLimit(); $i++) {
        $owner->quotes()->create(['client_id' => $client->id, 'quote_number' => 'TEST-DEVIS-'.$i,
            'date' => '2026-11-30', 'status' => 'brouillon']);
    }
    $quote = $owner->quotes()->firstOrFail();
    for ($i = 1; $i <= $owner->freeInvoicesLimit(); $i++) {
        $owner->invoices()->create(['client_id' => $client->id, 'date' => '2026-11-30',
            'document_status' => 'draft', 'status' => 'non_payee']);
    }
    $invoice = $owner->invoices()->firstOrFail();
    $invoicePayload = [
        'action' => 'draft', 'client_id' => $client->id, 'date' => '2026-11-30',
        'items' => [['description' => 'Prestation', 'quantity' => '1', 'unit_price_ht' => '100',
            'tva_rate' => '20', 'unit_code' => 'HUR', 'tax_treatment' => 'taxable']],
    ];
    $this->actingAs($owner);
    foreach ([
        [route('clients.store'), ['company_name' => 'Nouveau client', 'client_type' => 'professional', 'country_code' => 'FR']],
        [route('quotes.store'), ['client_id' => $client->id, 'tva_rate' => 20,
            'items' => [['description' => 'Prestation', 'quantity' => 1, 'price' => 100]]]],
        [route('quotes.duplicate', $quote), []],
        [route('invoices.store'), $invoicePayload],
        [route('invoices.duplicate', $invoice), []],
        [route('quotes.convertToInvoice', $quote), []],
    ] as [$url, $payload]) {
        $blockedCreation = [
            route('clients.store') => [route('clients.create'), 'Tu as atteint la limite de 5 clients.'],
            route('quotes.store') => [route('quotes.create'), 'Tu as atteint la limite de 10 devis.'],
            route('invoices.store') => [route('invoices.create'), 'Vous avez atteint la limite de factures de l’offre gratuite.'],
        ][$url] ?? null;
        if (! $subscribed && $blockedCreation !== null) {
            [$create, $message] = $blockedCreation;
            $this->from($create)->post($url, $payload)
                ->assertRedirect($create)->assertSessionHasNoErrors();
            $this->get($create)->assertOk()
                ->assertSee('role="alert"', false)->assertSee($message);

            continue;
        }

        $this->post($url, $payload)->assertRedirect()->assertSessionHas($subscribed ? 'success' : 'error')
            ->assertSessionHasNoErrors();
    }
    expect($owner->clients()->count())->toBe($owner->freeClientsLimit() + ($subscribed ? 1 : 0))
        ->and($owner->quotes()->count())->toBe($owner->freeQuotesLimit() + ($subscribed ? 2 : 0))
        ->and($owner->invoices()->count())->toBe($owner->freeInvoicesLimit() + ($subscribed ? 3 : 0))
        ->and($quote->fresh()->status)->toBe($subscribed ? 'accepte' : 'brouillon');

    $this->get(route('invoices.show', $invoice))->assertOk();
    $this->actingAs($other)->post(route('invoices.duplicate', $invoice))->assertForbidden();
    $this->post(route('quotes.duplicate', $quote))->assertForbidden();
    Http::assertNothingSent();
})->with([false, true]);
