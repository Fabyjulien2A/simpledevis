<?php

namespace App\Http\Controllers;

use App\Services\StripeSubscriptionCheckout;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;
use Laravel\Cashier\Checkout;

class SubscriptionController extends Controller
{
    public function index(): View
    {
        return view('billing.index');
    }

    public function subscribe(Request $request, string $plan, StripeSubscriptionCheckout $checkout): RedirectResponse|Checkout
    {
        $user = $request->user();

        $priceId = match ($plan) {
            'pro' => config('services.stripe.pro_price_id'),
            default => abort(404),
        };

        if ($user->isSubscribed()) {
            return redirect()->route('billing.index');
        }
        $subscription = $user->subscription('default');
        if ($subscription !== null && ! in_array($subscription->stripe_status, ['canceled', 'incomplete_expired'], true)) {
            return redirect()->route('billing.index')->with('error', 'Ouvrez votre espace de facturation pour régulariser l’abonnement existant.');
        }
        abort_unless(is_string($priceId) && str_starts_with($priceId, 'price_'), 503, 'L’abonnement est momentanément indisponible.');
        abort_unless(filled(config('cashier.webhook.secret')), 503, 'L’abonnement est momentanément indisponible.');

        return $checkout->start($user, $plan, $priceId);
    }

    public function success(Request $request): View
    {
        return view('billing.success', ['subscribed' => $request->user()->isSubscribed()]);
    }

    public function cancel(Request $request): View
    {
        return view('billing.cancel');
    }
}
