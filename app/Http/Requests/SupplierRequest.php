<?php

namespace App\Http\Requests;

use App\Models\Supplier;
use App\Support\Phone;
use App\Support\SimilarName;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Str;
use Illuminate\Validation\Validator;

class SupplierRequest extends FormRequest
{
    public function authorize(): bool
    {
        // Création : aussi depuis un arrivage (droit d'achat). Modification : droit de gestion seul.
        return $this->isMethod('post')
            ? $this->user()->canAny(['fournisseurs.gerer', 'stock.acheter'])
            : $this->user()->can('fournisseurs.gerer');
    }

    protected function prepareForValidation(): void
    {
        // Un tableau est gardé tel quel : la règle `string` ou `integer` le refuse.
        $clean = fn (string $key, \Closure $fn) => match (true) {
            ! $this->filled($key) => null,
            is_scalar($this->input($key)) => $fn((string) $this->input($key)),
            default => $this->input($key),
        };
        $text = fn (string $key) => $clean($key, Str::squish(...));
        // Une saisie sans aucun chiffre est gardée telle quelle pour être refusée, pas effacée en silence.
        $phone = fn (string $key) => $clean($key, fn (string $value) => Phone::normalize($value) ?: $value);

        $this->merge([
            'name' => $text('name'),
            'contact_name' => $text('contact_name'),
            'phone' => $phone('phone'),
            'phone2' => $phone('phone2'),
            'city' => $text('city'),
            'address' => $text('address'),
            'note' => $clean('note', trim(...)),
            'payment_terms_days' => $this->input('payment_terms_days') ?? 0,
            'warranty_days' => $this->input('warranty_days') ?? 0,
        ]);
    }

    public function rules(): array
    {
        $current = $this->route('supplier');

        return [
            'name' => [
                'bail', 'required', 'string', 'max:120',
                // La collation de la base ignore majuscules et accents.
                function (string $attribute, mixed $value, \Closure $fail) use ($current) {
                    $other = Supplier::where('name', $value)
                        ->when($current, fn ($q) => $q->whereKeyNot($current->getKey()))
                        ->first();
                    if ($other) {
                        $fail($other->nameTakenMessage());
                    }
                },
            ],
            'contact_name' => ['nullable', 'string', 'max:120'],
            'phone' => ['bail', 'nullable', 'string', 'digits:10'],
            'phone2' => ['bail', 'nullable', 'string', 'digits:10'],
            'city' => ['nullable', 'string', 'max:80'],
            'address' => ['nullable', 'string', 'max:255'],
            'payment_terms_days' => ['required', 'integer', 'between:0,365'],
            'warranty_days' => ['required', 'integer', 'between:0,730'],
            'note' => ['nullable', 'string', 'max:2000'],
        ];
    }

    public function attributes(): array
    {
        return [
            'name' => 'nom', 'contact_name' => 'contact', 'phone' => 'téléphone', 'phone2' => 'second téléphone',
            'city' => 'ville', 'address' => 'adresse', 'payment_terms_days' => 'délai de paiement',
            'warranty_days' => 'garantie', 'note' => 'note',
        ];
    }

    public function messages(): array
    {
        return [
            'phone.digits' => 'Le numéro doit compter 10 chiffres.',
            'phone2.digits' => 'Le numéro doit compter 10 chiffres.',
        ];
    }

    public function after(): array
    {
        return [function (Validator $validator) {
            if ($validator->errors()->isNotEmpty() || $this->boolean('confirm_similar')) {
                return;
            }

            /** @var Supplier|null $current */
            $current = $this->route('supplier');
            if ($current && $current->name === $this->input('name')) {
                return;
            }

            $names = Supplier::when($current, fn ($q) => $q->whereKeyNot($current->id))->pluck('name');

            if ($similar = SimilarName::find($this->input('name'), $names)) {
                $validator->errors()->add('name', "Un fournisseur proche existe déjà : {$similar}. Confirmez pour créer quand même.");
            }
        }];
    }
}
