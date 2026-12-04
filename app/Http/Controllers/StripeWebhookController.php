<?php

namespace App\Http\Controllers;

use App\Services\StripeSubscriptionWebhook;
use Illuminate\Http\Request;
use Laravel\Cashier\Http\Controllers\WebhookController;
use Laravel\Cashier\Http\Middleware\VerifyWebhookSignature;
use Symfony\Component\HttpFoundation\Response;

final class StripeWebhookController
{
    public function handleWebhook(Request $request, VerifyWebhookSignature $signature, WebhookController $cashier,
        StripeSubscriptionWebhook $subscriptions): Response
    {
        $secret = config('cashier.webhook.secret');
        abort_unless(is_string($secret) && trim($secret) !== '', 503);
        abort_unless($request->hasHeader('Stripe-Signature'), 403);

        return $signature->handle($request, function (Request $request) use ($cashier, $subscriptions) {
            $event = json_decode($request->getContent(), true);
            abort_unless(is_string($event['type'] ?? null) && is_array($event['data']['object'] ?? null), 400);

            return in_array($event['type'], StripeSubscriptionWebhook::EVENTS, true)
                ? $subscriptions->project($event)
                : $cashier->handleWebhook($request);
        });
    }
}
