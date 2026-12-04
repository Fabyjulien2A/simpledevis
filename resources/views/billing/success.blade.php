<x-app-layout>
    <x-slot name="header">
        <h2 class="text-2xl font-bold text-gray-800">{{ $subscribed ? 'Abonnement actif' : 'Activation en cours' }}</h2>
    </x-slot>

    <div class="max-w-3xl mx-auto py-12 px-6">
        <div class="rounded-2xl border bg-white p-6">
            <p class="text-gray-700">
                {{ $subscribed ? 'Votre compte a accès au plan Pro.' : 'L’accès au plan Pro sera ouvert dès que Stripe aura confirmé votre abonnement.' }}
            </p>
            <a class="mt-4 inline-block font-semibold text-indigo-700 underline" href="{{ route('billing.index') }}">Consulter mon abonnement</a>
        </div>
    </div>
</x-app-layout>
