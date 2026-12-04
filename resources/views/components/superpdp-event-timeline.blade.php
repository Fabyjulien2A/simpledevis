@props(['events', 'emptyMessage' => 'Aucun événement disponible', 'dateFormat' => 'd/m/Y à H:i'])

<ol class="space-y-4">
    @forelse($events as $entry)
        @php($presentation = $entry['presentation'])
        <li class="flex items-start gap-4">
            <span class="flex h-9 w-9 shrink-0 items-center justify-center rounded-full {{ $presentation->badgeClass() }}" aria-hidden="true">
                <span class="h-2.5 w-2.5 rounded-full bg-current"></span>
            </span>
            <div class="flex min-w-0 flex-1 flex-col gap-2 rounded-2xl border border-gray-100 bg-gray-50 p-4 sm:flex-row sm:justify-between">
                <div class="min-w-0">
                    <div class="flex flex-wrap items-center gap-2">
                        <p class="font-semibold text-gray-900">{{ $presentation->label }}</p>
                        @if($presentation->code)
                            <span class="break-all rounded-full px-2.5 py-1 text-xs font-semibold {{ $presentation->badgeClass() }}">{{ $presentation->code }}</span>
                        @endif
                    </div>
                    <p class="mt-1 text-sm text-gray-600">{{ $presentation->categoryLabel() }}</p>
                    @if($presentation->message !== null && trim($presentation->message) !== '')
                        <p class="mt-2 break-words text-sm text-gray-600">Message SUPER PDP · {{ $presentation->message }}</p>
                    @endif
                </div>
                @if($entry['at'])
                    <time class="shrink-0 text-sm text-gray-600" datetime="{{ $entry['at']->toIso8601String() }}">
                        {{ $entry['at']->copy()->timezone('Europe/Paris')->format($dateFormat) }}
                    </time>
                @else
                    <span class="shrink-0 text-sm text-gray-600">Date inconnue</span>
                @endif
            </div>
        </li>
    @empty
        <li class="rounded-2xl border border-dashed border-gray-300 bg-gray-50 p-6 text-center text-sm text-gray-600">{{ $emptyMessage }}</li>
    @endforelse
</ol>
