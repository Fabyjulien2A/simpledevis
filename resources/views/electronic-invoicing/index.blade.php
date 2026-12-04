<x-app-layout>

    @php
        $connectionState = $connectionState ?? null;
        [$connectionLabel, $connectionColor] = match ($connectionState) {
            'active' => ['Connexion active', 'green'],
            'renewing' => ['Renouvellement en cours', 'amber'],
            'renew' => ['Jeton à renouveler', 'amber'],
            'auto_renew' => ['Renouvellement à la prochaine synchronisation', 'amber'],
            'reconnect' => ['Reconnexion requise', 'red'],
            default => $connection?->status === 'connected' ? ['Connecté', 'green'] : ['Non connecté', 'red'],
        };
    @endphp

    <x-slot name="header">
        <div class="flex flex-col gap-2 sm:flex-row sm:items-center sm:justify-between">

            <div>
                <h2 class="text-2xl font-semibold text-gray-900">
                    Facturation électronique
                </h2>

                <p class="mt-1 text-sm text-gray-500">
                    Configurez la réception de vos factures électroniques.
                </p>
            </div>

            <span @class([
                'inline-flex items-center rounded-full px-4 py-2 text-sm font-semibold',
                'bg-green-100 text-green-700' => $connectionColor === 'green',
                'bg-amber-100 text-amber-700' => $connectionColor === 'amber',
                'bg-red-100 text-red-700' => $connectionColor === 'red',
            ])>
                ● {{ $connectionLabel }}
            </span>

        </div>
    </x-slot>

    <div class="py-8">
        <div class="mx-auto max-w-7xl px-4 sm:px-6 lg:px-8">

            @if(session('success'))
                <div class="mb-6 rounded-xl border border-green-200 bg-green-50 px-5 py-4 text-sm font-medium text-green-700">
                    {{ session('success') }}
                </div>
            @endif

            @if(session('error'))
                <div class="mb-6 rounded-xl border border-red-200 bg-red-50 px-5 py-4 text-sm font-medium text-red-700">
                    {{ session('error') }}
                </div>
            @endif

            <a href="{{ route('electronic-invoicing.reporting.show') }}" class="mb-6 inline-block text-sm font-semibold text-indigo-800 underline">
                Évaluer une opération pour l’e-reporting
            </a>

            <div class="grid gap-6 lg:grid-cols-2">

                {{-- SUPER PDP --}}
                <div class="rounded-2xl bg-white p-6 shadow-sm ring-1 ring-gray-200">

                    <div class="flex items-start justify-between gap-4">

                        <div>
                            <h3 class="text-xl font-semibold text-gray-900">
                                SUPER PDP
                            </h3>

                            <p class="mt-2 text-sm leading-6 text-gray-500">
                                Connectez votre entreprise afin de recevoir automatiquement
                                vos factures électroniques dans SimpleDevis.
                            </p>
                        </div>

                        @if(in_array(config('services.superpdp.environment'), ['sandbox', 'production'], true))
                            <div class="rounded-xl bg-blue-50 px-3 py-2 text-xs font-semibold text-blue-700">
                                {{ config('services.superpdp.environment') === 'sandbox' ? 'Bac à sable' : 'Production' }}
                            </div>
                        @endif

                    </div>

                    <div class="mt-6 divide-y divide-gray-100">

                        <div class="flex items-center justify-between py-4">
                            <span class="text-sm text-gray-500">
                                Statut
                            </span>

                            <span @class([
                                'text-sm font-semibold',
                                'text-green-600' => $connectionColor === 'green',
                                'text-amber-700' => $connectionColor === 'amber',
                                'text-red-600' => $connectionColor === 'red',
                            ])>
                                {{ $connectionLabel }}
                            </span>
                        </div>

                        <div class="flex items-center justify-between py-4">
                            <span class="text-sm text-gray-500">
                                Entreprise
                            </span>

                            <span class="text-sm font-semibold text-gray-900">
                                {{ $company->company_name ?? 'Non renseignée' }}
                            </span>
                        </div>

                        <div class="flex items-center justify-between py-4">
                            <span class="text-sm text-gray-500">
                                SIRET
                            </span>

                            <span class="text-sm font-semibold text-gray-900">
                                {{ $company->siret ?? 'Non renseigné' }}
                            </span>
                        </div>

                        <div class="flex items-center justify-between py-4">
                            <span class="text-sm text-gray-500">
                                Réception
                            </span>

                            @if($connection?->reception_enabled)
                                <span class="text-sm font-semibold text-green-600">
                                    Activée
                                </span>
                            @else
                                <span class="text-sm font-semibold text-gray-700">
                                    Désactivée
                                </span>
                            @endif
                        </div>

                        <div class="flex items-center justify-between py-4">
                            <span class="text-sm text-gray-500">
                                Adresse électronique
                            </span>

                            <span class="text-sm font-semibold text-gray-900">
                                {{ $connection?->directory_identifier ?? 'Non définie' }}
                            </span>
                        </div>

                        <div class="flex items-center justify-between py-4">
                            <span class="text-sm text-gray-500">
                                Dernière synchronisation
                            </span>

                            <span class="text-sm font-semibold text-gray-900">
                                {{ $connection?->last_sync_at?->copy()->timezone('Europe/Paris')->format('d/m/Y à H:i') ?? 'Jamais' }}
                            </span>
                        </div>

                        <div class="flex items-center justify-between py-4">
    <span class="text-sm text-gray-500">
        Synchronisation automatique
    </span>

    @if($connection?->status === 'connected' && $connection?->reception_enabled && $connectionState !== 'reconnect' && config('services.superpdp.reception_schedule_enabled') === true)
        <span class="inline-flex items-center gap-2 text-sm font-semibold text-green-600">
            <span class="h-2 w-2 rounded-full bg-green-500"></span>
            Toutes les 15 minutes
        </span>
    @else
        <span class="text-sm font-semibold text-gray-500">
            Désactivée
        </span>
    @endif
