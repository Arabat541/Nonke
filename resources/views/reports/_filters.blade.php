@php $input = $filters->toInput($report); $custom = array_filter($filters->values, fn ($v, $k) => $v !== '' && $k !== 'periode', ARRAY_FILTER_USE_BOTH); @endphp
<form method="GET" action="{{ route('rapports.show', $report->key()) }}" class="mb-3 rounded-field border border-slate-200 bg-white p-3" x-data="{ open: {{ $custom ? 'true' : 'false' }} }">
    @if (count($shops) > 1)
        <fieldset class="mb-3">
            <legend class="field-label">Boutiques</legend>
            <div class="flex flex-wrap gap-2">
                @foreach ($shops as $id => $name)
                    <label class="flex h-11 cursor-pointer items-center gap-2 rounded-field border border-slate-300 px-3 text-sm text-slate-800 has-checked:border-primary has-checked:bg-primary-light has-checked:text-primary-dark">
                        <input type="checkbox" name="boutiques[]" value="{{ $id }}" class="size-4 accent-primary" @checked(in_array($id, $filters->shopIds, true))>{{ $name }}
                    </label>
                @endforeach
            </div>
        </fieldset>
    @endif
    <div class="grid grid-cols-2 gap-3 sm:grid-cols-4">
        @if ($report->usesDay())
            <div class="col-span-2 sm:col-span-1"><label for="f-date" class="field-label">Jour</label><input id="f-date" type="date" name="date" value="{{ $input['date'] }}" class="field-input"></div>
        @elseif ($report->usesPeriod())
            <div><label for="f-du" class="field-label">Du</label><input id="f-du" type="date" name="du" value="{{ $input['du'] }}" class="field-input"></div>
            <div><label for="f-au" class="field-label">Au</label><input id="f-au" type="date" name="au" value="{{ $input['au'] }}" class="field-input"></div>
        @endif
        @php $extra = $report->filters(auth()->user(), $filters->shopIds); @endphp
        @if (count($extra) > 1)
            <button type="button" class="col-span-2 flex h-10 items-center text-sm font-medium text-primary sm:hidden" @click="open = ! open" :aria-expanded="open"><span x-text="open ? 'Masquer les filtres' : 'Plus de filtres'">Plus de filtres</span></button>
        @endif
        @foreach ($extra as $name => $filter)
            <div class="col-span-2 sm:col-span-1 sm:!block" @if (count($extra) > 1) x-show="open" @unless ($custom) x-cloak @endunless @endif>
                <label for="f-{{ $name }}" class="field-label">{{ $filter['label'] }}</label>
                @isset($filter['options'])
                    <select id="f-{{ $name }}" name="{{ $name }}" class="field-input">
                        @unless (isset($filter['default']))<option value="">Tous</option>@endunless
                        @foreach ($filter['options'] as $value => $label)<option value="{{ $value }}" @selected((string) $value === (string) $filters->value($name))>{{ $label }}</option>@endforeach
                    </select>
                @else
                    <input id="f-{{ $name }}" name="{{ $name }}" value="{{ $filters->value($name) }}" class="field-input" autocomplete="off">
                @endisset
            </div>
        @endforeach
        <div class="col-span-2 flex items-end gap-2 sm:col-span-1">
            <button class="btn-primary flex-1">Afficher</button>
            @if (request()->query())<a href="{{ route('rapports.show', $report->key()) }}" class="btn-secondary px-4">Effacer</a>@endif
        </div>
    </div>
</form>
<div class="mb-5 flex flex-wrap items-center gap-2">
    @foreach (['pdf' => 'PDF', 'xlsx' => 'Excel'] as $format => $label)
        {{-- Un jeton par bouton : demander l'Excel après le PDF est un autre document. --}}
        <form method="POST" action="{{ route('rapports.exports.store') }}">
            @csrf
            <input type="hidden" name="rapport" value="{{ $report->key() }}">
            <input type="hidden" name="format" value="{{ $format }}">
            <input type="hidden" name="idempotency_key" value="{{ (string) Str::uuid() }}">
            @foreach ($input as $name => $value)
                @foreach ((array) $value as $v)<input type="hidden" name="{{ is_array($value) ? $name.'[]' : $name }}" value="{{ $v }}">@endforeach
            @endforeach
            <button class="btn-secondary h-11 text-sm">Fichier {{ $label }}</button>
        </form>
    @endforeach
    <a href="{{ route('rapports.exports.index') }}" class="flex h-11 items-center px-2 text-sm font-medium text-primary hover:underline">Mes fichiers</a>
    @error('format')<p class="field-error w-full" role="alert">{{ $message }}</p>@enderror
</div>
