<?php

namespace App\Support;

use App\Models\CreditPlan;
use App\Models\Installment;
use App\Models\Sale;
use App\Models\Shop;

/**
 * Valeurs d'un contrat de crédit, copiées quand il est établi : une réimpression est identique, même si un réglage, la
 * fiche du client ou celle de la boutique change ensuite. Vue : contracts/v{version}. Une version en service ne se
 * modifie plus : une nouvelle rédaction crée la suivante.
 */
class CreditContract
{
    public const VERSION = 1;

    /** @return array<string, mixed> */
    public static function snapshot(Shop $shop, Sale $sale, CreditPlan $plan, Settings $settings): array
    {
        $sale->load(['customer', 'seller', 'items']);
        $plan->load(['device.phoneModel', 'identity', 'installments']);
        $device = $plan->device;
        $identity = $plan->identity;
        $phones = fn (?string ...$numbers) => collect($numbers)->filter()->map(fn ($n) => Phone::format($n))->implode(' / ');

        return [
            'shop' => [
                'name' => $shop->name, 'display' => $shop->displayName(), 'city' => $shop->city, 'address' => $shop->address,
                'phones' => $phones($shop->phone_1, $shop->phone_2), 'rccm' => $shop->rccm, 'tax_number' => $shop->tax_number,
                'mobile_money' => $phones($shop->mobile_money_phone),
            ],
            'seller' => ['name' => $sale->seller->name, 'role' => config('nonke_permissions.roles.'.$sale->seller->roleName())],
            'customer' => [
                'name' => $sale->customer->name, 'address' => $sale->customer->address, 'phone' => $phones($sale->customer->phone),
                'identity_type' => $identity->type->label(), 'identity_number' => $identity->number,
                'identity_issued_on' => $identity->issued_on->format('d/m/Y'), 'identity_expires_on' => $identity->expires_on->format('d/m/Y'),
            ],
            'reference' => ['name' => $plan->reference_name, 'phone' => $phones($plan->reference_phone), 'link' => $plan->reference_link],
            'device' => [
                'brand' => $device->phoneModel->brand, 'model' => $device->phoneModel->name, 'storage' => $device->storage,
                'color' => $device->color, 'imei' => $device->imei, 'condition' => $device->condition->label(),
            ],
            'accessories' => $sale->items->reject->isDevice()->map(fn ($i) => $i->quantity.' × '.$i->label)->values()->all(),
            'price' => [
                'subtotal' => $sale->subtotal, 'discount' => $sale->discount, 'total' => $sale->total, 'deposit' => $plan->deposit,
                'deposit_pct' => round($plan->deposit * 100 / $sale->total, 1), 'deposit_min_pct' => (int) $settings->get('credit_acompte_min_pct'),
                'balance' => $sale->total - $plan->deposit,
            ],
            'rhythm' => $plan->rhythm->value,
            'installment_amount' => $plan->installment_amount,
            'installments' => $plan->installments->map(fn (Installment $i) => ['due_on' => $i->due_on->format('d/m/Y'), 'amount' => $i->amount])->all(),
            'issued_on' => $plan->issued_on->format('d/m/Y'),
            'withdrawal_ends_on' => $plan->withdrawal_ends_on->format('d/m/Y'),
            'withdrawal_days' => (int) $settings->get('credit_retractation_jours'),
            'max_months' => (int) $settings->get('credit_duree_max_mois'),
            'penalty' => $plan->penaltyTerms(),
            'default_days' => $plan->default_days, 'notice_days' => $plan->notice_days,
            'return_days' => (int) $settings->get('credit_restitution_jours'),
            'warranty_days' => $sale->warranty_days,
            'warranty_ends_on' => $sale->warranty_days > 0 ? $plan->issued_on->addDays($sale->warranty_days)->format('d/m/Y') : null,
            'keep_years' => (int) $settings->get('credit_conservation_ans'),
            'data_contact' => $settings->get('credit_contact_donnees'),
            'artci' => $settings->get('credit_artci_numero'),
        ];
    }

    /** Barème en toutes lettres : contrat et fiche du crédit. */
    public static function penaltyText(array $terms): string
    {
        $value = $terms['type'] === 'pourcentage' ? $terms['value'].' % du montant impayé de cette échéance' : fcfa($terms['value']);

        return "{$value}, par {$terms['rhythm']} de retard commencé";
    }
}
