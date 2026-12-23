<?php

namespace App\Actions\Sales;

use App\Actions\Sales\Concerns\ChecksSaleInput;
use App\Actions\Sales\Concerns\WritesSaleStock;
use App\Enums\DeviceStatus;
use App\Enums\PaymentKind;
use App\Enums\SaleStatus;
use App\Exceptions\StockRuleViolation;
use App\Models\Sale;
use App\Models\User;
use App\Support\Imei;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/**
 * Enregistre une vente. Sous le plafond de remise (ou si l'auteur peut valider), elle est encaissée tout de
 * suite ; au-dessus, elle attend la validation et ses articles sont réservés. Une transaction ; un jeton déjà
 * utilisé renvoie la vente existante sans rien écrire.
 */
class RecordSale
{
    use ChecksSaleInput, WritesSaleStock;

    public static function allowed(User $actor, int $shopId): bool
    {
        return $actor->isPatron() || ($actor->shop_id === $shopId && $actor->can('ventes.vendre'));
    }

    /**
     * @param  array{shop_id: int, idempotency_key: string, customer_id?: ?int, warranty_days?: int, discount?: int,
     *     imeis?: list<string>, accessories?: list<array{product_id: int, quantity: int}>,
     *     payments?: list<array{method: string, network?: ?string, reference?: ?string, amount: int}>}  $data
     */
    public function handle(User $actor, array $data): Sale
    {
        if ($existing = $this->replayed($actor, $data['idempotency_key'])) {
            return $existing;
        }

        $shopId = (int) $data['shop_id'];
        if (! self::allowed($actor, $shopId)) {
            throw new AuthorizationException;
        }

        $imeis = $this->checkImeis($data['imeis'] ?? []);
        $accessories = $this->checkAccessories($data['accessories'] ?? []);
        if ($imeis === [] && $accessories === []) {
            throw new StockRuleViolation(['imeis' => 'Ajoutez au moins un appareil ou un accessoire.']);
        }

        $discount = $this->wholeNumber($data['discount'] ?? 0, 'discount', 'La remise doit être un nombre entier de FCFA, 0 ou plus.');
        if ($discount > 0 && ! $actor->can('remises.accorder')) {
            throw new StockRuleViolation(['discount' => "Vous n'avez pas le droit d'accorder une remise."]);
        }

        $warranty = $this->wholeNumber($data['warranty_days'] ?? 0, 'warranty_days', 'La garantie doit être un nombre entier de jours, 0 ou plus.');

        try {
            return DB::transaction(fn () => $this->record($actor, $data, $shopId, $imeis, $accessories, $discount, $warranty));
        } catch (QueryException|StockRuleViolation $e) {
            // Double envoi : l'autre requête a commis entre-temps (clé unique, ou appareil déjà vendu).
            if ($existing = $this->replayed($actor, $data['idempotency_key'])) {
                return $existing;
            }

            throw $e;
        }
    }

    protected function record(User $actor, array $data, int $shopId, array $imeis, array $accessories, int $discount, int $warranty): Sale
    {
        $shop = $this->lockShop($shopId);
        if (! $shop->is_active) {
            throw new StockRuleViolation(['shop' => 'Cette boutique est désactivée : aucune vente possible.']);
        }

        $customerId = $this->checkCustomer($data['customer_id'] ?? null, $imeis !== []);

        // Verrou des lignes avant toute écriture : un IMEI ne se vend qu'une fois.
        $lines = [];
        foreach ($imeis as $index => $imei) {
            $lines[] = $this->deviceLine($shopId, $imei, "imeis.$index");
        }
        foreach ($accessories as $index => $line) {
            $lines[] = $this->productLine($shopId, $index, $line);
        }

        $lineTotals = array_map(fn (array $l) => $l['unit_price'] * $l['quantity'], $lines);
        $subtotal = array_sum($lineTotals);

        if ($discount > $subtotal) {
            throw new StockRuleViolation(['discount' => 'La remise ne peut pas dépasser le total de la vente.']);
        }

        $cap = Sale::capFor($subtotal);
        $selfValidated = $discount > $cap && $actor->can('remises.valider');
        $paidNow = $discount <= $cap || $selfValidated;
        $total = $subtotal - $discount;

        $payments = $paidNow ? $this->checkPayments($total, $data['payments'] ?? []) : [];

        $sale = Sale::create([
            'shop_id' => $shopId,
            'customer_id' => $customerId,
            'seller_id' => $actor->id,
            'status' => $paidNow ? SaleStatus::Payee : SaleStatus::EnAttente,
            'subtotal' => $subtotal,
            'discount' => $discount,
            'total' => $total,
            'discount_by' => $discount > 0 ? $actor->id : null,
            'warranty_days' => $warranty,
            'validated_by' => $selfValidated ? $actor->id : null,
            'validated_at' => $selfValidated ? now() : null,
            'paid_at' => $paidNow ? now() : null,
            'idempotency_key' => $data['idempotency_key'],
        ]);

        $this->addLines($actor, $sale, $lines, $discount,
            $paidNow ? DeviceStatus::Vendu : DeviceStatus::Reserve,
            $paidNow ? null : 'Vente en attente de validation');

        if ($paidNow) {
            $this->assignNumber($sale);
            $this->writePayments($actor, $sale, $payments, PaymentKind::Encaissement);
        }

        if ($discount > 0) {
            $this->logSale($actor, $sale, 'Remise accordée', [
                'amount' => $discount,
                'percentage' => round($discount * 100 / $subtotal, 2),
                'author_id' => $actor->id,
            ]);
        }
        if ($selfValidated) {
            $this->logSale($actor, $sale, 'Remise validée', ['amount' => $discount, 'validated_by' => $actor->id]);
        }

        return $sale;
    }

    /** @return list<string> */
    private function checkImeis(array $imeis): array
    {
        $seen = [];
        foreach (array_values($imeis) as $index => $raw) {
            $imei = Imei::normalize((string) $raw);
            if (! Imei::isWellFormed($imei)) {
                throw new StockRuleViolation(["imeis.$index" => "L'IMEI doit compter 15 chiffres."]);
            }
            if (in_array($imei, $seen, true)) {
                throw new StockRuleViolation(["imeis.$index" => 'Cet IMEI est saisi deux fois.']);
            }
            $seen[] = $imei;
        }

        return $seen;
    }
}
