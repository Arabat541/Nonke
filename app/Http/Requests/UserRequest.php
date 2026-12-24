<?php

namespace App\Http\Requests;

use App\Models\User;
use App\Rules\NotObviousPassword;
use App\Support\Phone;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class UserRequest extends FormRequest
{
    protected function prepareForValidation(): void
    {
        $this->merge([
            'phone' => Phone::normalize((string) $this->input('phone')),
            'shop_id' => $this->input('role') === 'patron' ? null : $this->input('shop_id'),
        ]);
    }

    public function rules(): array
    {
        $user = $this->route('user');

        return [
            'name' => ['required', 'string', 'max:100'],
            'phone' => ['required', 'digits:10', Rule::unique('users', 'phone')->ignore($user)],
            'email' => ['nullable', 'email', 'max:255', Rule::unique('users', 'email')->ignore($user)],
            'role' => ['required', Rule::in(array_keys(config('nonke_permissions.roles')))],
            'shop_id' => [
                Rule::requiredIf(fn () => $this->input('role') !== 'patron'),
                'nullable',
                Rule::exists('shops', 'id')->where('is_active', true),
            ],
            'password' => [$user ? 'nullable' : 'required', 'string', 'min:8', 'confirmed', new NotObviousPassword($this->input('phone'))],
        ];
    }

    public function after(): array
    {
        return [function (Validator $validator) {
            $user = $this->route('user');
            $role = $this->input('role');

            if ($role === 'gerant' && $this->input('shop_id')) {
                if (self::shopHasOtherActiveGerant((int) $this->input('shop_id'), $user)) {
                    $validator->errors()->add('role', 'Cette boutique a déjà un gérant actif.');
                }
            }

            if ($user?->isPatron() && $role !== 'patron' && self::isLastActivePatron($user)) {
                $validator->errors()->add('role', 'Il faut garder au moins un patron actif.');
            }
        }];
    }

    /**
     * Au plus un gérant actif par boutique (SPEC « Gérant : un par boutique »).
     */
    public static function shopHasOtherActiveGerant(int $shopId, ?User $except = null): bool
    {
        return User::role('gerant')
            ->where('shop_id', $shopId)
            ->where('is_active', true)
            ->when($except, fn ($q) => $q->whereKeyNot($except->id))
            ->exists();
    }

    public static function isLastActivePatron(User $user): bool
    {
        return ! User::role('patron')->where('is_active', true)->whereKeyNot($user->id)->exists();
    }

    public function attributes(): array
    {
        return [
            'name' => 'nom',
            'phone' => 'numéro de téléphone',
            'email' => 'e-mail',
            'role' => 'rôle',
            'shop_id' => 'boutique',
            'password' => 'mot de passe',
        ];
    }

    public function messages(): array
    {
        return [
            'phone.digits' => 'Le numéro doit compter 10 chiffres.',
            'phone.unique' => 'Ce numéro est déjà utilisé par un autre compte.',
            'shop_id.required' => 'Choisissez la boutique de ce compte.',
            'shop_id.exists' => 'Cette boutique est archivée ou n\'existe pas.',
        ];
    }
}
