<?php

namespace App\Http\Requests;

use App\Models\Accessory;
use App\Support\SimilarName;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class AccessoryRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->isMethod('post')
            ? $this->user()->can('stock.acheter')
            : $this->user()->isPatron();
    }

    protected function prepareForValidation(): void
    {
        $this->merge([
            'name' => trim(preg_replace('/\s+/', ' ', (string) $this->input('name'))),
            'category' => trim((string) $this->input('category')) ?: null,
        ]);
    }

    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:120', Rule::unique('accessories')->ignore($this->route('accessory'))],
            'category' => ['nullable', 'string', 'max:60'],
        ];
    }

    public function messages(): array
    {
        return ['name.unique' => 'Cet accessoire existe déjà.'];
    }

    public function after(): array
    {
        return [function (Validator $validator) {
            if ($validator->errors()->isNotEmpty() || $this->boolean('confirm_similar')) {
                return;
            }

            /** @var Accessory|null $current */
            $current = $this->route('accessory');
            if ($current && $current->name === $this->input('name')) {
                return;
            }

            $names = Accessory::when($current, fn ($q) => $q->whereKeyNot($current->id))->pluck('name');

            if ($similar = SimilarName::find($this->input('name'), $names)) {
                $validator->errors()->add('name', "Un accessoire proche existe déjà : {$similar}. Confirmez pour créer quand même.");
            }
        }];
    }
}
