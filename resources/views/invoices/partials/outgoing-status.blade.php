<section class="rounded-3xl border bg-white p-6 shadow-lg" aria-labelledby="outgoing-status-title">
    <div class="flex flex-wrap items-start justify-between gap-4">
        <h3 id="outgoing-status-title" class="text-lg font-semibold text-gray-900">Suivi de la facturation électronique</h3>
        @if($outgoingStatus['enabled'])
            <form method="POST" action="{{ route('invoices.sync-electronic-statuses', $invoice) }}">
                @csrf
                <button type="submit" class="rounded-xl bg-indigo-600 px-4 py-2 text-sm font-semibold text-white hover:bg-indigo-700">
                    Synchroniser les statuts
                </button>
            </form>
        @endif
    </div>
    <dl class="mt-4 grid gap-3 sm:grid-cols-2">
        <div class="rounded-2xl bg-gray-50 p-4">
            <dt class="text-sm text-gray-600">Résultat du dépôt électronique</dt>
            <dd class="mt-1 font-semibold text-gray-900">{{ $outgoingStatus['deposit'] }}</dd>
        </div>
        <div class="rounded-2xl bg-gray-50 p-4">
            <dt class="text-sm text-gray-600">Statut dans SimpleDevis</dt>
            <dd class="mt-1 font-semibold text-gray-900">{{ $statusLabel }}</dd>
        </div>
        @if($outgoingStatus['eligible'])
            <div class="rounded-2xl bg-gray-50 p-4">
                <dt class="text-sm text-gray-600">Identifiant distant SUPER PDP</dt>
                <dd class="mt-1 font-semibold text-gray-900">{{ $outgoingStatus['remote_id'] }}</dd>
                @if($outgoingStatus['last_sync'])
                    <dt class="mt-3 text-sm text-gray-600">Dernière synchronisation</dt>
                    <dd class="mt-1 text-sm text-gray-900">
                        <time datetime="{{ $outgoingStatus['last_sync']->toIso8601String() }}">{{ $outgoingStatus['last_sync']->copy()->timezone('Europe/Paris')->format('d/m/Y à H:i') }}</time>
                        <span>(heure de Paris)</span>
                    </dd>
                @endif
            </div>
            <div class="rounded-2xl bg-gray-50 p-4">
                <dt class="text-sm text-gray-600">Dernier événement de suivi connu</dt>
                <dd class="mt-1 text-sm text-gray-700">
                    @if($latest = $outgoingStatus['latest'])
                        <span class="inline-flex rounded-full px-2.5 py-1 font-semibold {{ $latest['presentation']->badgeClass() }}">{{ $latest['presentation']->label }}</span>
                        <span class="mt-1 block">{{ $latest['presentation']->categoryLabel() }}</span>
                    @else
                        Aucun événement connu.
                    @endif
                </dd>
            </div>
        @endif
    </dl>
    @if($outgoingStatus['eligible'])
        <p class="mt-3 text-sm text-gray-600">L’acceptation du dépôt ne confirme pas la livraison au destinataire.</p>
        @unless($outgoingStatus['enabled'])
            <p class="mt-1 text-sm text-gray-600">La synchronisation des statuts est indisponible.</p>
        @endunless
        <div class="mt-6">
            <h4 class="mb-3 font-semibold text-gray-900">Historique SUPER PDP</h4>
            <x-superpdp-event-timeline :events="$outgoingStatus['events']"
                empty-message="Aucun événement SUPER PDP n’a encore été synchronisé." />
        </div>
    @endif
</section>
