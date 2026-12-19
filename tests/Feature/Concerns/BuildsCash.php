<?php

namespace Tests\Feature\Concerns;

use App\Enums\CashBucket;
use App\Enums\CashMovementType;
use App\Enums\CashPlace;
use App\Models\Shop;
use App\Support\Cash;
use Illuminate\Support\Facades\DB;

/** Argent de départ dans le tiroir ou le coffre d'une boutique, et lecture des soldes. */
trait BuildsCash
{
    use BuildsSales;

    /** Écrit une ligne `ajustement` (sous le verrou de la boutique, comme une vraie écriture). */
    protected function cashIn(Shop $shop, CashPlace $place, CashBucket $bucket, int $amount): void
    {
        DB::transaction(function () use ($shop, $place, $bucket, $amount) {
            Shop::whereKey($shop->id)->lockForUpdate()->firstOrFail();
            Cash::write($shop->id, $place, $bucket, $amount, CashMovementType::Ajustement, $this->patron, null, 'Fonds de départ (test)');
        });
    }

    /** @return array<string, int> */
    protected function drawer(Shop $shop): array
    {
        return Cash::balances($shop->id, CashPlace::Tiroir);
    }

    /** @return array<string, int> */
    protected function safe(Shop $shop): array
    {
        return Cash::balances($shop->id, CashPlace::Coffre);
    }
}
