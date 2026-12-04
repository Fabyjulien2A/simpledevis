<section id="electronic-emission" class="rounded-3xl border bg-white p-6 shadow-lg" aria-labelledby="electronic-emission-title">
    <h3 id="electronic-emission-title" class="text-lg font-semibold text-gray-900">Envoi électronique</h3>
    @if(session('emission_request_messages'))
        <ul role="status" class="mt-3 list-disc space-y-2 pl-5 text-sm text-amber-900">
            @foreach(session('emission_request_messages') as $message)
                <li>{{ $message }}</li>
            @endforeach
        </ul>
    @endif
    <div class="mt-4 rounded-xl bg-slate-50 p-4" aria-label="Statut du registre d’émission">
        <p class="font-semibold">{{ $emissionReadiness['status']['label'] }}</p>
        @if($emissionReadiness['status']['date'])
            <p class="mt-2 text-sm">Dernier état enregistré : {{ $emissionReadiness['status']['date'] }} (heure de Paris).</p>
        @endif
        @if($emissionReadiness['status']['simulation'])
            <p class="mt-2 text-sm font-semibold">Simulation uniquement ; aucune preuve de dépôt réel.</p>
        @endif
        @foreach($emissionReadiness['status']['messages'] as $message)
            <p class="mt-2 text-sm">{{ $message }}</p>
        @endforeach
    </div>
    @if($emissionReadiness['status']['state'] === 'accepted')
        <p class="mt-4 text-sm text-gray-600">Consultez le suivi de cette facture pour connaître les événements de transmission.</p>
    @else
    <div class="mt-4 grid gap-3 sm:grid-cols-2">
        @foreach($emissionReadiness['groups'] as $key => $group)
            <div class="rounded-xl border p-4" data-emission-prerequisite="{{ $key }}">
                <h4 class="font-semibold">{{ $group['label'] }}</h4>
                <p class="mt-2 text-sm">{{ $group['passed'] ? 'Contrôles locaux réunis.' : 'Envoi bloqué.' }}</p>
                @foreach($group['messages'] as $message)
                    <p class="mt-2 text-sm text-amber-900">{{ $message }}</p>
                @endforeach
            </div>
        @endforeach
    </div>
    @if($emissionReadiness['can_authorize'] ?? false)
        <form method="POST" action="{{ route('invoices.request-electronic-emission', $invoice) }}" class="mt-4 space-y-3">
            @csrf
            <input type="hidden" name="step" value="authorize">
            <input type="hidden" name="document_reference" value="{{ $emissionReadiness['owner_document']['reference'] }}">
            <input type="hidden" name="cii_sha256" value="{{ $emissionReadiness['owner_document']['sha256'] }}">
            <label class="flex items-start gap-2 text-sm">
                <input type="checkbox" name="authorize_deposit" value="1" required>
                <span>J’autorise le dépôt du CII validé de cette facture dans le sandbox SUPER PDP pour quinze minutes au maximum.</span>
            </label>
            <button type="submit" class="rounded-xl bg-indigo-600 px-5 py-3 font-semibold text-white">Autoriser le dépôt sandbox</button>
        </form>
    @endif
    @if(isset($emissionReadiness['approval_expires_at']))
        <p class="mt-4 text-sm">Autorisation de dépôt valable jusqu’au {{ \Illuminate\Support\Carbon::createFromTimestamp($emissionReadiness['approval_expires_at'], 'Europe/Paris')->format('d/m/Y à H:i:s') }} (heure de Paris).</p>
    @endif
    @php($confirmation = session('emission_confirmation.'.$invoice->id))
    @if($confirmation && ($emissionReadiness['can_confirm'] ?? ($emissionReadiness['status']['state'] === 'pending')))
        <p class="mt-4 text-sm">Confirmation valable jusqu’à {{ \Illuminate\Support\Carbon::createFromTimestamp($confirmation['expires_at'], 'Europe/Paris')->format('H:i:s') }} (heure de Paris).</p>
        <form method="POST" action="{{ route('invoices.request-electronic-emission', $invoice) }}" class="mt-4 space-y-3">
            @csrf
            <input type="hidden" name="step" value="confirm">
            <input type="hidden" name="attempt_reference" value="{{ $confirmation['uuid'] }}">
            <input type="hidden" name="confirmation_token" value="{{ $confirmation['token'] }}">
            <label class="flex items-start gap-2 text-sm">
                <input type="checkbox" name="confirm_emission" value="1" required>
                <span>Je confirme explicitement l’envoi de cette facture pour cette tentative.</span>
            </label>
            <button type="submit" @disabled(now()->timestamp >= $confirmation['expires_at']) class="rounded-xl bg-indigo-600 px-5 py-3 font-semibold text-white">Confirmer l’envoi électronique</button>
        </form>
    @elseif($emissionReadiness['can_send'])
        <form method="POST" action="{{ route('invoices.request-electronic-emission', $invoice) }}" class="mt-4">
            @csrf
            <input type="hidden" name="step" value="reserve">
            <p id="emission-reservation-help" class="mb-3 text-sm text-gray-600">Ce bouton réserve une tentative. Le dépôt nécessite une confirmation séparée.</p>
            <button type="submit" aria-describedby="emission-reservation-help" class="rounded-xl bg-indigo-600 px-5 py-3 font-semibold text-white">Envoyer électroniquement</button>
        </form>
    @elseif($emissionReadiness['can_prepare'] ?? false)
        <form method="POST" action="{{ route('invoices.request-electronic-emission', $invoice) }}" class="mt-4">
            @csrf
            <input type="hidden" name="step" value="prepare">
            <button type="submit" class="rounded-xl bg-indigo-600 px-5 py-3 font-semibold text-white">Préparer l’envoi électronique</button>
        </form>
    @elseif(! ($emissionReadiness['can_authorize'] ?? false) && ! ($emissionReadiness['can_revalidate'] ?? false))
        <p id="electronic-emission-closed" class="mt-4 text-sm font-semibold text-amber-900">L’envoi est bloqué. Consultez le statut et les raisons détaillées ci-dessus avant de poursuivre la préparation électronique.</p>
        <a href="{{ route('invoices.electronic-preparation', $invoice) }}" class="mt-4 inline-block rounded-xl bg-indigo-50 px-5 py-3 font-semibold text-indigo-700">Préparer l’envoi électronique</a>
    @endif
    @if($emissionReadiness['can_revoke'] ?? false)
        <form method="POST" action="{{ route('invoices.request-electronic-emission', $invoice) }}" class="mt-4">
            @csrf
            <input type="hidden" name="step" value="revoke">
            <button type="submit" class="rounded-xl border px-5 py-3 font-semibold">Révoquer l’autorisation de dépôt</button>
        </form>
    @endif
    @if($emissionReadiness['can_revalidate'] ?? false)
        <form method="POST" action="{{ route('invoices.revalidate-emission-cii', $invoice) }}" class="mt-4">
            @csrf
            <button type="submit" name="revalidate_cii" value="1" class="rounded-xl border px-5 py-3 font-semibold">Revalider le CII archivé</button>
        </form>
    @elseif($emissionReadiness['renew_evidence'] ?? false)
        <form method="POST" action="{{ route('invoices.sandbox-parties.seller', $invoice) }}" class="mt-4">
            @csrf
            <button type="submit" name="renew_evidence" value="1" class="rounded-xl border px-5 py-3 font-semibold">Renouveler les preuves des parties</button>
        </form>
    @endif
    @if($emissionReadiness['can_review'] ?? false)
        <form method="POST" action="{{ route('invoices.request-electronic-emission', $invoice) }}" class="mt-4">
            @csrf
            <input type="hidden" name="step" value="review">
            <button type="submit" class="rounded-xl border px-5 py-3 font-semibold">Examiner une interruption localement</button>
        </form>
    @endif
    <p class="mt-4 text-sm text-gray-600">La préparation CII, sa validation et le dépôt sont des étapes distinctes. Cette consultation ne synchronise aucun statut distant et ne renouvelle aucun jeton.</p>
    @endif
</section>
