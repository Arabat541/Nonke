{{-- Personne de référence : à placer dans un composant Alpine qui contient termsBlock(). --}}
<section class="rounded-field border border-slate-200 bg-white p-4">
    <h2 class="text-base font-semibold text-slate-900">Personne de référence</h2>
    <p class="mb-3 mt-1 text-sm text-slate-600">Un proche à appeler si le client ne répond pas. Elle ne paie pas à sa place.</p>
    <div class="grid gap-4 sm:grid-cols-3">
        @foreach (['reference_name' => ['Nom', 120, 'text'], 'reference_phone' => ['Téléphone', 30, 'tel'], 'reference_link' => ['Lien avec le client', 60, 'text']] as $key => [$label, $max, $mode])
            <div>
                <label for="f-{{ $key }}" class="field-label">{{ $label }}</label>
                <input id="f-{{ $key }}" name="{{ $key }}" class="field-input" maxlength="{{ $max }}" inputmode="{{ $mode }}" autocomplete="off" x-model="terms.{{ $key }}" @if ($key === 'reference_link') placeholder="Sœur, collègue…" @endif>
                <p class="field-error" x-show="err('{{ $key }}')" x-text="err('{{ $key }}')"></p>
            </div>
        @endforeach
    </div>
</section>
