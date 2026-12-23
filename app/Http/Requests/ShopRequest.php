<?php

namespace App\Http\Requests;

use App\Support\Phone;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class ShopRequest extends FormRequest
{
    protected function prepareForValidation(): void
    {
        $this->merge([
            'receipt_prefix' => strtoupper(trim((string) $this->input('receipt_prefix'))),
            'phone_1' => $this->filled('phone_1') ? Phone::normalize($this->input('phone_1')) : null,
            'phone_2' => $this->filled('phone_2') ? Phone::normalize($this->input('phone_2')) : null,
            'mobile_money_phone' => $this->filled('mobile_money_phone') ? Phone::normalize($this->input('mobile_money_phone')) : null,
        ]);
    }

    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:100'],
            'city' => ['required', 'string', 'max:100'],
            'address' => ['nullable', 'string', 'max:255'],
            'phone_1' => ['nullable', 'digits:10'],
            'phone_2' => ['nullable', 'digits:10'],
            'rccm' => ['nullable', 'string', 'max:60'],
            'tax_number' => ['nullable', 'string', 'max:60'],
            'mobile_money_phone' => ['nullable', 'digits:10'],
            'receipt_prefix' => ['required', 'regex:/^[A-Z0-9]{2,6}$/', Rule::unique('shops', 'receipt_prefix')->ignore($this->route('shop'))],
            'thermal_printer' => ['nullable', 'string', 'max:100'],
            'a5_printer' => ['nullable', 'string', 'max:100'],
            'logo' => ['nullable', 'image', 'mimes:jpeg,png,webp', 'max:2048'],
        ];
    }

    public function attributes(): array
    {
        return [
            'name' => 'nom commercial',
            'city' => 'ville',
            'address' => 'adresse',
            'phone_1' => 'numéro principal',
            'phone_2' => 'second numéro',
            'rccm' => 'numéro RCCM',
            'tax_number' => 'compte contribuable',
            'mobile_money_phone' => 'numéro mobile money',
            'receipt_prefix' => 'préfixe des reçus',
            'thermal_printer' => 'imprimante de tickets',
            'a5_printer' => 'imprimante A5',
            'logo' => 'logo',
        ];
    }

    public function messages(): array
    {
        return [
            'receipt_prefix.regex' => 'Le préfixe des reçus contient 2 à 6 lettres ou chiffres, sans espace ni tiret.',
            'phone_1.digits' => 'Le numéro principal doit compter 10 chiffres.',
            'phone_2.digits' => 'Le second numéro doit compter 10 chiffres.',
            'mobile_money_phone.digits' => 'Le numéro mobile money doit compter 10 chiffres.',
        ];
    }
}
