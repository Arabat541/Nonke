{{-- Réponse du fournisseur sur une ligne ($line, préparée par SupplierReturnController). Les champs d'une réponse non choisie sont désactivés : ils ne partent pas. --}}
@php
    $form = $line['form'];
    $id = $line['id'];
    $error = fn (string $field) => $form['errors'][$field] ?? null;
    $choice = 'flex min-h-12 cursor-pointer items-center justify-center rounded-field border px-2 text-center text-sm font-medium has-focus-visible:outline-2 has-focus-visible:outline-primary';
    $on = "'border-primary bg-primary-light text-primary-dark' : 'border-slate-300 bg-white text-slate-700'";
    $config = \Illuminate\Support\Arr::except($form, ['key', 'errors', 'note']);
@endphp
<form method="POST" action="{{ route('retours-fournisseur.answer', [$return, $id]) }}" class="mt-3 space-y-4" novalidate id="reponse-{{ $id }}"
      x-data="supplierReturnAnswer({{ \Illuminate\Support\Js::from($config) }})" @submit="sending = true">
    @csrf
    <input type="hidden" name="answers[{{ $id }}][idempotency_key]" value="{{ $form['key'] }}">

    @foreach (['line', 'shop', 'idempotency_key'] as $field)
        @if ($error($field))<div role="alert" class="rounded-field border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-800">{{ $error($field) }}</div>@endif
    @endforeach

    <fieldset>
        <legend class="field-label">Réponse du fournisseur</legend>
        <div class="grid grid-cols-2 gap-2 sm:grid-cols-4">
            @foreach (\App\Enums\SupplierReturnOutcome::cases() as $outcome)
                @continue(! $line['device'] && $outcome === \App\Enums\SupplierReturnOutcome::Repare)
                <label class="{{ $choice }}" :class="outcome === '{{ $outcome->value }}' ? {{ $on }}">
                    <input type="radio" class="sr-only" name="answers[{{ $id }}][outcome]" value="{{ $outcome->value }}" x-model="outcome"> {{ $outcome->label() }}
                </label>
            @endforeach
        </div>
        @if ($error('outcome'))<p class="field-error">{{ $error('outcome') }}</p>@endif
    </fieldset>

    <div class="space-y-4" x-show="outcome" x-cloak>
        @unless ($line['device'])
            <div>
                <label for="quantity-{{ $id }}" class="field-label">Quantité <span class="font-normal text-slate-500">(sur {{ $line['quantity'] }} en attente)</span></label>
                <input id="quantity-{{ $id }}" name="answers[{{ $id }}][quantity]" type="number" min="1" step="1" inputmode="numeric" value="{{ $form['quantity'] }}" class="field-input tabular sm:max-w-40" x-model="quantity" autocomplete="off">
                @if ($error('quantity'))<p class="field-error">{{ $error('quantity') }}</p>@endif
            </div>
        @endunless

        <fieldset x-show="outcome === 'avoir'" :disabled="outcome !== 'avoir'">
            <legend class="field-label">Montant de l'avoir</legend>
            <div class="grid gap-2 sm:grid-cols-2">
                <label class="{{ $choice }}" :class="credit_mode === 'entier' ? {{ $on }}">
                    <input type="radio" class="sr-only" name="answers[{{ $id }}][credit_mode]" value="entier" x-model="credit_mode"><span>Montant entier<span class="tabular" x-text="fullCredit"></span></span>
                </label>
                <label class="{{ $choice }}" :class="credit_mode === 'montant' ? {{ $on }}">
                    <input type="radio" class="sr-only" name="answers[{{ $id }}][credit_mode]" value="montant" x-model="credit_mode"> Moins : saisir le montant
                </label>
            </div>
            @if ($error('credit_mode'))<p class="field-error">{{ $error('credit_mode') }}</p>@endif
            <div class="mt-3" x-show="credit_mode === 'montant'">
                <label for="credit-{{ $id }}" class="field-label">Montant accordé{{ $line['device'] ? '' : ' pour ces pièces' }}</label>
                <div class="relative">
                    <input id="credit-{{ $id }}" name="answers[{{ $id }}][credit_amount]" type="number" min="1" step="1" inputmode="numeric" value="{{ $form['credit_amount'] }}" class="field-input tabular pr-16" autocomplete="off" :disabled="credit_mode !== 'montant'">
                    <span class="pointer-events-none absolute inset-y-0 right-0 flex items-center pr-3 text-sm text-slate-500">FCFA</span>
                </div>
            </div>
            @if ($error('credit_amount'))<p class="field-error">{{ $error('credit_amount') }}</p>@endif
        </fieldset>

        @if ($line['device'])
            <fieldset x-show="outcome === 'remplacement'" :disabled="outcome !== 'remplacement'" class="space-y-4">
                <div>
                    <label for="imei-{{ $id }}" class="field-label">IMEI de l'appareil reçu</label>
                    <input id="imei-{{ $id }}" name="answers[{{ $id }}][imei]" inputmode="numeric" maxlength="20" value="{{ $form['imei'] }}" class="field-input tabular" x-model="imei" placeholder="15 chiffres" autocomplete="off">
                    @if ($error('imei'))<p class="field-error">{{ $error('imei') }}</p>@endif
                    <p class="mt-1.5 text-sm text-amber-800" x-show="imeiHint" x-text="imeiHint"></p>
                </div>
                <div role="group" aria-labelledby="condition-{{ $id }}">
                    <span id="condition-{{ $id }}" class="field-label">État</span>
                    <div class="grid grid-cols-2 gap-2">
                        @foreach (\App\Enums\DeviceCondition::cases() as $condition)
                            <label class="{{ $choice }}" :class="condition === '{{ $condition->value }}' ? {{ $on }}">
                                <input type="radio" class="sr-only" name="answers[{{ $id }}][condition]" value="{{ $condition->value }}" x-model="condition"> {{ $condition->label() }}
                            </label>
                        @endforeach
                    </div>
                    @if ($error('condition'))<p class="field-error">{{ $error('condition') }}</p>@endif
                </div>
            </fieldset>

            <fieldset x-show="outcome === 'repare'" :disabled="outcome !== 'repare'">
                <label for="fee-{{ $id }}" class="field-label">Frais de réparation à payer au fournisseur</label>
                <div class="relative">
                    <input id="fee-{{ $id }}" name="answers[{{ $id }}][repair_fee]" type="number" min="0" step="1" inputmode="numeric" value="{{ $form['repair_fee'] }}" class="field-input tabular pr-16" autocomplete="off">
                    <span class="pointer-events-none absolute inset-y-0 right-0 flex items-center pr-3 text-sm text-slate-500">FCFA</span>
                </div>
                @if ($error('repair_fee'))<p class="field-error">{{ $error('repair_fee') }}</p>@else<p class="mt-1.5 text-sm text-slate-500">0 si la réparation est gratuite.</p>@endif
            </fieldset>

            <p class="text-sm text-slate-600" x-show="outcome === 'refuse'">L'appareil revient en stock « À réparer ».</p>
        @else
            <p class="text-sm text-slate-600" x-show="outcome === 'remplacement'">Les pièces reçues entrent en stock.</p>
            <fieldset x-show="outcome === 'refuse'" :disabled="outcome !== 'refuse'">
                <legend class="field-label">Les pièces refusées</legend>
                <div class="grid grid-cols-2 gap-2">
                    @foreach (['0' => 'Remises en stock', '1' => 'Jetées'] as $value => $label)
                        <label class="{{ $choice }}" :class="scrapped === '{{ $value }}' ? {{ $on }}">
                            <input type="radio" class="sr-only" name="answers[{{ $id }}][scrapped]" value="{{ $value }}" x-model="scrapped"> {{ $label }}
                        </label>
                    @endforeach
                </div>
                @if ($error('scrapped'))<p class="field-error">{{ $error('scrapped') }}</p>@endif
            </fieldset>
        @endif

        <div>
            <label for="note-{{ $id }}" class="field-label">Note <span class="font-normal text-slate-500">(facultatif)</span></label>
            <input id="note-{{ $id }}" name="answers[{{ $id }}][note]" maxlength="255" value="{{ $form['note'] }}" class="field-input" autocomplete="off">
            @if ($error('note'))<p class="field-error">{{ $error('note') }}</p>@endif
        </div>
    </div>
    <button type="submit" class="btn-primary w-full sm:w-auto" x-show="outcome" x-cloak :disabled="sending">Enregistrer la réponse</button>
</form>
