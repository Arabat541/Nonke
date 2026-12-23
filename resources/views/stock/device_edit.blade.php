<x-layouts.app title="Corriger la fiche">
    <x-page-header title="Corriger la fiche" :back="route('appareils.show', $device)" subtitle="Pour une erreur de saisie. Chaque correction est inscrite au journal." />

    <form method="POST" action="{{ route('appareils.update', $device) }}" x-data="{ envoi: false }" @submit="envoi = true">
        @csrf @method('PUT')
        <div class="grid gap-4 rounded-field border border-slate-200 bg-white p-4 sm:grid-cols-2 sm:p-5">
            <div class="sm:col-span-2">
                <label for="f-model" class="field-label">Modèle</label>
                <select id="f-model" name="phone_model_id" class="field-input">
                    @foreach ($models as $m)
                        <option value="{{ $m->id }}" @selected((int) old('phone_model_id', $device->phone_model_id) === $m->id)>{{ $m->label() }}</option>
                    @endforeach
                </select>
                @error('phone_model_id')<p class="field-error">{{ $message }}</p>@enderror
            </div>
            <x-field name="imei" label="IMEI" :value="$device->imei" required inputmode="numeric" maxlength="20" class="sm:col-span-2" />
            <div>
                <label for="f-condition" class="field-label">État</label>
                <select id="f-condition" name="condition" class="field-input">
                    @foreach (\App\Enums\DeviceCondition::cases() as $case)
                        <option value="{{ $case->value }}" @selected(old('condition', $device->condition->value) === $case->value)>{{ $case->label() }}</option>
                    @endforeach
                </select>
            </div>
            <x-number-field name="acquisition_cost" :label="$device->origin === \App\Enums\DeviceOrigin::Troc ? 'Prix de reprise' : 'Prix d\'achat'" :value="$device->acquisition_cost" unit="FCFA" />
            <x-number-field name="repair_cost" label="Coût de réparation" :value="$device->repair_cost" unit="FCFA" />
            <x-field name="storage" label="Capacité" :value="$device->storage" maxlength="30" />
            <x-field name="color" label="Couleur" :value="$device->color" maxlength="30" />
        </div>
        <div class="sticky bottom-16 mt-6 flex gap-3 border-t border-slate-200 bg-slate-50 py-3 lg:static lg:border-0 lg:bg-transparent">
            <button type="submit" class="btn-primary flex-1 sm:flex-none" :disabled="envoi">Enregistrer la correction</button>
            <a href="{{ route('appareils.show', $device) }}" class="btn-secondary">Annuler</a>
        </div>
    </form>
</x-layouts.app>
