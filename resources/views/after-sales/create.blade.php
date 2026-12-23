<x-layouts.app title="Ouvrir un SAV">
    <x-page-header title="Ouvrir un SAV" :back="route('sav.index')" subtitle="Appareil vendu par la boutique et encore sous garantie." />

    <form method="POST" action="{{ route('sav.store') }}" class="space-y-4 rounded-field border border-slate-200 bg-white p-4" x-data="{ sending: false }" @submit="sending = true">
        @csrf
        <input type="hidden" name="idempotency_key" value="{{ old('idempotency_key', $idempotencyKey) }}">
        <x-field name="imei" label="IMEI de l'appareil" :value="$imei" :required="true" inputmode="numeric" maxlength="30" autocomplete="off" class="tabular" />
        <div>
            <label for="f-reason" class="field-label">Motif du retour</label>
            <textarea id="f-reason" name="reason" rows="3" maxlength="500" required class="field-input"
                      placeholder="Ex. ne charge plus, écran qui clignote"
                      @error('reason') aria-invalid="true" aria-describedby="f-reason-error" @enderror>{{ old('reason') }}</textarea>
            @error('reason')<p id="f-reason-error" class="field-error">{{ $message }}</p>@enderror
        </div>
        <button type="submit" class="btn-primary w-full sm:w-auto" :disabled="sending">Ouvrir le SAV</button>
    </form>
</x-layouts.app>
