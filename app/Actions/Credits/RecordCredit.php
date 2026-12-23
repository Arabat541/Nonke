<?php

namespace App\Actions\Credits;

use App\Actions\Credits\Concerns\WritesCredit;
use App\Actions\Sales\Concerns\ChecksSaleInput;
use App\Actions\Sales\Concerns\WritesSaleStock;
use App\Enums\CreditState;
use App\Enums\CustomerLevel;
use App\Enums\DeviceStatus;
use App\Enums\SaleStatus;
use App\Exceptions\StockRuleViolation;
use App\Models\CreditPlan;
use App\Models\Customer;
use App\Models\Sale;
use App\Models\User;
use App\Support\Imei;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/**
 * Prépare une vente à crédit d'un seul appareil : articles réservés, contrat établi, rien d'encaissé. L'acompte se paie
 * à la signature (SignCredit). Une remise au-dessus du plafond et un client en retard, dans n'importe quelle boutique,
 * demandent chacun leur accord avant le contrat. Une transaction ; un jeton déjà utilisé renvoie le crédit existant.
 */
class RecordCredit
{
    use ChecksSaleInput, WritesCredit, WritesSaleStock;

    public static function allowed(User $actor, int $shopId): bool
    {
        return self::inShop($actor, $shopId) && $actor->can('credits.creer') && $actor->can('ventes.vendre');
    }

    /**
     * @param  array{shop_id: int, idempotency_key: string, customer_id: ?int, imei: string, warranty_days?: int, discount?: int,
     *     accessories?: list<array{product_id: int, quantity: int}>, deposit: int, rhythm: string, installment_amount: int,
     *     reference_name: string, reference_phone: string, reference_link: string, approve_late?: bool}  $data
     */
    public function handle(User $actor, array $data): CreditPlan
    {
        if ($existing = $this->replayedPlan($actor, $data['idempotency_key'])) {
            return $existing;
        }

        $shopId = (int) $data['shop_id'];
        if (! self::allowed($actor, $shopId)) {
            throw new AuthorizationException;
        }

        $data['imei'] = Imei::normalize((string) ($data['imei'] ?? ''));
        if (! Imei::isWellFormed($data['imei'])) {
            throw new StockRuleViolation(['imei' => "Choisissez l'appareil vendu à crédit."]);
        }
        $data['accessories'] = $this->checkAccessories($data['accessories'] ?? []);
        $data['discount'] = $this->wholeNumber($data['discount'] ?? 0, 'discount', 'La remise doit être un nombre entier de FCFA, 0 ou plus.');
        if ($data['discount'] > 0 && ! $actor->can('remises.accorder')) {
            throw new StockRuleViolation(['discount' => "Vous n'avez pas le droit d'accorder une remise."]);
        }
        $data['warranty_days'] = $this->wholeNumber($data['warranty_days'] ?? 0, 'warranty_days', 'La garantie doit être un nombre entier de jours, 0 ou plus.');

        try {
            return DB::transaction(fn () => $this->record($actor, $data, $shopId));
        } catch (QueryException|StockRuleViolation $e) {
            // Double envoi : l'autre requête a commis entre-temps (clé unique, ou appareil déjà réservé).
            if ($existing = $this->replayedPlan($actor, $data['idempotency_key'])) {
                return $existing;
            }

            throw $e;
        }
    }

    private function record(User $actor, array $data, int $shopId): CreditPlan
    {
        if (! $this->lockShop($shopId)->is_active) {
            throw new StockRuleViolation(['shop' => 'Cette boutique est désactivée : aucune vente possible.']);
        }

        $customer = Customer::findOrFail($this->checkCustomer($data['customer_id'] ?? null, true));
        $identity = $this->checkIdentity($customer, $shopId);

        $device = $this->deviceLine($shopId, $data['imei'], 'imei');
        $lines = [$device];
        foreach ($data['accessories'] as $index => $line) {
            $lines[] = $this->productLine($shopId, $index, $line);
        }

        $subtotal = array_sum(array_map(fn (array $l) => $l['unit_price'] * $l['quantity'], $lines));
        if ($data['discount'] > $subtotal) {
            throw new StockRuleViolation(['discount' => 'La remise ne peut pas dépasser le total de la vente.']);
        }
        $total = $subtotal - $data['discount'];
        $terms = $this->checkTerms($data, $total, $customer);

        $selfValidated = $data['discount'] > Sale::capFor($subtotal) && $actor->can('remises.valider');
        $sale = Sale::create([
            'shop_id' => $shopId,
            'customer_id' => $customer->id,
            'seller_id' => $actor->id,
            'status' => SaleStatus::EnAttente,
            'subtotal' => $subtotal,
            'discount' => $data['discount'],
            'total' => $total,
            'discount_by' => $data['discount'] > 0 ? $actor->id : null,
            'warranty_days' => $data['warranty_days'],
            'validated_by' => $selfValidated ? $actor->id : null,
            'validated_at' => $selfValidated ? now() : null,
            'idempotency_key' => $data['idempotency_key'],
        ]);
        $this->addLines($actor, $sale, $lines, $data['discount'], DeviceStatus::Reserve, 'Crédit en préparation');

        $late = $customer->isLateAnywhere();
        $selfApproved = $late && $actor->isPatron() && ! empty($data['approve_late']);
        $plan = CreditPlan::create([
            'shop_id' => $shopId,
            'sale_id' => $sale->id,
            'customer_id' => $customer->id,
            'customer_identity_id' => $identity->id,
            'device_id' => $device['model']->id,
            'state' => CreditState::EnPreparation,
            'needs_patron' => $late,
            'patron_approved_by' => $selfApproved ? $actor->id : null,
            'patron_approved_at' => $selfApproved ? now() : null,
        ] + $terms);
        if ($customer->level !== CustomerLevel::Complete) {
            $customer->update(['level' => CustomerLevel::Complete]);
        }

        $this->advance($sale, $plan);

        $this->logCredit($actor, $plan, 'Crédit préparé', ['total' => $total, 'deposit' => $plan->deposit]);
        if ($data['discount'] > 0) {
            $this->logSale($actor, $sale, 'Remise accordée', [
                'amount' => $data['discount'], 'percentage' => round($data['discount'] * 100 / $subtotal, 2), 'author_id' => $actor->id,
            ]);
        }
        if ($selfValidated) {
            $this->logSale($actor, $sale, 'Remise validée', ['amount' => $data['discount'], 'validated_by' => $actor->id]);
        }
        if ($selfApproved) {
            $this->logCredit($actor, $plan, 'Crédit accordé à un client en retard');
        }

        return $plan;
    }

    /** Un jeton d'une autre boutique, ou déjà utilisé par une vente ou un troc, ne donne jamais son document. */
    private function replayedPlan(User $actor, string $key): ?CreditPlan
    {
        $sale = $this->existing($key);
        if (! $sale) {
            return null;
        }
        if (! self::inShop($actor, $sale->shop_id)) {
            throw new AuthorizationException;
        }

        return $sale->creditPlan ?? throw new StockRuleViolation(['idempotency_key' => 'Ce formulaire a déjà servi pour une autre vente : rechargez la page.']);
    }
}