</div>


                        <div class="flex items-center justify-between py-4">
                            <span class="text-sm text-gray-500">
                                Factures reçues
                            </span>

                            <span class="text-sm font-semibold text-gray-900">
                                {{ $receivedInvoicesCount }}
                            </span>
                        </div>

                    </div>

                    <div class="mt-8">

                        @if($connectionState === 'renew')
                            <form method="POST" action="{{ route('electronic-invoicing.refresh') }}" class="mb-3">
                                @csrf
                                <button
                                    type="submit"
                                    class="inline-flex w-full items-center justify-center rounded-xl bg-blue-600 px-6 py-3 text-sm font-semibold text-white shadow-sm transition hover:bg-blue-700 focus:outline-none focus:ring-2 focus:ring-blue-500 focus:ring-offset-2"
                                >
                                    Renouveler la connexion
                                </button>
                            </form>
                        @endif

                        @if($connection?->status === 'connected')

                            @if($connectionState !== 'reconnect')
                            <form
                                method="POST"
                                action="{{ route('electronic-invoicing.sync') }}"
                                class="mb-3"
                            >
                                @csrf

                                <button
                                    type="submit"
                                    class="inline-flex w-full items-center justify-center rounded-xl bg-gray-900 px-6 py-3 text-sm font-semibold text-white shadow-sm transition hover:bg-gray-700 focus:outline-none focus:ring-2 focus:ring-gray-500 focus:ring-offset-2"
                                >
                                    Synchroniser les factures
                                </button>
                            </form>
                            @endif

                            <form
                                method="POST"
                                action="{{ route('electronic-invoicing.disconnect') }}"
                            >
                                @csrf

                                <button
                                    type="submit"
                                    class="inline-flex w-full items-center justify-center rounded-xl bg-red-600 px-6 py-3 text-sm font-semibold text-white shadow-sm transition hover:bg-red-700 focus:outline-none focus:ring-2 focus:ring-red-500 focus:ring-offset-2"
                                >
                                    Déconnecter SUPER PDP
                                </button>
                            </form>

                        @endif

                        @if($connectionState !== 'renewing' && ($connection?->status !== 'connected' || $connectionState === 'reconnect'))
                            <form method="POST" action="{{ route('electronic-invoicing.connect') }}" @class(['mt-3' => $connection?->status === 'connected'])>
                                @csrf

                                <button
                                    type="submit"
                                    class="inline-flex w-full items-center justify-center rounded-xl bg-blue-600 px-6 py-3 text-sm font-semibold text-white shadow-sm transition hover:bg-blue-700 focus:outline-none focus:ring-2 focus:ring-blue-500 focus:ring-offset-2"
                                >
                                    {{ $connectionState === 'reconnect' ? 'Reconnecter SUPER PDP' : 'Connecter SUPER PDP' }}
                                </button>
                            </form>

                        @endif

                    </div>

                </div>


                                {{-- Informations --}}
                <div class="rounded-2xl bg-white p-6 shadow-sm ring-1 ring-gray-200">

                    <h3 class="text-xl font-semibold text-gray-900">
                        Réception des factures
                    </h3>

                    <p class="mt-2 text-sm leading-6 text-gray-500">
                        SimpleDevis utilisera SUPER PDP comme plateforme technique
                        pour recevoir les factures électroniques de votre entreprise.
                    </p>

                    <div class="mt-6 space-y-5">

                        <div class="rounded-xl bg-gray-50 p-4">
                            <h4 class="text-sm font-semibold text-gray-900">
                                1. Connexion sécurisée
                            </h4>

                            <p class="mt-1 text-sm leading-6 text-gray-600">
                                Vous serez redirigé vers SUPER PDP afin d'autoriser
                                SimpleDevis à accéder à votre compte.
                            </p>
                        </div>

                        <div class="rounded-xl bg-gray-50 p-4">
                            <h4 class="text-sm font-semibold text-gray-900">
                                2. Activation de la réception
                            </h4>

                            <p class="mt-1 text-sm leading-6 text-gray-600">
                                Une adresse électronique de facturation sera associée
                                à votre entreprise dans l'annuaire.
                            </p>
                        </div>

                        <div class="rounded-xl bg-gray-50 p-4">
                            <h4 class="text-sm font-semibold text-gray-900">
                                3. Synchronisation automatique
                            </h4>

                            <p class="mt-1 text-sm leading-6 text-gray-600">
                                Les factures reçues seront récupérées depuis SUPER PDP
                                puis enregistrées automatiquement dans SimpleDevis.
                            </p>
                        </div>

                    </div>

                    <div class="mt-6 rounded-xl border border-blue-200 bg-blue-50 p-4">
                        <p class="text-sm leading-6 text-blue-700">
                            Vous utilisez actuellement l'environnement de test (bac à sable).
                            Aucune donnée de production n'est concernée.
                        </p>
                    </div>

                    <div class="mt-6">
                        <a
                            href="{{ route('supplier-invoices.index') }}"
                            class="inline-flex items-center text-sm font-semibold text-blue-600 transition hover:text-blue-800"
                        >
                            Consulter les factures reçues
                            <span class="ml-2">→</span>
                        </a>
                    </div>

                </div>

            </div>

        </div>
    </div>

</x-app-layout>
