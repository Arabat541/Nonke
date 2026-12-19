<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/** Parts de paiement d'une vente (encaissement d'une vente validée) ; les règles servent aussi à SaleRequest. */
class PaymentPartsRequest extends FormRequest
{
    /** @return array<string, list<mixed>> */
    public static function partRules(): array
    {
        return [
            'payments' => ['nullable', 'array', 'max:10'],
            'payments.*.method' => ['required', 'string', 'in:especes,mobile_money'],
            'payments.*.amount' => ['required', 'integer', 'min:1'],
            'payments.*.network' => ['nullable', 'string', 'max:20'],
            'payments.*.reference' => ['nullable', 'string', 'max:100'],
        ];
    }

    public function rules(): array
    {
        return self::partRules();
    }

    public function attributes(): array
    {
        return self::partAttributes();
    }

    /** @return array<string, string> */
    public static function partAttributes(): array
    {
        return [
            'payments.*.method' => 'moyen de paiement',
            'payments.*.amount' => 'montant',
            'payments.*.network' => 'réseau',
            'payments.*.reference' => 'référence',
        ];
    }
}
