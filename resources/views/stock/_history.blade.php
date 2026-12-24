<section class="mt-6">
    <h2 class="mb-3 text-base font-semibold text-slate-900">Historique</h2>
    @if ($history->isEmpty())
        <p class="rounded-field border border-dashed border-slate-300 bg-white px-4 py-6 text-center text-sm text-slate-600">Aucun mouvement enregistré.</p>
    @else
        <ol class="relative space-y-0 rounded-field border border-slate-200 bg-white">
            @foreach ($history as $entry)
                <li class="flex gap-3 border-b border-slate-100 px-4 py-3 last:border-0">
                    <span class="mt-1.5 size-2 shrink-0 rounded-full bg-primary" aria-hidden="true"></span>
                    <div class="min-w-0 flex-1">
                        <p class="text-sm font-medium text-slate-900">
                            @if ($entry['url'])<a href="{{ $entry['url'] }}" class="tap underline decoration-slate-300">{{ $entry['label'] }}</a>@else{{ $entry['label'] }}@endif
                        </p>
                        @if ($entry['detail'])<p class="mt-0.5 text-sm text-slate-600">{{ $entry['detail'] }}</p>@endif
                        <p class="mt-0.5 text-xs text-slate-500 tabular">{{ $entry['at']->format('d/m/Y H:i') }}@if ($entry['user']) · {{ $entry['user'] }}@endif</p>
                    </div>
                </li>
            @endforeach
        </ol>
    @endif
</section>
