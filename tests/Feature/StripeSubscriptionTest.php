<?php

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Stripe\ApiRequestor;
use Stripe\HttpClient\ClientInterface;

beforeEach(function () {
    $this->subscriber = User::factory()->create(['stripe_id' => 'cus_fixture']);
    $this->otherSubscriber = User::factory()->create(['stripe_id' => 'cus_other_fixture']);
    $this->signingSecret = bin2hex(random_bytes(32));
    config(['cashier.webhook.secret' => $this->signingSecret, 'cashier.secret' => 'sk_test_offline_fixture']);
    $this->subscriptionEvent = [
        'id' => 'evt_subscription_fixture',
        'type' => 'customer.subscription.created',
        'livemode' => false,
        'data' => ['object' => [
            'id' => 'sub_fixture', 'customer' => 'cus_fixture', 'status' => 'active',
            'items' => ['data' => [[
                'id' => 'si_fixture', 'quantity' => 1, 'price' => ['id' => 'price_fixture', 'product' => 'prod_fixture'],
            ]]],
        ]],
    ];
    $this->stripeReads = 0;
    $this->webhook = function (bool $valid = true, array $current = [], int $status = 200) {
        $payload = json_encode($this->subscriptionEvent, JSON_THROW_ON_ERROR);
        $timestamp = time();
        $hash = hash_hmac('sha256', $timestamp.'.'.$payload, $valid ? $this->signingSecret : 'invalid-fixture');
        $client = $this->createMock(ClientInterface::class);
        $client->method('request')->willReturnCallback(function ($method, $url) use ($current, $status) {
            expect($method)->toBe('get')->and(parse_url($url, PHP_URL_PATH))->toBe('/v1/subscriptions/sub_fixture');
            $this->stripeReads++;
            $body = $current + [
                'object' => 'subscription', 'livemode' => false,
            ] + $this->subscriptionEvent['data']['object'];

            return [json_encode($body, JSON_THROW_ON_ERROR), $status, []];
        });
        ApiRequestor::setHttpClient($client);
        try {
            return $this->call('POST', route('cashier.webhook'), [], [], [], [
                'CONTENT_TYPE' => 'application/json', 'HTTP_STRIPE_SIGNATURE' => "t={$timestamp},v1={$hash}",
            ], $payload);
        } finally {
            ApiRequestor::setHttpClient(null);
        }
    };
});

it('does not grant a subscription from a Checkout return or a forged session identifier', function () {
    $this->actingAs($this->subscriber)->get(route('billing.success', ['session_id' => 'cs_fixture']))
        ->assertOk()->assertSee('Activation en cours')->assertDontSee('Abonnement actif');

    expect($this->subscriber->fresh()->isSubscribed())->toBeFalse();
});

it('keeps Checkout closed without a server price or configured signing', function () {
    $this->actingAs($this->subscriber);
    config(['services.stripe.pro_price_id' => null]);
    $this->post(route('billing.subscribe', 'pro'), ['price' => 'price_supplied_by_browser'])->assertStatus(503);
    config(['services.stripe.pro_price_id' => 'price_fixture', 'cashier.webhook.secret' => null]);
    $this->post(route('billing.subscribe', 'pro'))->assertStatus(503);
    $this->post(route('billing.subscribe', 'unknown'))->assertNotFound();
});

it('refuses webhooks without configured signing or with an invalid signature', function () {
    ($this->webhook)(false)->assertForbidden();
    $this->postJson(route('cashier.webhook'), $this->subscriptionEvent)->assertForbidden();
    config(['cashier.webhook.secret' => null]);
    ($this->webhook)()->assertStatus(503);

    expect($this->subscriber->subscriptions()->count())->toBe(0);
    expect($this->stripeReads)->toBe(0);
});

