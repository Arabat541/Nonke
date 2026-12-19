<?php

namespace App\Http\Requests;

use App\Models\Customer;
use App\Support\Phone;
use Illuminate\Foundation\Http\FormRequest;

class CustomerRequest extends FormRequest
{
    protected function prepareForValidation(): void
    {
        $this->merge([
            'name' => trim((string) $this->input('name')),
            'phone' => Phone::normalize((string) $this->input('phone')),
            'address' => $this->filled('address') ? trim((string) $this->input('address')) : null,
        ]);
    }

    public function rules(): array
    {
        $current = $this->route('customer');

        return [
            'name' => ['required', 'string', 'max:120'],
            'phone' => [
                'required', 'digits:10',
                function (string $attribute, mixed $value, \Closure $fail) use ($current) {
                    $other = Customer::where('phone', $value)
                        ->when($current, fn ($q) => $q->whereKeyNot($current->getKey()))
                        ->first();
                    if ($other) {
                        $fail("Ce numéro est déjà celui de {$other->name}.");
                    }
                },
            ],
            'address' => ['nullable', 'string', 'max:255'],
        ];
    }

    public function attributes(): array
    {
        return ['name' => 'nom', 'phone' => 'numéro', 'address' => 'adresse'];
    }

    public function messages(): array
    {
        return ['phone.digits' => 'Le numéro doit compter 10 chiffres.'];
    }
}
