<?php

namespace App\Http\Requests;

use App\Enums\CashBucket;
use App\Enums\CashPlace;
use App\Enums\SupplierPaymentSource;
use App\Support\ShopContext;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class PurchaseRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()->can('stock.acheter');
    }

    protected function prepareForValidation(): void
    {
        $context = app(ShopContext::class);

        // Un gérant, un vendeur ou un patron qui consulte une boutique : la boutique du contexte, jamais celle du formulaire.
        if (! $context->isAllShops()) {
            $this->merge(['shop_id' => $context->shopId()]);
        }

        // Seuls les espaces (y compris insécables) sont retirés : « 95 000 » devient 95000 ; « 95000.5 » ou « -5 »
        // restent tels quels et la règle « integer, min:0 » les refuse, au lieu d'un montant faux en silence.
        $clean = function ($v) {
            if (! is_string($v)) {
                return $v;
            }
            $v = preg_replace('/[\s\x{00A0}\x{202F}]+/u', '', $v) ?? '';

            return $v === '' ? null : (ctype_digit($v) ? (int) $v : $v);
        };

        // Règlement : ne restent que les champs qui servent au mode choisi ; les autres, masqués à l'écran, sont ignorés.
        $settlement = (array) $this->input('settlement', []);
        $settlement['mode'] = $settlement['mode'] ?? 'credit';
        if ($settlement['mode'] === 'credit') {
            $settlement = ['mode' => 'credit'];
        } else {
            $settlement['source'] = $settlement['source'] ?? 'caisse';
            if ($settlement['mode'] !== 'partiel') {
                unset($settlement['amount']);
            } else {
                $settlement['amount'] = $clean($settlement['amount'] ?? null);
            }
            unset($settlement[$settlement['source'] === 'caisse' ? 'paid_on' : 'place']);
            if ($settlement['source'] === 'banque') {
                unset($settlement['bucket']);
            }
        }

        $this->merge([
            'settlement' => $settlement,
            'devices' => array_values(array_map(fn (array $d) => [
                ...$d,
                'acquisition_cost' => $clean($d['acquisition_cost'] ?? null),
                'sale_price' => $clean($d['sale_price'] ?? null),
                'storage' => trim((string) ($d['storage'] ?? '')) ?: null,
                'color' => trim((string) ($d['color'] ?? '')) ?: null,
            ], (array) $this->input('devices', []))),
            'accessories' => array_values(array_map(fn (array $a) => [
                ...$a,
                'quantity' => $clean($a['quantity'] ?? null),
                'unit_cost' => $clean($a['unit_cost'] ?? null),
                'sale_price' => $clean($a['sale_price'] ?? null),
            ], (array) $this->input('accessories', []))),
        ]);
    }

    public function rules(): array
    {
        $money = ['integer', 'min:0', 'max:100000000'];

        return [
            'shop_id' => ['required', Rule::exists('shops', 'id')->where('is_active', true)],
            'supplier_id' => ['required', 'integer', Rule::exists('suppliers', 'id')->whereNull('archived_at')],
            'invoice_number' => ['nullable', 'string', 'max:60'],
            'purchased_on' => ['required', 'date', 'before_or_equal:today'],
            // Laissés vides : délai et garantie habituels du fournisseur.
            'due_on' => ['nullable', 'date', 'after_or_equal:purchased_on'],
            'warranty_days' => ['nullable', 'integer', 'between:0,730'],
            'idempotency_key' => ['required', 'uuid'],
            'devices' => ['array', 'max:200'],
            'devices.*.phone_model_id' => ['required', Rule::exists('phone_models', 'id')->where('is_active', true)],
            'devices.*.imei' => ['required', 'string', 'max:30'],
            'devices.*.condition' => ['required', Rule::in(['neuf', 'occasion'])],
            'devices.*.acquisition_cost' => ['required', ...$money],
            'devices.*.sale_price' => ['nullable', ...$money],
            'devices.*.storage' => ['nullable', 'string', 'max:30'],
            'devices.*.color' => ['nullable', 'string', 'max:30'],
            'accessories' => ['array', 'max:200'],
            'accessories.*.accessory_id' => ['required', 'distinct', Rule::exists('accessories', 'id')->where('is_active', true)],
            'accessories.*.quantity' => ['required', 'integer', 'min:1', 'max:100000'],
            'accessories.*.unit_cost' => ['required', ...$money],
            'accessories.*.sale_price' => ['nullable', ...$money],
            'settlement.mode' => ['required', Rule::in(['entier', 'partiel', 'credit'])],
            'settlement.source' => ['nullable', Rule::enum(SupplierPaymentSource::class)],
            'settlement.place' => ['nullable', Rule::enum(CashPlace::class)],
            'settlement.bucket' => ['nullable', Rule::enum(CashBucket::class)],
            'settlement.amount' => ['required_if:settlement.mode,partiel', 'integer', 'min:1'],
            'settlement.reference' => ['nullable', 'string', 'max:100'],
            'settlement.paid_on' => ['nullable', 'date_format:Y-m-d', 'before_or_equal:today'],
        ];
    }

    public function messages(): array
    {
        return [
            'shop_id.required' => 'Choisissez la boutique qui reçoit cette facture.',
            'supplier_id.required' => 'Choisissez le fournisseur.',
            'supplier_id.exists' => 'Ce fournisseur est archivé ou introuvable.',
            'due_on.after_or_equal' => "La date limite ne peut pas être avant la date de l'achat.",
            'warranty_days.between' => 'La garantie va de 0 à 730 jours.',
            'devices.*.phone_model_id.required' => 'Choisissez le modèle.',
            'devices.*.phone_model_id.exists' => 'Ce modèle est archivé ou introuvable.',
            'devices.*.imei.required' => "Saisissez l'IMEI.",
            'devices.*.acquisition_cost.required' => "Saisissez le prix d'achat.",
            'accessories.*.accessory_id.required' => "Choisissez l'accessoire.",
            'accessories.*.accessory_id.distinct' => 'Cet accessoire figure deux fois : regroupez les quantités.',
            'accessories.*.quantity.min' => 'Au moins 1.',
            'accessories.*.unit_cost.required' => "Saisissez le prix d'achat unitaire.",
            'settlement.amount.required_if' => 'Saisissez le montant payé.',
            'settlement.amount.integer' => 'Le montant doit être un nombre entier de FCFA.',
            'settlement.amount.min' => 'Le montant doit être supérieur à 0.',
            'settlement.paid_on.before_or_equal' => 'La date du paiement ne peut pas être dans le futur.',
        ];
    }

    public function after(): array
    {
        return [function (Validator $validator) {
            if (empty($this->input('devices')) && empty($this->input('accessories'))) {
                $validator->errors()->add('lines', 'Ajoutez au moins un téléphone ou un accessoire.');
            }

            $this->checkRights($validator);
        }];
    }

    /** Droits du paiement fait avec la facture (voir RecordSupplierPayment::allowed), avec un message sur le bon champ. */
    private function checkRights(Validator $validator): void
    {
        if ($this->input('settlement.mode') === 'credit') {
            return;
        }

        $user = $this->user();
        if (! $user->can('fournisseurs.payer')) {
            $validator->errors()->add('settlement.mode', "Vous n'avez pas le droit de payer un fournisseur : enregistrez la facture à crédit.");
        } elseif (in_array($this->input('settlement.source'), ['banque', 'hors_caisse'], true) && ! $user->isPatron()) {
            $validator->errors()->add('settlement.source', 'Seul le patron paie par la banque ou hors caisse.');
        } elseif ($this->input('settlement.place') === 'coffre' && ! $user->can('caisse.coffre')) {
            $validator->errors()->add('settlement.place', "Vous n'avez pas le droit de sortir de l'argent du coffre.");
        }
    }
}
