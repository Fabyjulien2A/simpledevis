<x-app-layout>
    <x-slot name="header">
        <h2 class="font-semibold text-xl text-gray-900">Ventiler un encaissement</h2>
    </x-slot>
    <main class="mx-auto max-w-3xl space-y-5 px-4 py-8 sm:px-6">
        <p>Facture {{ $invoice->invoice_number }} · {{ $payment->paid_at->format('d/m/Y') }} · {{ $payment->amount }} €</p>
        @if(session('status'))<p role="status" class="text-green-800">{{ session('status') }}</p>@endif
        @if($rates !== [])
            <form method="POST" action="{{ route('invoices.save-reporting-payment', [$invoice, $payment]) }}" class="space-y-4 rounded-2xl border bg-white p-5">
                @csrf
                <input type="hidden" name="revision" value="{{ is_scalar(old('revision')) ? old('revision') : ($current?->revision ?? 0) }}">
                <p class="text-sm text-gray-700">Saisissez les montants TTC encaissés pour les taux figurant sur cette facture.</p>
                @error('splits')<p role="alert" class="text-red-800">{{ $message }}</p>@enderror
                @error('revision')<p role="alert" class="text-red-800">{{ $message }}</p>@enderror
                @foreach($errors->get('splits.*.rate') as $messages)
                    @foreach($messages as $message)<p role="alert" class="text-red-800">{{ $message }}</p>@endforeach
                @endforeach
                @foreach($rates as $i => $rate)
                    @php($previousAmount = old('splits.'.$i.'.amount', $current?->amounts[$rate] ?? ''))
                    <div>
                        <label class="block font-medium" for="payment-rate-{{ $i }}">TVA {{ $rate }} %</label>
                        <input type="hidden" name="splits[{{ $i }}][rate]" value="{{ $rate }}">
                        <input class="mt-1 w-full rounded-lg border-gray-300 sm:w-60" id="payment-rate-{{ $i }}" type="number" step="0.01" min="0"
                            name="splits[{{ $i }}][amount]" value="{{ is_scalar($previousAmount) ? $previousAmount : '' }}">
                        @error('splits.'.$i.'.amount')<p role="alert" class="text-sm text-red-800">{{ $message }}</p>@enderror
                    </div>
                @endforeach
                <x-primary-button>Enregistrer la ventilation</x-primary-button>
            </form>
        @else
            <p class="rounded-xl border bg-white p-4">Aucun taux de TVA exploitable ne figure dans les lignes enregistrées.</p>
        @endif
        @if($history->isNotEmpty())
            <section class="rounded-2xl border bg-white p-5" aria-labelledby="payment-allocation-history">
                <h3 id="payment-allocation-history" class="font-semibold">Historique des ventilations</h3>
                @foreach($history as $entry)
                    <details class="py-2">
                        <summary class="cursor-pointer font-medium">Version {{ $entry->revision }} · {{ $entry->created_at->timezone('Europe/Paris')->format('d/m/Y à H:i') }}</summary>
                        <ul class="mt-2 space-y-1 text-sm">
                            @foreach($entry->amounts as $rate => $amount)
                                <li>TVA {{ $rate }} % · {{ $amount }} €</li>
                            @endforeach
                        </ul>
                    </details>
                @endforeach
                {{ $history->links() }}
            </section>
        @endif
        <a class="font-medium text-indigo-800 underline" href="{{ route('invoices.reporting-assessment', $invoice) }}">Retour au dossier e-reporting</a>
    </main>
</x-app-layout>