it('accepts signed subscription delivery once and derives account access from the local register', function () {
    ($this->webhook)()->assertSuccessful();
    ($this->webhook)()->assertSuccessful();

    expect($this->subscriber->subscriptions()->count())->toBe(1)
        ->and($this->stripeReads)->toBe(1)
        ->and($this->subscriber->fresh()->isSubscribed())->toBeTrue()
        ->and($this->otherSubscriber->fresh()->isSubscribed())->toBeFalse();
    $this->actingAs($this->subscriber->fresh())->get(route('billing.success'))->assertOk()->assertSee('Abonnement actif');
    $this->post(route('billing.subscribe', 'pro'))->assertRedirect(route('billing.index'));
    $migration = require database_path('migrations/2026_11_29_000002_create_stripe_subscription_webhook_receipts.php');
    expect(fn () => $migration->down())->toThrow(RuntimeException::class, 'Le registre Stripe contient des reçus à conserver.');
    $this->assertDatabaseCount('stripe_subscription_webhook_receipts', 1);
});

it('does not open an unbound billing portal using a customer identifier from the browser', function () {
    $this->actingAs(User::factory()->create())->post(route('billing.portal'), ['customer' => 'cus_other_fixture'])
        ->assertRedirect(route('billing.index'))->assertSessionHas('error');
});

it('keeps an account open while a Checkout session can still create an initial subscription', function () {
    $client = $this->createMock(ClientInterface::class);
    $client->expects($this->once())->method('request')->willReturnCallback(function ($method, $url, $headers, $params) {
        expect($method)->toBe('get')->and($params['customer'])->toBe('cus_fixture');

        return [json_encode(['object' => 'list', 'has_more' => false, 'data' => [[
            'object' => 'checkout.session', 'id' => 'cs_open', 'mode' => 'subscription',
            'customer' => 'cus_fixture', 'status' => 'open', 'metadata' => ['user_id' => (string) $this->subscriber->id, 'plan' => 'pro'],
        ]]], JSON_THROW_ON_ERROR), 200, []];
    });
    ApiRequestor::setHttpClient($client);
    try {
        $this->actingAs($this->subscriber)->delete(route('profile.destroy'), ['password' => 'password'])
            ->assertRedirect(route('profile.edit'))->assertSessionHasErrorsIn('userDeletion', 'account');
    } finally {
        ApiRequestor::setHttpClient(null);
    }
    expect($this->subscriber->fresh())->not->toBeNull();
});

it('starts Checkout and opens the portal using only the authenticated Stripe customer and configured price', function () {
    config(['services.stripe.pro_price_id' => 'price_fixture', 'cashier.secret' => 'sk_test_offline_fixture']);
    $client = $this->createMock(ClientInterface::class);
    $calls = [];
    $client->expects($this->exactly(3))->method('request')->willReturnCallback(
        function ($method, $url, $headers, $params) use (&$calls) {
            $path = parse_url($url, PHP_URL_PATH);
            $calls[] = [$method, $path, $params];
            $body = match ($path) {
                '/v1/checkout/sessions' => $method === 'get'
                    ? ['object' => 'list', 'data' => [], 'has_more' => false]
                    : ['object' => 'checkout.session', 'id' => 'cs_fixture', 'customer' => 'cus_fixture', 'status' => 'open',
                        'url' => 'https://checkout.example.invalid/session'],
                '/v1/billing_portal/sessions' => ['object' => 'billing_portal.session', 'id' => 'bps_fixture', 'url' => 'https://billing.example.invalid/session'],
                default => throw new LogicException('Unexpected Stripe fixture path'),
            };

            return [json_encode($body, JSON_THROW_ON_ERROR), 200, []];
        },
    );
    ApiRequestor::setHttpClient($client);
    try {
        $this->actingAs($this->subscriber)->post(route('billing.subscribe', 'pro'), [
            'price' => 'price_supplied_by_browser', 'customer' => 'cus_other_fixture',
        ])->assertRedirect('https://checkout.example.invalid/session');
        $this->post(route('billing.portal'), ['customer' => 'cus_other_fixture'])->assertRedirect('https://billing.example.invalid/session');
    } finally {
        ApiRequestor::setHttpClient(null);
    }

    expect($calls[0][2]['customer'])->toBe('cus_fixture')->and($calls[1][2]['line_items'][0]['price'])->toBe('price_fixture')
        ->and($calls[1][2]['customer'])->toBe('cus_fixture')
        ->and($calls[2][2]['customer'])->toBe('cus_fixture')
        ->and($this->subscriber->fresh()->isSubscribed())->toBeFalse();
});

