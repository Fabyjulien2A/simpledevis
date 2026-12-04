<section class="space-y-4 rounded-3xl border bg-white p-4 shadow-lg sm:p-6" aria-labelledby="production-deposit">
    <h3 id="production-deposit" class="text-lg font-semibold">Envoi électronique</h3>
    @if(session('production_emission_error'))
        <p role="alert" class="text-sm text-red-800">{{ session('production_emission_error') }}</p>
    @endif
    <p class="text-sm text-gray-700">{{ $productionStatus['label'] }}</p>
    @if($productionStatus['business_label'] ?? null)
        <p class="font-medium text-gray-900">{{ $productionStatus['business_label'] }}</p>
    @endif
    @if($productionSend && ($productionStatus['state'] === 'none' || ($productionStatus['awaiting_confirmation'] ?? false)) && $ciiResult['state'] === 'validated')
        @if(($productionStatus['awaiting_confirmation'] ?? false) && session('production-emission.'.$invoice->id.'.expires', 0) > now()->timestamp)
            <p class="text-sm text-gray-700">Confirmez l’envoi de la facture {{ $invoice->invoice_number }} à l’adresse électronique vérifiée.</p>
            <form method="POST" action="{{ route('invoices.production-emission', [$invoice, 'confirm']) }}">
                @csrf
                <x-primary-button>Confirmer le dépôt</x-primary-button>
            </form>
        @else
            <form method="POST" action="{{ route('invoices.production-emission', [$invoice, 'reserve']) }}">
                @csrf
                <x-primary-button>Demander l’envoi électronique</x-primary-button>
            </form>
        @endif
    @endif
    @if($productionReads && ! ($productionStatus['awaiting_confirmation'] ?? false) && in_array($productionStatus['state'], ['pending', 'unknown', 'accepted'], true))
        <form method="POST" action="{{ route('invoices.production-emission', [$invoice, 'refresh']) }}">
            @csrf
            <x-secondary-button type="submit">Actualiser l’état du dépôt</x-secondary-button>
        </form>
    @endif
</section>
