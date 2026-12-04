@if(($sandboxParties['state'] ?? 'unavailable') !== 'unavailable')
    <section class="space-y-3 rounded-3xl border bg-white p-6 shadow-lg">
        <h3 class="text-lg font-semibold">Vérification des parties sandbox</h3>
        <p class="font-medium">{{ match ($sandboxParties['state']) {
            'pending_buyer' => 'En attente de Tricatel',
            'passed' => 'Vérification réussie',
            'expired' => 'Vérification expirée',
            'error' => 'Erreur de vérification',
            default => 'Vérification nécessaire',
        } }}</p>
        @if(session('sandbox_parties_error'))
            <p role="alert">{{ session('sandbox_parties_error') }}</p>
        @endif
        @if(isset($sandboxParties['expires_at']))
            <p>Valable jusqu’au {{ \Illuminate\Support\Carbon::createFromTimestamp($sandboxParties['expires_at'], 'Europe/Paris')->format('d/m/Y à H:i:s') }} (heure de Paris).</p>
        @endif
        @if($sandboxParties['state'] === 'pending_buyer')
            <p>Copiez ce lien et transmettez-le à Tricatel. Seul son compte peut confirmer la vérification de la destination.</p>
            <label for="tricatel-approval-link" class="block font-medium">Lien de vérification Tricatel</label>
            <input id="tricatel-approval-link" readonly value="{{ $sandboxParties['approval_link'] }}" class="w-full rounded border-gray-300">
        @elseif($sandboxParties['state'] !== 'passed')
            <form method="POST" action="{{ route('invoices.sandbox-parties.seller', $invoice) }}">
                @csrf
                <button class="rounded-lg bg-indigo-700 px-4 py-2 text-white" type="submit">Vérifier les parties sandbox</button>
            </form>
        @endif
    </section>
@else
    <p class="rounded-xl border bg-white p-4">La vérification des parties sandbox est indisponible pour cette facture.</p>
@endif
