<?php

namespace App\Actions\Cash\Concerns;

use App\Models\CashMovement;
use App\Models\Shop;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/** Verrou de la boutique (premier ordre de toute transaction qui écrit dans la caisse) et journal `caisse`. */
trait LocksShop
{
    protected function lockShop(int $shopId): Shop
    {
        return Shop::whereKey($shopId)->lockForUpdate()->firstOrFail();
    }

    /** Plusieurs boutiques, toujours par id croissant : deux actions croisées ne se bloquent jamais. */
    protected function lockShops(int ...$shopIds): void
    {
        Shop::whereIn('id', array_unique($shopIds))->orderBy('id')->lockForUpdate()->get();
    }

    /**
     * Transaction qui verrouille d'abord la boutique (ou les boutiques), jouée une seule fois par jeton : un jeton déjà
     * utilisé renvoie ce que $existing retrouve, sans rien écrire. Relu sous le verrou et après un conflit d'unicité
     * (envoi simultané).
     *
     * @param  int|list<int>  $shopIds
     * @param  callable(string): mixed  $existing
     * @param  callable(): mixed  $write
     */
    protected function onceInShopTransaction(int|array $shopIds, ?string $key, callable $existing, callable $write): mixed
    {
        $find = fn () => $key === null ? null : $existing($key);

        if ($found = $find()) {
            return $found;
        }

        try {
            return DB::transaction(function () use ($shopIds, $find, $write) {
                is_int($shopIds) ? $this->lockShop($shopIds) : $this->lockShops(...$shopIds);

                return $find() ?? $write();
            });
        } catch (QueryException $e) {
            if ($found = $find()) {
                return $found;
            }

            throw $e;
        }
    }

    protected function movementWithKey(string $key): ?CashMovement
    {
        return CashMovement::withoutGlobalScopes()->where('idempotency_key', $key)->first();
    }

    protected function logCash(User $actor, ?Model $subject, int $shopId, string $description, array $properties = []): void
    {
        $log = activity('caisse')->causedBy($actor)->withProperties($properties)
            ->tap(fn ($activity) => $activity->shop_id = $shopId);

        if ($subject) {
            $log->performedOn($subject);
        }

        $log->log($description);
    }
}
