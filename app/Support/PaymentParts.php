<?php

namespace App\Support;

use App\Enums\MobileNetwork;
use App\Enums\PaymentMethod;
use App\Exceptions\StockRuleViolation;

/** Parts de paiement saisies (vente, complément d'échange SAV) : une ou plusieurs, somme exacte. */
class PaymentParts
{
    /**
     * Normalise les parts de paiement et vérifie que leur somme est exactement le total.
     * Un total à 0 s'accepte sans part.
     *
     * @param  list<array<string, mixed>>  $parts
     * @return list<array{method: PaymentMethod, network: ?MobileNetwork, reference: ?string, amount: int}>
     */
    public static function check(int $total, array $parts): array
    {
        $clean = [];
        $sum = 0;

        foreach (array_values($parts) as $i => $part) {
            $method = PaymentMethod::tryFrom((string) ($part['method'] ?? ''));
            if (! $method) {
                throw new StockRuleViolation(["payments.$i.method" => 'Choisissez espèces ou mobile money.']);
            }

            $amount = $part['amount'] ?? null;
            if (! is_numeric($amount) || (int) $amount != $amount || (int) $amount <= 0) {
                throw new StockRuleViolation(["payments.$i.amount" => 'Le montant doit être un nombre entier de FCFA supérieur à 0.']);
            }

            $network = null;
            $reference = null;
            if ($method === PaymentMethod::MobileMoney) {
                $network = MobileNetwork::tryFrom((string) ($part['network'] ?? ''));
                if (! $network) {
                    throw new StockRuleViolation(["payments.$i.network" => 'Choisissez le réseau du paiement mobile.']);
                }
                $reference = trim((string) ($part['reference'] ?? ''));
                if ($reference === '') {
                    throw new StockRuleViolation(["payments.$i.reference" => 'La référence de la transaction est obligatoire.']);
                }
            }

            $clean[] = ['method' => $method, 'network' => $network, 'reference' => $reference, 'amount' => (int) $amount];
            $sum += (int) $amount;
        }

        if ($sum !== $total) {
            $message = $total === 0
                ? 'Aucun paiement à saisir : le total est de 0 FCFA.'
                : 'Les paiements ('.number_format($sum, 0, ',', ' ').' FCFA) doivent faire exactement le total ('.number_format($total, 0, ',', ' ').' FCFA).';

            throw new StockRuleViolation(['payments' => $message]);
        }

        return $clean;
    }
}
