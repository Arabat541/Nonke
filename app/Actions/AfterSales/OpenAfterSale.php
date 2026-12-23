<?php

namespace App\Actions\AfterSales;

use App\Enums\AfterSaleDecision;
use App\Enums\AfterSaleStatus;
use App\Enums\DeviceStatus;
use App\Enums\SaleStatus;
use App\Exceptions\StockRuleViolation;
use App\Models\AfterSale;
use App\Models\Device;
use App\Models\Sale;
use App\Models\SaleItem;
use App\Models\Shop;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/**
 * Ouvre un SAV sur un appareil vendu et sous garantie. L'appareil reste « vendu ». Un jeton déjà utilisé
 * renvoie le SAV existant sans rien écrire. Verrous : boutique, puis appareil, puis lecture de la vente et des SAV.
 */
class OpenAfterSale
{
    public static function allowed(User $actor, Sale $sale): bool
    {
        return $actor->isPatron() || ($actor->shop_id === $sale->shop_id && $actor->can('ventes.vendre'));
    }

    /**
     * Troc qu'on ne peut plus annuler, car l'ancien téléphone n'est plus en boutique : qui pourrait l'annuler ouvre un
     * SAV même sans garantie, pour donner un autre téléphone au client (jamais d'argent).
     */
    public static function warrantyWaived(User $actor, Sale $sale): bool
    {
        return $actor->can('ventes.annuler')
            && ($actor->isPatron() || $actor->shop_id === $sale->shop_id)
            && $sale->status === SaleStatus::Payee
            && $sale->isTradeIn() && $sale->tradeIn->returned_at === null && $sale->tradeIn->returnableDevice() === null;
    }

    public function handle(User $actor, Device $device, string $reason, string $idempotencyKey): AfterSale
    {
        if ($existing = $this->existing($actor, $idempotencyKey)) {
            return $existing;
        }

        // Jamais le nom de la boutique qui détient l'IMEI.
        if (! $actor->isPatron() && $device->shop_id !== $actor->shop_id) {
            throw new StockRuleViolation(['imei' => 'IMEI introuvable dans le stock de cette boutique.']);
        }

        $reason = trim($reason);
        if ($reason === '') {
            throw new StockRuleViolation(['reason' => 'Le motif du retour est obligatoire.']);
        }

        try {
            return DB::transaction(function () use ($actor, $device, $reason, $idempotencyKey) {
                $shop = Shop::whereKey($device->shop_id)->lockForUpdate()->firstOrFail();

                if ($existing = $this->existing($actor, $idempotencyKey)) {
                    return $existing;
                }

                $device = Device::withoutGlobalScope('shop')->lockForUpdate()->findOrFail($device->id);

                return $this->open($actor, $shop, $device, $reason, $idempotencyKey);
            });
        } catch (QueryException $e) {
            // Double envoi simultané : le second bute sur le jeton unique, on renvoie le premier.
            if ($existing = $this->existing($actor, $idempotencyKey)) {
                return $existing;
            }

            throw $e;
        }
    }

    private function open(User $actor, Shop $shop, Device $device, string $reason, string $idempotencyKey): AfterSale
    {
        if ($device->status !== DeviceStatus::Vendu) {
            throw new StockRuleViolation(['imei' => "Cet appareil n'est pas vendu : pas de SAV possible."]);
        }

        [$item, $previous] = $this->origin($device);
        if (! $item) {
            throw new StockRuleViolation(['imei' => 'Aucune vente payée trouvée pour cet appareil.']);
        }

        $sale = Sale::withoutGlobalScope('shop')->findOrFail($item->sale_id);
        if (! self::allowed($actor, $sale)) {
            throw new AuthorizationException;
        }

        $waived = self::warrantyWaived($actor, $sale);
        $warrantyEnd = $sale->warrantyEndsAt();
        if (! $waived && $warrantyEnd === null) {
            throw new StockRuleViolation(['imei' => "Cette vente n'a pas de garantie."]);
        }
        // Le dernier jour de garantie compte en entier (dates dans le fuseau de l'application).
        if (! $waived && now()->startOfDay()->gt($warrantyEnd->copy()->startOfDay())) {
            throw new StockRuleViolation(['imei' => 'Garantie terminée le '.$warrantyEnd->format('d/m/Y').'.']);
        }

        if ($open = $device->openAfterSale()) {
            throw new StockRuleViolation(['imei' => "Un SAV est déjà ouvert sur cet appareil (n° {$open->number})."]);
        }

        $afterSale = AfterSale::create([
            'shop_id' => $shop->id,
            'number' => $this->nextNumber($shop),
            'sale_id' => $sale->id,
            'sale_item_id' => $item->id,
            'device_id' => $device->id,
            'previous_after_sale_id' => $previous?->id,
            'reason' => mb_substr($reason, 0, 500),
            'status' => AfterSaleStatus::Ouvert,
            'opened_by' => $actor->id,
            'opened_at' => now(),
            'idempotency_key' => $idempotencyKey,
        ]);

        activity('sav')
            ->performedOn($afterSale)
            ->causedBy($actor)
            ->withProperties([
                'number' => $afterSale->number, 'sale_number' => $sale->number, 'imei' => $device->imei, 'reason' => $afterSale->reason,
            ])
            ->tap(fn ($activity) => $activity->shop_id = $afterSale->shop_id)
            ->log('SAV ouvert');

        return $afterSale;
    }

    /**
     * Ligne de vente de l'appareil : sa ligne non rendue dans une vente payée ; sinon, s'il remplace un appareil
     * échangé, la ligne du SAV d'origine (même vente, même garantie).
     *
     * @return array{0: ?SaleItem, 1: ?AfterSale}
     */
    private function origin(Device $device): array
    {
        $item = SaleItem::where('item_type', $device->getMorphClass())->where('item_id', $device->id)
            ->whereNull('returned_at')
            ->whereHas('sale', fn ($q) => $q->withoutGlobalScope('shop')->where('status', SaleStatus::Payee))
            ->latest('id')->first();

        if ($item) {
            return [$item, null];
        }

        $previous = AfterSale::withoutGlobalScope('shop')
            ->where('replacement_device_id', $device->id)
            ->where('status', AfterSaleStatus::Termine)
            ->where('decision', AfterSaleDecision::Echange)
            ->latest('id')->first();

        if (! $previous) {
            return [null, null];
        }

        $item = SaleItem::whereKey($previous->sale_item_id)
            ->whereHas('sale', fn ($q) => $q->withoutGlobalScope('shop')->where('status', SaleStatus::Payee))
            ->first();

        return [$item, $item ? $previous : null];
    }

    /** Suite du plus grand numéro de SAV de la boutique (appelé sous le verrou de la boutique). */
    private function nextNumber(Shop $shop): string
    {
        $max = (int) AfterSale::withoutGlobalScopes()->where('shop_id', $shop->id)
            ->max(DB::raw("CAST(SUBSTRING_INDEX(number, '-S', -1) AS UNSIGNED)"));

        return sprintf('%s-S%04d', $shop->receipt_prefix, $max + 1);
    }

    /** SAV déjà ouvert avec ce jeton. Un jeton d'une autre boutique est refusé : il ne donne jamais son SAV. */
    public function existing(User $actor, string $key): ?AfterSale
    {
        $afterSale = AfterSale::withoutGlobalScopes()->where('idempotency_key', $key)->first();
        if ($afterSale && ! $actor->isPatron() && $actor->shop_id !== $afterSale->shop_id) {
            throw new AuthorizationException;
        }

        return $afterSale;
    }
}
