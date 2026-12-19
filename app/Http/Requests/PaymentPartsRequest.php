<?php

namespace App\Http\Requests;

use App\Actions\Sales\CollectSale;
use App\Enums\SaleStatus;
use App\Models\Sale;
use Illuminate\Foundation\Http\FormRequest;

/** Parts de paiement d'une vente (encaissement d'une vente validée) ; les règles servent aussi à SaleRequest. */
class PaymentPartsRequest extends FormRequest
{
    /** @return array<string, list<mixed>> */
    public static function partRules(): array
    {
        return [
            'payments' => ['nullable', 'array', 'max:10'],
            'payments.*.method' => ['required', 'string', 'in:especes,mobile_money'],
            'payments.*.amount' => ['required', 'integer', 'min:1'],
            'payments.*.network' => ['nullable', 'string', 'max:20'],
            'payments.*.reference' => ['nullable', 'string', 'max:100'],
        ];
    }

    /** 403 avant toute validation (422) pour qui ne peut pas encaisser ; une vente déjà payée passe (double appui). */
    public function authorize(): bool
    {
        $sale = $this->route('sale');

        return ! $sale instanceof Sale
            || $sale->status === SaleStatus::Payee
            || CollectSale::allowed($this->user(), $sale);
    }

    public function rules(): array
    {
        return self::partRules();
    }

    public function attributes(): array
    {
        return self::partAttributes();
    }

    /** @return array<string, string> */
    public static function partAttributes(): array
    {
        return [
            'payments.*.method' => 'moyen de paiement',
            'payments.*.amount' => 'montant',
            'payments.*.network' => 'réseau',
            'payments.*.reference' => 'référence',
        ];
    }
}
