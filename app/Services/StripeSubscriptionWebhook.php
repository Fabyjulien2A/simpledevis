<?php

namespace App\Services;

use App\Models\User;
use Laravel\Cashier\Cashier;
use Laravel\Cashier\Events\WebhookHandled;
use Laravel\Cashier\Events\WebhookReceived;
use Laravel\Cashier\Http\Controllers\WebhookController;
use RuntimeException;
use Stripe\Exception\ApiErrorException;
use Stripe\Exception\UnexpectedValueException;
use Symfony\Component\HttpFoundation\Response;

final class StripeSubscriptionWebhook extends WebhookController
{
    public const EVENTS = ['customer.subscription.created', 'customer.subscription.updated', 'customer.subscription.deleted'];

    public function project(array $event): Response
    {
        $customer = $event['data']['object']['customer'] ?? null;
        $subscription = $event['data']['object']['id'] ?? null;
        $id = $event['id'] ?? null;
        abort_unless($this->isStripeId($customer, 'cus') && $this->isStripeId($subscription, 'sub')
            && $this->isStripeId($id, 'evt') && is_bool($event['livemode'] ?? null), 400);

        $database = (new User)->getConnection();
        try {
            $database->transaction(function () use ($database, $customer, $subscription, $id, $event) {
                $accounts = User::query()->where('stripe_id', $customer)->lockForUpdate()->limit(2)->get(['id', 'trial_ends_at']);
                if ($accounts->isEmpty()) {
                    return;
                }
                if ($accounts->count() !== 1) {
                    throw new RuntimeException('Ambiguous local Stripe customer.');
                }
                $receipts = $database->table('stripe_subscription_webhook_receipts');
                if ($receipts->where('event_id', $id)->exists()) {
                    return;
                }

                // Serialize the current-state reads for this customer. A stale event
                // can prompt a read but cannot restore its old state.
                $current = Cashier::stripe(['max_network_retries' => 0])->subscriptions->retrieve($subscription)->toArray();
                if (($current['customer'] ?? null) !== $customer || ($current['id'] ?? null) !== $subscription
                    || ($current['livemode'] ?? null) !== $event['livemode']
                    || ! in_array($current['status'] ?? null, ['active', 'trialing', 'past_due', 'unpaid', 'canceled', 'incomplete', 'incomplete_expired', 'paused'], true)) {
                    throw new RuntimeException('Stripe subscription scope mismatch.');
                }
                if (($current['cancel_at_period_end'] ?? false) === true) {
                    $current['cancel_at'] ??= $this->currentPeriodEnd($current);
                    $current['cancel_at_period_end'] = false;
                }
                $this->handleCustomerSubscriptionUpdated(['data' => ['object' => $current]]);
                $account = $accounts->first();
                if ($event['type'] === 'customer.subscription.created' && $account->trial_ends_at !== null) {
                    $account->forceFill(['trial_ends_at' => null])->save();
                }
                $database->table('stripe_subscription_webhook_receipts')->insert([
                    'event_id' => $id, 'subscription_id' => $subscription, 'processed_at' => now(),
                ]);
                $database->afterCommit(function () use ($event) {
                    WebhookReceived::dispatch($event);
                    WebhookHandled::dispatch($event);
                });
            }, 1);
        } catch (ApiErrorException|UnexpectedValueException) {
            abort(503, 'L’état Stripe est temporairement indisponible.');
        }

        return $this->successMethod();
    }

    private function currentPeriodEnd(array $current): int
    {
        $dates = array_filter(array_column($current['items']['data'] ?? [], 'current_period_end'), 'is_int');
        $end = $dates === [] ? ($current['current_period_end'] ?? null) : max($dates);
        if (! is_int($end) || $end <= 0) {
            throw new RuntimeException('Stripe subscription period is missing.');
        }

        return $end;
    }

    private function isStripeId(mixed $value, string $prefix): bool
    {
        return is_string($value) && preg_match('/\A'.$prefix.'_[A-Za-z0-9_]{1,200}\z/', $value);
    }
}
