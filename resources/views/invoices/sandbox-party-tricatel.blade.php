<x-app-layout>
    <x-slot name="header">
        <h2 class="text-2xl font-semibold">Vérification de la destination Tricatel</h2>
    </x-slot>

    <section class="mx-auto max-w-2xl space-y-4 p-6">
        @if(session('sandbox_parties_error'))
            <p role="alert">{{ session('sandbox_parties_error') }}</p>
        @endif
        @if($state === 'pending_buyer')
            <p>Confirmez la vérification de l’adresse de réception Tricatel dans l’annuaire SUPER PDP sandbox pour la demande de Burger Queen.</p>
            <form method="POST" action="{{ request()->fullUrl() }}">
                @csrf
                <button class="rounded-lg bg-indigo-700 px-4 py-2 text-white" type="submit">Vérifier la destination Tricatel</button>
            </form>
        @else
            <p>{{ match ($state) {
                'passed' => 'Vérification réussie',
                'expired' => 'Vérification expirée. Demandez un nouveau lien à Burger Queen.',
                default => 'Erreur de vérification. Demandez un nouveau lien à Burger Queen.',
            } }}</p>
        @endif
    </section>
</x-app-layout>
