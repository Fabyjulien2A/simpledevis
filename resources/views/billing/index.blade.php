<x-app-layout>
    <x-slot name="header">
        <h2 class="text-2xl font-bold text-slate-900">
            Mon abonnement
        </h2>
    </x-slot>

    @php
        $user = auth()->user();
        $subscription = $user->subscription('default');
    @endphp

    <div class="py-10">
        <div class="mx-auto max-w-3xl px-4">
            @if(session('error'))
                <p role="alert" class="mb-4 rounded-xl bg-amber-50 p-4 text-amber-900">{{ session('error') }}</p>
            @endif

            <div class="rounded-3xl bg-white p-8 shadow-sm border border-slate-200">

                <h3 class="text-xl font-semibold text-slate-900 mb-6">
                    Détails de votre abonnement
                </h3>

                {{-- PLAN --}}
                <div class="mb-6">
                    <p class="text-sm text-slate-500">Plan actuel</p>
                    <p class="text-2xl font-bold text-slate-900">
                        {{ $user->planLabel() }}
                    </p>
                </div>

                {{-- STATUT --}}
                <div class="mb-6">
                    <p class="text-sm text-slate-500">Statut</p>

                    @if($user->isSubscribed() && $subscription?->onGracePeriod())
                        <span class="inline-block mt-1 rounded-full bg-amber-100 px-3 py-1 text-sm font-semibold text-amber-700">
                            Résiliation programmée
                        </span>
                        <p class="mt-2 text-sm text-slate-700">
                            Votre accès Pro prend fin le
                            <time datetime="{{ $subscription->ends_at->toIso8601String() }}">{{ $subscription->ends_at->copy()->timezone('Europe/Paris')->format('d/m/Y à H:i') }}</time>.
                        </p>
                    @elseif($user->isSubscribed())
                        <span class="inline-block mt-1 rounded-full bg-emerald-100 px-3 py-1 text-sm font-semibold text-emerald-700">
                            Actif
                        </span>
                    @else
                        <span class="inline-block mt-1 rounded-full bg-amber-100 px-3 py-1 text-sm font-semibold text-amber-700">
                            {{ match ($subscription?->stripe_status) {
                                'past_due', 'unpaid' => 'Paiement à régulariser',
                                'paused' => 'Abonnement suspendu',
                                'incomplete' => 'Activation en attente',
                                'canceled', 'incomplete_expired' => 'Abonnement terminé',
                                default => 'Gratuit',
                            } }}
                        </span>
                    @endif
                </div>

                {{-- LIMITES GRATUIT --}}
                @unless($user->isSubscribed())
                    <div class="mb-6">
                        <p class="text-sm text-slate-500 mb-2">Vos limites actuelles</p>

                        <ul class="space-y-1 text-sm text-slate-700">
                            <li>Clients restants : <strong>{{ $user->remainingFreeClients() }}</strong></li>
                            <li>Devis restants : <strong>{{ $user->remainingFreeQuotes() }}</strong></li>
                            <li>Factures restantes : <strong>{{ $user->remainingFreeInvoices() }}</strong></li>
                        </ul>
                    </div>
                @endunless

                {{-- ACTION --}}
                <div class="mt-8">
                    @if(request('plan') === 'pro' && ! $user->isSubscribed())
                        <form method="POST" action="{{ route('billing.subscribe', 'pro') }}" class="mb-4">
                            @csrf
                            <button type="submit" class="rounded-xl bg-blue-700 px-5 py-3 text-sm font-semibold text-white">
                                Continuer vers l’abonnement Pro
                            </button>
                        </form>
                    @endif
                    <a href="{{ route('pricing') }}"
                       class="inline-block rounded-xl bg-blue-600 px-5 py-3 text-sm font-semibold text-white hover:bg-blue-700 transition">
                        Voir les offres
                    </a>
                </div>

                @if($user->hasStripeId())
                    <form action="{{ route('billing.portal') }}" method="POST" class="mt-4">
                        @csrf
                        <button type="submit" class="rounded-xl bg-slate-900 px-5 py-3 text-sm font-semibold text-white hover:bg-slate-800">
                            Ouvrir mon espace de facturation
                        </button>
                    </form>
                @endif

            </div>

        </div>
    </div>
</x-app-layout>
