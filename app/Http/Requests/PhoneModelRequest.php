<?php

namespace App\Http\Requests;

use App\Models\PhoneModel;
use App\Support\SimilarName;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class PhoneModelRequest extends FormRequest
{
    public function authorize(): bool
    {
        // Création : patron, qui enregistre une facture fournisseur, ou qui vend (téléphone repris en troc). Modification : patron seul.
        return $this->isMethod('post')
            ? $this->user()->canAny(['stock.acheter', 'ventes.vendre'])
            : $this->user()->isPatron();
    }

    protected function prepareForValidation(): void
    {
        $this->merge([
            'brand' => trim(preg_replace('/\s+/', ' ', (string) $this->input('brand'))),
            'name' => trim(preg_replace('/\s+/', ' ', (string) $this->input('name'))),
            'category' => $this->input('category', 'telephone'),
        ]);
    }

    public function rules(): array
    {
        $current = $this->route('phoneModel');

        return [
            'brand' => ['required', 'string', 'max:60'],
            'name' => [
                'required', 'string', 'max:100',
                Rule::unique('phone_models')->where('brand', $this->input('brand'))->ignore($current),
            ],
            'category' => ['required', Rule::in(array_keys(PhoneModel::CATEGORIES))],
        ];
    }

    public function messages(): array
    {
        return ['name.unique' => 'Ce modèle existe déjà pour cette marque.'];
    }

    public function after(): array
    {
        return [function (Validator $validator) {
            if ($validator->errors()->isNotEmpty() || $this->boolean('confirm_similar')) {
                return;
            }

            /** @var PhoneModel|null $current */
            $current = $this->route('phoneModel');
            if ($current && $current->brand === $this->input('brand') && $current->name === $this->input('name')) {
                return;
            }

            $names = PhoneModel::where('brand', $this->input('brand'))
                ->when($current, fn ($q) => $q->whereKeyNot($current->id))
                ->pluck('name');

            if ($similar = SimilarName::find($this->input('name'), $names)) {
                $validator->errors()->add('name', "Un modèle proche existe déjà : {$similar}. Confirmez pour créer quand même.");
            }
        }];
    }
}
