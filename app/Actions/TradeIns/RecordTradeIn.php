<?php

namespace App\Actions\TradeIns;

use App\Actions\Sales\Concerns\ChecksSaleInput;
use App\Actions\Sales\Concerns\WritesSaleStock;
use App\Actions\TradeIns\Concerns\MovesTradedDevice;
use App\Enums\DeviceStatus;
use App\Enums\PaymentKind;
use App\Enums\SaleStatus;
use App\Exceptions\StockRuleViolation;
use App\Models\PhoneModel;
use App\Models\Sale;
use App\Models\TradeIn;
use App\Models\User;
use App\Support\Imei;
use App\Support\TradeInForm;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/**
 * Troc : une vente d'un seul téléphone, sans remise, payée par l'ancien téléphone du client plus un complément réglé
 * en entier (jamais à crédit, jamais d'argent rendu). Prix de reprise jusqu'au plafond (ou auteur qui peut valider) :
 * encaissé tout de suite et l'ancien téléphone entre en stock ; au-dessus, la vente attend la validation et le client
 * garde son téléphone. Une transaction ; un jeton déjà utilisé renvoie la vente existante sans rien écrire.
 */
class RecordTradeIn
{
    use ChecksSaleInput, MovesTradedDevice, WritesSaleStock;

    public static function allowed(User $actor, int $shopId): bool
    {
        return $actor->isPatron() || ($actor->shop_id === $shopId && $actor->can('ventes.vendre'));
    }

