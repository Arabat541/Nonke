<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/** Forme des champs d'un crédit, à la préparation et à la modification. Les refus métier viennent des actions. */
class CreditRequest extends FormRequest
{
    public function rules(): array
    {
        $terms = [
            'discount' => ['nullable', 'integer', 'min:0', 'max:100000000'],
            'warranty_days' => ['nullable', 'integer', 'min:0', 'max:3650'],
            'deposit' => ['required', 'integer', 'min:0', 'max:100000000'],
            'rhythm' => ['required', 'string', 'max:20'],
            'installment_amount' => ['required', 'integer', 'min:1', 'max:100000000'],
            'reference_name' => ['required', 'string', 'max:120'],
            'reference_phone' => ['required', 'string', 'max:30'],
            'reference_link' => ['required', 'string', 'max:60'],
        ];

        return $this->route('creditPlan') ? $terms : $terms + [
            'idempotency_key' => ['required', 'uuid'],
            'imei' => ['required', 'string', 'max:30'],
            'customer_id' => ['nullable', 'integer'],
            'address' => ['nullable', 'string', 'max:255'],
            'accessories' => ['nullable', 'array', 'max:50'],
            'accessories.*.product_id' => ['required', 'integer'],
            'accessories.*.quantity' => ['required', 'integer', 'min:1'],
            'approve_late' => ['nullable', 'boolean'],
        ];
    }

    public function attributes(): array
    {
        return [
            'imei' => 'téléphone', 'customer_id' => 'client', 'address' => 'adresse du client', 'discount' => 'remise',
            'warranty_days' => 'garantie', 'deposit' => 'acompte', 'rhythm' => 'rythme', 'installment_amount' => 'montant par échéance',
            'reference_name' => 'nom de la personne de référence', 'reference_phone' => 'numéro de la personne de référence',
            'reference_link' => 'lien avec le client', 'accessories.*.quantity' => 'quantité',
        ];
    }
}