it('reuses an owned open Checkout or waits until the initial subscription is resolved', function (string $status) {
    config(['services.stripe.pro_price_id' => 'price_fixture']);
    $client = $this->createMock(ClientInterface::class);
    $expectedCalls = match ($status) {'expired subscription' => 3, 'complete' => 2, default => 1};
    $client->expects($this->exactly($expectedCalls))->method('request')->willReturnCallback(
        function ($method, $url) use ($status) {
            if ($method === 'post') {
                expect($status)->toBe('expired subscription')->and(parse_url($url, PHP_URL_PATH))->toBe('/v1/checkout/sessions');

                return ['{"object":"checkout.session","id":"cs_new_fixture","customer":"cus_fixture","status":"open","url":"https://checkout.example.invalid/new"}', 200, []];
            }
            expect($method)->toBe('get');
            $body = match (parse_url($url, PHP_URL_PATH)) {
                '/v1/checkout/sessions' => ['object' => 'list', 'has_more' => false, 'data' => [[
                    'object' => 'checkout.session', 'id' => 'cs_fixture', 'customer' => 'cus_fixture', 'mode' => 'subscription',
                    'status' => in_array($status, ['changed price', 'open'], true) ? 'open' : 'complete', 'subscription' => 'sub_fixture',
                    'url' => 'https://checkout.example.invalid/session', 'metadata' => ['user_id' => (string) $this->subscriber->id,
                        'plan' => 'pro', 'price_id' => $status === 'changed price' ? 'price_old' : 'price_fixture'],
                ]]],
                '/v1/subscriptions/sub_fixture' => ['object' => 'subscription', 'customer' => 'cus_fixture', 'id' => 'sub_fixture',
                    'status' => $status === 'expired subscription' ? 'incomplete_expired' : 'active'],
                default => throw new LogicException('Unexpected Stripe fixture path'),
            };

            return [json_encode($body, JSON_THROW_ON_ERROR), 200, []];
        },
    );
    ApiRequestor::setHttpClient($client);
    try {
        $response = $this->actingAs($this->subscriber)->post(route('billing.subscribe', 'pro'));
        if ($status === 'open') {
            $response->assertRedirect('https://checkout.example.invalid/session');
        } elseif ($status === 'expired subscription') {
            $response->assertRedirect('https://checkout.example.invalid/new');
        } else {
            $response->assertRedirect(route('billing.index'))->assertSessionHas('error');
        }
    } finally {
        ApiRequestor::setHttpClient(null);
    }
    expect($this->subscriber->fresh()->isSubscribed())->toBeFalse();
})->with(['open', 'complete', 'changed price', 'expired subscription']);