    /**
     * @param  array{shop_id: int, idempotency_key: string, customer_id?: ?int, warranty_days?: int, imei: string,
     *     trade: array{phone_model_id: int, imei: string, storage?: ?string, color?: ?string, starting_value: int,
     *         answers: array<string, string>, declared: bool, suggested_price: int, final_price: int},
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

        $trade = $data['trade'] ?? [];
        $input = [
            'imei' => $this->imei($data['imei'] ?? '', 'imei'),
            'warranty_days' => $this->wholeNumber($data['warranty_days'] ?? 0, 'warranty_days', 'La garantie doit être un nombre entier de jours, 0 ou plus.'),
            'phone_model_id' => (int) ($trade['phone_model_id'] ?? 0),
            'traded_imei' => $this->imei($trade['imei'] ?? '', 'trade.imei'),
            'storage' => trim((string) ($trade['storage'] ?? '')) ?: null,
            'color' => trim((string) ($trade['color'] ?? '')) ?: null,
            'answers' => (array) ($trade['answers'] ?? []),
            'starting_value' => $this->wholeNumber($trade['starting_value'] ?? null, 'trade.starting_value', 'La valeur de départ doit être un nombre entier de FCFA.'),
            'suggested_price' => $this->wholeNumber($trade['suggested_price'] ?? null, 'trade.suggested_price', 'Le prix suggéré doit être un nombre entier de FCFA.'),
            'final_price' => $this->wholeNumber($trade['final_price'] ?? null, 'trade.final_price', 'Le prix de reprise doit être un nombre entier de FCFA, 0 ou plus.'),
        ];

        if ($input['traded_imei'] === $input['imei']) {
            throw new StockRuleViolation(['trade.imei' => "C'est l'IMEI du téléphone voulu par le client : saisissez celui de son ancien téléphone."]);
        }
        if ($input['starting_value'] === 0) {
            throw new StockRuleViolation(['trade.starting_value' => "Indiquez la valeur de départ de l'ancien téléphone."]);
        }
        if (($trade['final_price'] ?? '') === '') {
            throw new StockRuleViolation(['trade.final_price' => 'Indiquez le prix de reprise final.']);
        }
        if (! filter_var($trade['declared'] ?? false, FILTER_VALIDATE_BOOLEAN)) {
            throw new StockRuleViolation(['trade.declared' => 'Le client doit déclarer que le téléphone est à lui, non volé et sans crédit chez un tiers.']);
        }

        try {
            return DB::transaction(fn () => $this->record($actor, $data, $shopId, $input));
        } catch (QueryException|StockRuleViolation $e) {
            // Double envoi : l'autre requête a commis entre-temps (clé unique, ou appareil déjà vendu).
            if ($existing = $this->replayed($actor, $data['idempotency_key'])) {
                return $existing;
            }

            throw $e;
        }
    }

    private function record(User $actor, array $data, int $shopId, array $input): Sale
    {
        $shop = $this->lockShop($shopId);
        if (! $shop->is_active) {
            throw new StockRuleViolation(['shop' => 'Cette boutique est désactivée : aucun troc possible.']);
        }

        $customerId = $this->checkCustomer($data['customer_id'] ?? null, true);
        $line = $this->deviceLine($shopId, $input['imei'], 'imei');

        $model = PhoneModel::find($input['phone_model_id']);
        if (! $model) {
            throw new StockRuleViolation(['trade.phone_model_id' => "Choisissez le modèle de l'ancien téléphone."]);
        }
        $this->ensureTradable($actor, $input['traded_imei'], 'trade.imei');

        $checks = TradeInForm::check($input['answers']);
        $suggested = TradeInForm::suggested($input['starting_value'], $checks);
        $final = $input['final_price'];
        if ($suggested !== $input['suggested_price']) {
            throw new StockRuleViolation(['trade.suggested_price' => 'Les déductions ont changé pendant la saisie : le prix suggéré est maintenant de '.fcfa($suggested).'. Vérifiez le prix de reprise.']);
        }

        $this->ensurePrice($actor, $final, $suggested, $line['unit_price'], 'trade.final_price');

        $cap = TradeIn::capFor($suggested);
        $selfValidated = $final > $cap && $actor->can('remises.valider');
        $paidNow = $final <= $cap || $selfValidated;
        $payments = $paidNow ? $this->checkPayments($line['unit_price'] - $final, $data['payments'] ?? []) : [];

        $sale = Sale::create([
            'shop_id' => $shopId,
            'customer_id' => $customerId,
            'seller_id' => $actor->id,
            'status' => $paidNow ? SaleStatus::Payee : SaleStatus::EnAttente,
            'subtotal' => $line['unit_price'],
            'discount' => 0,
            'total' => $line['unit_price'],
            'warranty_days' => $input['warranty_days'],
            'validated_by' => $selfValidated ? $actor->id : null,
            'validated_at' => $selfValidated ? now() : null,
            'paid_at' => $paidNow ? now() : null,
            'idempotency_key' => $data['idempotency_key'],
        ]);

        $item = $sale->items()->create([
            'item_type' => $line['model']->getMorphClass(),
            'item_id' => $line['model']->id,
            'quantity' => 1,
            'unit_price' => $line['unit_price'],
            'discount_share' => 0,
            'line_total' => $line['unit_price'],
            'unit_cost' => $line['unit_cost'],
            'condition' => $line['condition'],
            'purchase_id' => $line['purchase_id'],
            'previous_status' => $line['previous_status'],
            'label' => $line['label'],
        ]);
        $this->takeOut($actor, $sale, $item,
            $paidNow ? DeviceStatus::Vendu : DeviceStatus::Reserve,
            $paidNow ? null : 'Troc en attente de validation');

        $tradeIn = TradeIn::create([
            'shop_id' => $shopId,
            'sale_id' => $sale->id,
            'phone_model_id' => $model->id,
            'imei' => $input['traded_imei'],
            'storage' => $input['storage'],
            'color' => $input['color'],
            'label' => trim($model->label().' '.$input['storage']).' · IMEI '.$input['traded_imei'],
            'starting_value' => $input['starting_value'],
            'deductions' => array_sum(array_column($checks, 'deduction')),
            'suggested_price' => $suggested,
            'final_price' => $final,
            'declared_at' => now(),
            'declared_to' => $actor->id,
        ]);
        $tradeIn->checks()->createMany($checks);

        if ($paidNow) {
            $this->assignNumber($sale);
            $this->enterTraded($actor, $sale, 'trade.imei');
            $this->writePayments($actor, $sale, $payments, PaymentKind::Encaissement);
        }

        $amounts = ['trade_in_price' => $final, 'suggested_price' => $suggested];
        if ($final > $suggested) {
            $this->logSale($actor, $sale, 'Prix de reprise au-dessus du prix suggéré', $amounts + ['author_id' => $actor->id]);
        }
        if ($selfValidated) {
            $this->logSale($actor, $sale, 'Prix de reprise validé', $amounts + ['validated_by' => $actor->id]);
        }

        return $sale;
    }

    private function imei(mixed $value, string $key): string
    {
        $imei = Imei::normalize((string) $value);
        if (! Imei::isWellFormed($imei)) {
            throw new StockRuleViolation([$key => "L'IMEI doit compter 15 chiffres."]);
        }

        return $imei;
    }
}
