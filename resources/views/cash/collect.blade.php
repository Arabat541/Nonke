<x-layouts.app title="Collecte du coffre">
    <x-page-header title="Collecte du coffre" :back="route('caisse.index')" subtitle="Saisissez ce que vous emportez réellement." />

    @if ($needsShop)
        @include('cash._needs-shop')
    @else
        @include('cash._errors')
        <form method="POST" action="{{ route('caisse.collect.store') }}" class="space-y-5 rounded-field border border-slate-200 bg-white p-4" x-data="{ sending: false }" @submit="sending = true">
            @csrf
            @include('cash._idempotency')
            @include('cash._buckets', ['key' => 'collected', 'buckets' => $buckets, 'expected' => $safe])
            <div>
                <label for="f-note" class="field-label">Note <span class="font-normal text-slate-500">(obligatoire s'il y a un écart)</span></label>
                <textarea id="f-note" name="note" rows="2" maxlength="255" class="field-input">{{ old('note') }}</textarea>
            </div>
            <button type="submit" class="btn-primary w-full sm:w-auto" :disabled="sending">Enregistrer la collecte</button>
        </form>
    @endif
</x-layouts.app>