it('can page to an older open Checkout and verify the configured price from its line item', function () {
    config(['services.stripe.pro_price_id' => 'price_fixture']);
    $client = $this->createMock(ClientInterface::class);
    $client->expects($this->exactly(3))->method('request')->willReturnCallback(function ($method, $url, $headers, $params) {
        $customer = 'cus_fixture';
        $path = parse_url($url, PHP_URL_PATH);
        expect($method)->toBe('get');
        if ($path === '/v1/checkout/sessions/cs_legacy/line_items') {
            $body = ['object' => 'list', 'has_more' => false, 'data' => [[
                'object' => 'item', 'id' => 'li_fixture', 'quantity' => 1, 'price' => ['object' => 'price', 'id' => 'price_fixture'],
            ]]];
        } else {
            expect($path)->toBe('/v1/checkout/sessions')->and($params['customer'])->toBe($customer);
            $after = $params['starting_after'] ?? null;
            expect($after)->toBeIn([null, 'cs_other']);
            $body = ['object' => 'list', 'url' => '/v1/checkout/sessions', 'has_more' => $after === null,
                'data' => [$after === null
                    ? ['object' => 'checkout.session', 'customer' => $customer, 'id' => 'cs_other', 'mode' => 'payment']
                    : ['object' => 'checkout.session', 'customer' => $customer, 'id' => 'cs_legacy', 'mode' => 'subscription',
                        'status' => 'open', 'url' => 'https://checkout.example.invalid/legacy',
                        'metadata' => ['user_id' => (string) $this->subscriber->id, 'plan' => 'pro']]]];
        }

        return [json_encode($body, JSON_THROW_ON_ERROR), 200, []];
    });
    ApiRequestor::setHttpClient($client);
    try {
        $this->actingAs($this->subscriber)->post(route('billing.subscribe', 'pro'))->assertRedirect('https://checkout.example.invalid/legacy');
    } finally {
        ApiRequestor::setHttpClient(null);
    }
});

it('shares the customer binding and creation key across an uncertain Checkout retry', function () {
    config(['services.stripe.pro_price_id' => 'price_fixture']);
    $user = User::factory()->create();
    $keys = [];
    $client = $this->createMock(ClientInterface::class);
    $client->expects($this->exactly(5))->method('request')->willReturnCallback(
        function ($method, $url, $headers) use ($user, &$keys) {
            $path = parse_url($url, PHP_URL_PATH);
            if ($path === '/v1/customers') {
                return ['{"object":"customer","id":"cus_checkout_retry"}', 200, []];
            }
            expect($path)->toBe('/v1/checkout/sessions')->and($user->fresh()->stripe_id)->toBe('cus_checkout_retry');
            if ($method === 'get') {
                return ['{"object":"list","data":[],"has_more":false}', 200, []];
            }
            $key = array_values(array_filter($headers, fn ($header) => str_starts_with(strtolower($header), 'idempotency-key:')));
            expect($key)->toHaveCount(1);
            $keys[] = $key[0];
            if (count($keys) === 1) {
                return ['{"error":{"type":"api_error","message":"offline fixture"}}', 500, []];
            }

            return ['{"object":"checkout.session","id":"cs_fixture","customer":"cus_checkout_retry","status":"open","url":"https://checkout.example.invalid/session"}', 200, []];
        },
    );
    ApiRequestor::setHttpClient($client);
    try {
        $this->actingAs($user)->post(route('billing.subscribe', 'pro'))->assertStatus(503);
        $this->post(route('billing.subscribe', 'pro'))->assertRedirect('https://checkout.example.invalid/session');
    } finally {
        ApiRequestor::setHttpClient(null);
    }
    expect($keys)->toHaveCount(2)->and($keys[0])->toBe($keys[1]);
});

it('derives access from signed lifecycle updates, including payment difficulty and recovery', function () {
    ($this->webhook)()->assertSuccessful();
    $this->subscriptionEvent['type'] = 'customer.subscription.updated';

    foreach (['past_due' => false, 'paused' => false, 'active' => true] as $status => $allowed) {
        $this->subscriptionEvent['id'] = 'evt_fixture_'.$status;
        $this->subscriptionEvent['data']['object']['status'] = $status;
        ($this->webhook)()->assertSuccessful();
        expect($this->subscriber->fresh()->isSubscribed())->toBe($allowed);
        if ($status === 'past_due') {
            $this->actingAs($this->subscriber->fresh())->post(route('billing.subscribe', 'pro'))
                ->assertRedirect(route('billing.index'))->assertSessionHas('error');
            $this->get(route('billing.index'))->assertOk()->assertSee('Paiement à régulariser')
                ->assertSee('Ouvrir mon espace de facturation');
        }
    }
    $this->subscriptionEvent['type'] = 'customer.subscription.deleted';
    $this->subscriptionEvent['id'] = 'evt_fixture_deleted';
    ($this->webhook)(current: ['status' => 'canceled', 'canceled_at' => time()])->assertSuccessful();
    expect($this->subscriber->fresh()->isSubscribed())->toBeFalse();
});

