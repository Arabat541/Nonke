<?php

namespace App\Http\Requests;

use App\Enums\CashBucket;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Montants par poche d'un comptage (`counted`) ou d'une collecte (`collected`) : entiers FCFA, 0 ou plus.
 * Les espèces sont toujours demandées ; une poche mobile money laissée vide vaut 0.
 * 403 avant toute validation pour qui n'a pas le droit ; le contrôleur vérifie ensuite allowed() de l'action.
 */
class CashAmountsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()->can($this->key() === 'collected' ? 'caisse.collecter' : 'caisse.compter_cloturer');
    }

    public function key(): string
    {
        return $this->routeIs('caisse.collect*') ? 'collected' : 'counted';
    }

    public function rules(): array
    {
        $key = $this->key();
        $buckets = array_column(CashBucket::cases(), 'value');
        $rules = [
            $key => ['required', 'array:'.implode(',', $buckets)],
            'note' => ['nullable', 'string', 'max:255'],
        ];
        if ($key === 'collected') {
            $rules['idempotency_key'] = ['required', 'uuid'];
        }
        foreach ($buckets as $bucket) {
            $rules["$key.$bucket"] = [$bucket === CashBucket::Especes->value ? 'required' : 'nullable', 'integer', 'min:0'];
        }

        return $rules;
    }

    public function attributes(): array
    {
        $attributes = [$this->key() => 'montants'];
        foreach (CashBucket::cases() as $bucket) {
            $attributes[$this->key().'.'.$bucket->value] = mb_strtolower($bucket->label());
        }

        return $attributes;
    }

    /** @return array<string, int|null> */
    public function amounts(): array
    {
        return $this->validated()[$this->key()];
    }
}
