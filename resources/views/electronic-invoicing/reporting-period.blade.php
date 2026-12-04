<x-app-layout>
    <x-slot name="header">
        <h2 class="text-2xl font-bold text-gray-900">Examiner une période d’e-reporting</h2>
    </x-slot>

    <main class="mx-auto max-w-4xl space-y-6 px-4 py-8 sm:px-6">
        <p class="text-gray-700">Sélectionnez le régime applicable à la date examinée. Les totaux regroupent les factures et paiements enregistrés dans SimpleDevis et servent à préparer votre déclaration.</p>
        <form method="GET" action="{{ route('electronic-invoicing.reporting.period') }}" class="grid gap-4 rounded-2xl border bg-white p-5 sm:grid-cols-2">
            <div>
                <label for="reporting-date" class="block font-medium">Date dans la période</label>
                <input id="reporting-date" name="date" type="date" required value="{{ old('date', $values['date'] ?? '') }}" class="mt-1 w-full rounded-lg border-gray-300">
                @error('date')<p role="alert" class="text-sm text-red-800">{{ $message }}</p>@enderror
            </div>
            <div>
                <label for="reporting-regime" class="block font-medium">Régime de TVA</label>
                <select id="reporting-regime" name="regime" required class="mt-1 w-full rounded-lg border-gray-300">
                    <option value="">Choisir le régime</option>
                    @foreach($regimes as $key => $label)
                        <option value="{{ $key }}" @selected(old('regime', $values['regime'] ?? '') === $key)>{{ $label }}</option>
                    @endforeach
                </select>
                @error('regime')<p role="alert" class="text-sm text-red-800">{{ $message }}</p>@enderror
            </div>
            <div>
                <label for="reporting-flow" class="block font-medium">Données</label>
                <select id="reporting-flow" name="flow" class="mt-1 w-full rounded-lg border-gray-300">
                    <option value="transaction">Transactions</option>
                    <option value="payment" @selected(old('flow', $values['flow'] ?? '') === 'payment')>Encaissements</option>
                </select>
                @error('flow')<p role="alert" class="text-sm text-red-800">{{ $message }}</p>@enderror
            </div>
            <div class="self-end">
                <x-primary-button>Calculer les totaux</x-primary-button>
            </div>
        </form>

        @if($period)
            <section class="space-y-4 rounded-2xl border bg-white p-5" aria-labelledby="reporting-totals">
                <h3 id="reporting-totals" class="font-semibold">Période du {{ $period['start'] }} au {{ $period['end'] }}</h3>
                <p class="text-sm">Calendrier de transmission d’après le régime choisi.
                    @if($period['window_start'])
                        Du {{ $period['window_start'] }} au {{ $period['deadline'] }}.
                    @else
                        Échéance indicative le {{ $period['deadline'] }}.
                    @endif
                </p>
                <p class="text-sm text-gray-700">Ces totaux de travail sont bruts. Vérifiez les opérations à compléter et examinez les corrections avant déclaration.</p>
                @forelse($totals as $line)
                    <div class="flex flex-wrap items-baseline justify-between gap-2 border-b py-2 text-sm">
                        <span>{{ $line['date'] }} · {{ match($line['category']) {
                            'international_b2b' => 'B2B international', 'b2c' => 'B2C',
                            'collection' => 'Encaissement à ventiler', 'allocated_collection' => 'Encaissement ventilé',
                            'domestic_collection' => 'Encaissement lié à une facture domestique', default => 'À vérifier',
                        } }} @isset($line['vat_rate']) · TVA {{ $line['vat_rate'] }} % @endisset · {{ $line['count'] }} opération(s)</span>
                        <span class="font-semibold">{{ $line['amount'] }} €</span>
                    </div>
                @empty
                    <p class="text-sm text-gray-600">Aucune donnée à examiner pour cette période.</p>
                @endforelse
                @if($adjustments !== [])
                    <h4 class="font-semibold">{{ $values['flow'] === 'payment' ? 'Remboursements à examiner' : 'Avoirs à examiner' }}</h4>
                    <ul class="space-y-2 text-sm">
                        @foreach($adjustments as $adjustment)
                            <li>{{ $adjustment['date'] }} · {{ $adjustment['credit_note_number'] }} · Facture {{ $adjustment['invoice_number'] }} · {{ $adjustment['amount'] === null ? 'Montant à vérifier' : $adjustment['amount'].' €' }}</li>
                        @endforeach
                    </ul>
                @endif
                <a class="inline-block font-medium text-indigo-800 underline" href="{{ route('electronic-invoicing.reporting.period', $values + ['format' => 'json']) }}">Télécharger les totaux en JSON</a>
            </section>
        @endif
        <a class="font-medium text-indigo-800 underline" href="{{ route('electronic-invoicing.reporting.show') }}">Retour à l’évaluation</a>
    </main>
</x-app-layout>
