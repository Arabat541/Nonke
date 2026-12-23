@php use App\Support\ActivityPresenter; @endphp
<x-layouts.app title="Journal">
    <x-page-header title="Journal d'activité" subtitle="Qui a fait quoi, avec les valeurs avant et après." />

    <form method="GET" action="{{ route('journal.index') }}" x-data="{ ouvert: {{ array_filter($filters) ? 'true' : 'false' }} }"
          class="mb-5 rounded-field border border-slate-200 bg-white">
        <button type="button" @click="ouvert = !ouvert" class="flex h-12 w-full cursor-pointer items-center justify-between px-4 text-sm font-medium text-slate-900 sm:hidden" :aria-expanded="ouvert">
            Filtres @if (array_filter($filters))<span class="text-primary">({{ count(array_filter($filters)) }})</span>@endif
            <x-icon name="chevron-right" class="size-4 transition-transform" ::class="ouvert && 'rotate-90'" />
        </button>
        <div class="grid gap-3 border-t border-slate-200 p-4 sm:grid! sm:grid-cols-5 sm:items-end sm:border-0" :class="ouvert ? 'grid' : 'hidden'">
            <div>
                <label for="du" class="field-label">Du</label>
                <input id="du" name="du" type="date" value="{{ $filters['du'] ?? '' }}" class="field-input">
            </div>
            <div>
                <label for="au" class="field-label">Au</label>
                <input id="au" name="au" type="date" value="{{ $filters['au'] ?? '' }}" class="field-input">
            </div>
            <div>
                <label for="user_id" class="field-label">Auteur</label>
                <select id="user_id" name="user_id" class="field-input">
                    <option value="">Tous</option>
                    @foreach ($users as $u)
                        <option value="{{ $u->id }}" @selected(($filters['user_id'] ?? null) == $u->id)>{{ $u->name }}</option>
                    @endforeach
                </select>
            </div>
            <div>
                <label for="log_name" class="field-label">Type</label>
                <select id="log_name" name="log_name" class="field-input">
                    <option value="">Tous</option>
                    @foreach (ActivityPresenter::LOG_NAMES as $value => $label)
                        <option value="{{ $value }}" @selected(($filters['log_name'] ?? null) === $value)>{{ $label }}</option>
                    @endforeach
                </select>
            </div>
            <div class="flex gap-2">
                <button class="btn-primary flex-1">Filtrer</button>
                @if (array_filter($filters))
                    <a href="{{ route('journal.index') }}" class="btn-secondary px-3" aria-label="Effacer les filtres">×</a>
                @endif
            </div>
        </div>
    </form>

    @if ($activities->isEmpty())
        <div class="rounded-field border border-dashed border-slate-300 bg-white px-4 py-8 text-center text-sm text-slate-600">Aucune activité pour ces critères.</div>
    @else
        <ol class="divide-y divide-slate-100 rounded-field border border-slate-200 bg-white">
            @foreach ($activities as $activity)
                @php $changes = ActivityPresenter::changes($activity->log_name, $activity->properties->toArray(), $activity->shop_id); @endphp
                <li class="px-4 py-3">
                    <div class="flex flex-wrap items-baseline justify-between gap-x-3 gap-y-0.5">
                        <p class="text-sm text-slate-900">
                            <span class="font-medium">{{ $activity->causer?->name ?? 'Système' }}</span>
                            <span class="text-slate-500">·</span>
                            {{ ActivityPresenter::headline($activity->log_name, $activity->description, $activity->event) }}
                            @php $subject = $activity->log_name === 'reglages' ? null : $activity->subject; @endphp
                            @if ($name = $subject instanceof \App\Models\Shop ? $subject->displayName() : ($subject instanceof \App\Models\Sale ? $subject->displayNumber() : $subject?->name))
                                <span class="text-slate-600">— {{ $name }}</span>
                            @endif
                        </p>
                        <p class="tabular text-xs text-slate-500">
                            <time datetime="{{ $activity->created_at->toIso8601String() }}">{{ $activity->created_at->format('d/m/Y H:i') }}</time>
                            @if ($activity->shop) · {{ $activity->shop->displayName() }} @endif
                        </p>
                    </div>
                    @if ($changes)
                        <dl class="mt-2 space-y-1 text-sm">
                            @foreach ($changes as $c)
                                <div class="flex flex-wrap gap-x-2">
                                    <dt class="text-slate-500">{{ $c['label'] }} :</dt>
                                    <dd class="text-slate-900">
                                        @if ($c['old'] !== '')<span class="text-slate-500 line-through decoration-slate-400">{{ $c['old'] }}</span>@endif
                                        @if ($c['old'] !== '' && $c['new'] !== '') → @endif
                                        {{ $c['new'] }}
                                    </dd>
                                </div>
                            @endforeach
                        </dl>
                    @endif
                </li>
            @endforeach
        </ol>
        <div class="mt-4">{{ $activities->links() }}</div>
    @endif
</x-layouts.app>
