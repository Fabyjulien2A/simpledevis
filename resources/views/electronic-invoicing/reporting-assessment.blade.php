<x-app-layout>
    <x-slot name="header">
        <h2 class="text-2xl font-bold text-gray-900">Évaluer une opération pour l’e-reporting</h2>
    </x-slot>

    <main class="mx-auto max-w-3xl space-y-6 px-4 py-8 sm:px-6">
        @isset($invoice)
            <p class="text-gray-700">Évaluation locale de la facture {{ $invoice->invoice_number }}. Saisissez la période que vous souhaitez examiner.</p>
            @if(session('status'))
                <p role="status" class="rounded-lg bg-green-50 p-3 text-green-900">{{ session('status') }}</p>
            @endif
            @error('revision')<p role="alert" class="rounded-lg bg-red-50 p-3 text-red-900">{{ $message }}</p>@enderror
        @else
            <p class="text-gray-700">Indiquez les faits établis pour une vente ordinaire. Pour conserver une évaluation et ses corrections, ouvrez le formulaire depuis la facture.</p>
            @unless(app()->environment('sandbox'))
                <a class="inline-block font-medium text-indigo-800 underline" href="{{ route('electronic-invoicing.reporting.period') }}">Examiner une période et exporter les totaux</a>
            @endunless
        @endisset

        @php($options = [
            'scope' => ['Périmètre déclaratif français de l’opération', ['within' => 'Dans le périmètre', 'outside' => 'Hors périmètre', 'unknown' => 'À vérifier']],
            'buyer_tax_status' => ['Qualité fiscale du destinataire', ['taxable' => 'Assujetti', 'non_taxable' => 'Non assujetti', 'unknown' => 'À vérifier']],
            'buyer_establishment' => ['Établissement du destinataire', ['france' => 'France', 'abroad' => 'Étranger', 'unknown' => 'À vérifier']],
            'vat_due_on_collection' => ['TVA exigible à l’encaissement pour cette opération', ['yes' => 'Oui', 'no' => 'Non', 'unknown' => 'À vérifier']],
        ])
        <form method="POST" action="{{ isset($invoice) ? route('invoices.save-reporting-assessment', $invoice) : route('electronic-invoicing.reporting.assess') }}" class="space-y-4 rounded-2xl border bg-white p-5">
            @csrf
            @isset($invoice)
                <input type="hidden" name="revision" value="{{ $current?->revision ?? 0 }}">
                <div class="grid gap-4 sm:grid-cols-2">
                    @foreach(['period_start' => 'Début de la période', 'period_end' => 'Fin de la période'] as $field => $label)
                        <div>
                            <label for="{{ $field }}" class="mb-1 block font-medium">{{ $label }}</label>
                            <input type="date" name="{{ $field }}" id="{{ $field }}" value="{{ old($field, $current?->{$field}?->toDateString()) }}"
                                class="w-full rounded-lg border-gray-300" required @error($field) aria-invalid="true" aria-describedby="{{ $field }}-error" @enderror>
                            @error($field)<p id="{{ $field }}-error" class="mt-1 text-sm text-red-800">{{ $message }}</p>@enderror
                        </div>
                    @endforeach
                </div>
            @endisset
            @foreach($options as $key => [$label, $choices])
                <div>
                    <label for="{{ $key }}" class="mb-1 block font-medium">{{ $label }}</label>
                    <select name="{{ $key }}" id="{{ $key }}" class="w-full rounded-lg border-gray-300" required
                        @error($key) aria-invalid="true" aria-describedby="{{ $key }}-error" @enderror>
                        @foreach($choices as $value => $name)
                            <option value="{{ $value }}" @selected(old($key, $declared[$key] ?? 'unknown') === $value)>{{ $name }}</option>
                        @endforeach
                    </select>
                    @error($key)<p id="{{ $key }}-error" class="mt-1 text-sm text-red-800">{{ $message }}</p>@enderror
                </div>
            @endforeach
            <button type="submit" class="rounded-lg bg-indigo-700 px-4 py-2 font-semibold text-white">{{ isset($current) ? 'Enregistrer la correction' : (isset($invoice) ? 'Enregistrer l’évaluation' : 'Évaluer') }}</button>
        </form>

        @isset($result)
            <dl role="status" class="space-y-3 rounded-2xl border bg-white p-5">
                <div>
                    <dt class="font-semibold">Transaction</dt>
                    <dd>{{ match ($result['transaction']) {
                        'domestic_invoice' => 'Facturation électronique B2B domestique',
                        'international_b2b' => 'Données de transaction B2B internationale',
                        'b2c' => 'Données de transaction B2C',
                        'outside' => 'Hors périmètre déclaré',
                        default => 'Informations à compléter',
                    } }}</dd>
                </div>
                <div>
                    <dt class="font-semibold">Paiement</dt>
                    <dd>{{ match ($result['payment']) {
                        'collection' => 'Données d’encaissement à préparer',
                        'outside' => 'Hors périmètre déclaré',
                        default => 'Informations à compléter',
                    } }}</dd>
                </div>
            </dl>
        @endisset
        @if(isset($eligiblePayments) && $eligiblePayments->isNotEmpty())
            <section class="rounded-2xl border bg-white p-5" aria-labelledby="reporting-payments-title">
                <h3 id="reporting-payments-title" class="font-semibold">Ventiler les encaissements par taux</h3>
                <ul class="mt-3 space-y-2">
                    @foreach($eligiblePayments as $payment)
                        <li><a class="font-medium text-indigo-800 underline" href="{{ route('invoices.reporting-payment', [$invoice, $payment]) }}">Paiement du {{ $payment->paid_at->format('d/m/Y') }} · {{ $payment->amount }} €</a> · {{ $payment->reporting_allocations_exists ? 'Ventilé' : 'À ventiler' }}</li>
                    @endforeach
                </ul>
                {{ $eligiblePayments->links() }}
            </section>
        @endif
        @if(isset($history) && $history->isNotEmpty())
            <section aria-labelledby="reporting-history" class="space-y-3 rounded-2xl border bg-white p-5">
                <h3 id="reporting-history" class="font-semibold">Historique des évaluations</h3>
                @foreach($history as $entry)
                    <details class="rounded-lg border p-3">
                        <summary class="cursor-pointer font-medium">Version {{ $entry->revision }} · {{ $entry->period_start->format('d/m/Y') }} au {{ $entry->period_end->format('d/m/Y') }}</summary>
                        <p class="mt-2 text-sm text-gray-700">Enregistrée le {{ $entry->created_at->timezone('Europe/Paris')->format('d/m/Y à H:i') }}</p>
                        <dl class="mt-2 space-y-1 text-sm">
                            @foreach($options as $key => [$label, $choices])
                                <div><dt class="font-medium">{{ $label }}</dt><dd>{{ $choices[$entry->facts[$key] ?? 'unknown'] ?? $choices['unknown'] }}</dd></div>
                            @endforeach
                        </dl>
                    </details>
                @endforeach
                {{ $history->links() }}
            </section>
        @endif
        @isset($invoice)
            <a class="font-medium text-indigo-800 underline" href="{{ route('invoices.show', $invoice) }}">Retour à la facture</a>
        @else
            <a class="font-medium text-indigo-800 underline" href="{{ route('electronic-invoicing.index') }}">Retour à la facturation électronique</a>
        @endisset
    </main>
</x-app-layout>
