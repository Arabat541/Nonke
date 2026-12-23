<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/** Forme des champs d'un troc. Les refus métier (points bloquants, déclaration, prix) viennent de RecordTradeIn. */
class TradeInRequest extends FormRequest
{
    public function rules(): array
    {
        return [
            'idempotency_key' => ['required', 'uuid'],
            'imei' => ['required', 'string', 'max:30'],
            'customer_id' => ['nullable', 'integer'],
            'warranty_days' => ['nullable', 'integer', 'min:0', 'max:3650'],
            'trade' => ['required', 'array'],
            'trade.phone_model_id' => ['required', 'integer'],
            'trade.imei' => ['required', 'string', 'max:30'],
            'trade.storage' => ['nullable', 'string', 'max:30'],
            'trade.color' => ['nullable', 'string', 'max:30'],
            'trade.answers' => ['nullable', 'array'],
            'trade.answers.*' => ['nullable', 'string', 'max:10'],
            'trade.declared' => ['nullable', 'boolean'],
            'trade.starting_value' => ['required', 'integer', 'min:1', 'max:100000000'],
            'trade.suggested_price' => ['required', 'integer', 'min:0', 'max:100000000'],
            'trade.final_price' => ['required', 'integer', 'min:0', 'max:100000000'],
            ...PaymentPartsRequest::partRules(),
        ];
    }

    public function attributes(): array
    {
        return [
            'imei' => 'téléphone voulu',
            'customer_id' => 'client',
            'warranty_days' => 'garantie',
            'trade.phone_model_id' => 'modèle',
            'trade.imei' => "IMEI de l'ancien téléphone",
            'trade.storage' => 'capacité',
            'trade.color' => 'couleur',
            'trade.starting_value' => 'valeur de départ',
            'trade.suggested_price' => 'prix suggéré',
            'trade.final_price' => 'prix de reprise',
            ...PaymentPartsRequest::partAttributes(),
        ];
    }
}
