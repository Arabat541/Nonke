<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class SaleRequest extends FormRequest
{
    public function rules(): array
    {
        return [
            'idempotency_key' => ['required', 'uuid'],
            'customer_id' => ['nullable', 'integer'],
            'warranty_days' => ['nullable', 'integer', 'min:0', 'max:3650'],
            'discount' => ['required', 'integer', 'min:0'],
            'imeis' => ['nullable', 'array', 'max:50'],
            'imeis.*' => ['required', 'string', 'max:30'],
            'accessories' => ['nullable', 'array', 'max:50'],
            'accessories.*.product_id' => ['required', 'integer'],
            'accessories.*.quantity' => ['required', 'integer', 'min:1', 'max:100000'],
            ...PaymentPartsRequest::partRules(),
        ];
    }

    public function attributes(): array
    {
        return [
            'discount' => 'remise',
            'warranty_days' => 'garantie',
            'customer_id' => 'client',
            'accessories.*.quantity' => 'quantité',
            'accessories.*.product_id' => 'accessoire',
            ...PaymentPartsRequest::partAttributes(),
        ];
    }
}
