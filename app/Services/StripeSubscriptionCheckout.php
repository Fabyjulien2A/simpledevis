<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Laravel\Cashier\Cashier;
use Laravel\Cashier\Checkout;
use RuntimeException;
use Stripe\Exception\ApiErrorException;
use Stripe\Exception\UnexpectedValueException;

final class StripeSubscriptionCheckout
{
    private const TERMINAL_STATUSES = ['canceled', 'incomplete_expired'];

    public function start(User $actor, string $plan, string $price): Checkout|RedirectResponse
    {
        $database = $actor->getConnection();
        try {
            // Commit the Stripe customer binding before Checkout can trigger a webhook.
            $ready = $database->transaction(function () use ($actor) {
                $user = $actor->newQuery()->whereKey($actor->id)->lockForUpdate()->firstOrFail();
                if ($redirect = $this->existingSubscription($user)) {
                    return $redirect;
                }
                if (! $user->hasStripeId()) {
                    $user->createAsStripeCustomer(requestOptions: ['idempotency_key' => $this->key(
                        'customer', $user->id.':'.$user->getRawOriginal('created_at'),
                    )]);
                }

                return null;
            }, 1);
            if ($ready !== null) {
                return $ready;
            }

            return $database->transaction(function () use ($actor, $plan, $price) {
                $user = $actor->newQuery()->whereKey($actor->id)->lockForUpdate()->firstOrFail();
                if ($redirect = $this->existingSubscription($user)) {
                    return $redirect;
                }

                return $this->checkout($user, $plan, $price);
            }, 1);
        } catch (ApiErrorException|UnexpectedValueException|RuntimeException $exception) {
            logger()->warning('Ouverture de Stripe Checkout indisponible.', ['error_type' => $exception::class]);
            abort(503, 'L’espace de paiement est momentanément indisponible.');
        }
    }

    private function existingSubscription(User $user): ?RedirectResponse
    {
        if ($user->isSubscribed()) {
            return redirect()->route('billing.index');
        }
        if ($user->subscriptions()->where('type', 'default')->whereNotIn('stripe_status', self::TERMINAL_STATUSES)->exists()) {
            return redirect()->route('billing.index')->with('error', 'Ouvrez votre espace de facturation pour régulariser l’abonnement existant.');
        }

        return null;
    }

    private function checkout(User $user, string $plan, string $price): Checkout|RedirectResponse
    {
        $stripe = Cashier::stripe(['max_network_retries' => 0]);
        $sessions = $stripe->checkout->sessions;
        $customer = $user->stripe_id;
        $previous = $open = null;
        foreach ($this->ownedSessions($user, $plan, $sessions) as $session) {
            $previous ??= $session->id;
            if ($session->status === 'open' && $open === null) {
                $open = $session;
            } elseif (! $this->isResolved($user, $stripe, $session)) {
                return $this->pending();
            }
        }
        if ($open !== null) {
            $sessionPrice = $open->metadata->price_id ?? null;
            if ($sessionPrice === null) {
                $items = $sessions->allLineItems($open->id, ['limit' => 2]);
                if ($items->has_more === false && is_array($items->data) && count($items->data) === 1 && $items->data[0]->quantity === 1) {
                    $sessionPrice = $items->data[0]->price->id ?? null;
                }
            }

            return $sessionPrice === $price && is_string($open->url) && $open->url !== ''
                ? new Checkout($user, $open) : $this->pending();
        }

        // Keep Cashier's subscription metadata so signed events project to the default plan.
        $session = $sessions->create([
            'customer' => $customer, 'mode' => 'subscription', 'line_items' => [['price' => $price, 'quantity' => 1]],
            'subscription_data' => ['metadata' => ['type' => 'default', 'name' => 'default', 'is_on_session_checkout' => true]],
            'success_url' => route('billing.success').'?session_id={CHECKOUT_SESSION_ID}',
            'cancel_url' => route('billing.cancel'),
            'metadata' => ['user_id' => (string) $user->id, 'plan' => $plan, 'price_id' => $price],
        ], ['idempotency_key' => $this->key('checkout', $customer.':'.$plan.':'.$previous)]);
        if ($session->customer !== $customer || $session->status !== 'open' || ! is_string($session->url) || $session->url === '') {
            return $this->pending();
        }

        return new Checkout($user, $session);
    }

    public function hasPendingCheckout(User $user): bool
    {
        if (! $user->hasStripeId()) {
            return false;
        }
        $stripe = Cashier::stripe(['max_network_retries' => 0]);
        foreach ($this->ownedSessions($user, 'pro', $stripe->checkout->sessions) as $session) {
            if (! $this->isResolved($user, $stripe, $session)) {
                return true;
            }
        }

        return false;
    }

    private function ownedSessions(User $user, string $plan, \Stripe\Service\Checkout\SessionService $sessions): iterable
    {
        $customer = $user->stripe_id;
        if (! is_string($customer) || ! str_starts_with($customer, 'cus_')) {
            throw new RuntimeException('Stripe customer binding unavailable.');
        }
        $inventory = $sessions->all(['customer' => $customer, 'limit' => 100]);
        if (! is_bool($inventory->has_more) || ! is_array($inventory->data)) {
            throw new RuntimeException('Incomplete Stripe Checkout inventory.');
        }
        foreach ($inventory->autoPagingIterator() as $session) {
            if ($session->customer !== $customer) {
                throw new RuntimeException('Stripe Checkout customer mismatch.');
            }
            if ($session->mode !== 'subscription' || (string) ($session->metadata->user_id ?? '') !== (string) $user->id
                || ($session->metadata->plan ?? null) !== $plan) {
                continue;
            }
            if (! is_string($session->id) || ! str_starts_with($session->id, 'cs_')) {
                throw new RuntimeException('Stripe Checkout identity unavailable.');
            }

            yield $session;
        }
    }

    private function isResolved(User $user, \Stripe\StripeClient $stripe, \Stripe\Checkout\Session $session): bool
    {
        if ($session->status === 'expired') {
            return true;
        }
        if ($session->status !== 'complete' || ! is_string($session->subscription)) {
            return false;
        }
        if ($user->subscriptions()->where('type', 'default')->where('stripe_id', $session->subscription)
            ->whereIn('stripe_status', self::TERMINAL_STATUSES)->exists()) {
            return true;
        }
        // Cashier can delete the local row when an incomplete subscription expires.
        $subscription = $stripe->subscriptions->retrieve($session->subscription);

        return $subscription->id === $session->subscription && $subscription->customer === $user->stripe_id
            && in_array($subscription->status, self::TERMINAL_STATUSES, true);
    }

    private function pending(): RedirectResponse
    {
        return redirect()->route('billing.index')->with('error', 'Une session de paiement est déjà en cours ou attend sa confirmation.');
    }

    private function key(string $operation, string $scope): string
    {
        return 'simpledevis-'.$operation.'-'.hash_hmac('sha256', $scope, config('app.key'));
    }
}