it('does not restore old access when a valid older event is delivered out of order', function () {
    ($this->webhook)()->assertSuccessful();
    $this->subscriptionEvent['id'] = 'evt_canceled';
    $this->subscriptionEvent['type'] = 'customer.subscription.deleted';
    $canceled = ['status' => 'canceled', 'canceled_at' => time()];
    ($this->webhook)(current: $canceled)->assertSuccessful();
    $this->subscriptionEvent['id'] = 'evt_delayed_active';
    $this->subscriptionEvent['type'] = 'customer.subscription.updated';
    ($this->webhook)(current: $canceled)->assertSuccessful();

    expect($this->subscriber->fresh()->isSubscribed())->toBeFalse()
        ->and($this->stripeReads)->toBe(3)
        ->and(DB::table('stripe_subscription_webhook_receipts')->count())->toBe(3);
});

it('preserves paid access until a scheduled cancellation reaches the end of its period', function () {
    $end = now()->addDay();
    ($this->webhook)(current: ['cancel_at_period_end' => true, 'current_period_end' => $end->timestamp])->assertSuccessful();
    expect($this->subscriber->fresh()->subscription()->ends_at->timestamp)->toBe($end->timestamp)
        ->and($this->subscriber->fresh()->isSubscribed())->toBeTrue()
        ->and($this->stripeReads)->toBe(1);

    $this->actingAs($this->subscriber->fresh())->get(route('billing.index'))->assertOk()
        ->assertSee('Résiliation programmée')
        ->assertSee($end->copy()->timezone('Europe/Paris')->format('d/m/Y à H:i'));

    $this->travel(2)->days();
    expect($this->subscriber->fresh()->isSubscribed())->toBeFalse();
});

it('clears the scheduled access end when Stripe confirms reactivation', function () {
    $end = now()->addDay();
    ($this->webhook)(current: ['cancel_at_period_end' => true, 'current_period_end' => $end->timestamp])->assertSuccessful();
    $this->subscriptionEvent['id'] = 'evt_fixture_reactivated';
    ($this->webhook)(current: ['cancel_at_period_end' => false, 'current_period_end' => $end->timestamp])->assertSuccessful();

    $this->travel(2)->days();
    expect($this->subscriber->fresh()->subscription()->ends_at)->toBeNull()
        ->and($this->subscriber->fresh()->isSubscribed())->toBeTrue()
        ->and($this->stripeReads)->toBe(2);
});

it('keeps a failed Stripe read retryable and refuses an authoritative response for another customer', function () {
    ($this->webhook)(status: 503)->assertStatus(503);
    $this->assertDatabaseCount('stripe_subscription_webhook_receipts', 0);
    ($this->webhook)(current: ['customer' => 'cus_other_fixture'])->assertStatus(500);
    $this->assertDatabaseCount('stripe_subscription_webhook_receipts', 0);
    expect($this->subscriber->fresh()->isSubscribed())->toBeFalse();
    ($this->webhook)()->assertSuccessful();
    expect($this->subscriber->fresh()->isSubscribed())->toBeTrue();
});

it('keeps the local account available while a subscription still needs closure', function () {
    ($this->webhook)()->assertSuccessful();
    $this->actingAs($this->subscriber)->delete(route('profile.destroy'), ['password' => 'password'])
        ->assertRedirect(route('profile.edit'))->assertSessionHasErrors(['account'], errorBag: 'userDeletion');

    $this->assertAuthenticatedAs($this->subscriber);
    expect($this->subscriber->fresh()->isSubscribed())->toBeTrue();
});
