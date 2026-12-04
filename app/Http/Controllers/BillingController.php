<?php

namespace App\Http\Controllers;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

class BillingController extends Controller
{
    public function portal(Request $request): RedirectResponse
    {
        $user = $request->user();
        if (! $user->hasStripeId()) {
            return redirect()->route('billing.index')->with('error', 'Aucun espace de facturation n’est associé à votre compte.');
        }

        return $user->redirectToBillingPortal(route('dashboard'));
    }
}
