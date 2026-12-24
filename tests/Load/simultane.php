<?php

/*
| Ventes simultanées sur la base du test de charge : DB_DATABASE=nonke_charge php tests/Load/simultane.php [vendeurs] [ventes]
| Chaque vendeur est un processus. Tous vendent le même accessoire et se disputent les mêmes téléphones dans deux boutiques.
| À la fin : aucun téléphone vendu deux fois, stock égal à la somme des mouvements, une ligne de caisse par paiement.
*/

use App\Actions\Sales\RecordSale;
use App\Exceptions\StockRuleViolation;
use App\Models\Device;
use App\Models\Product;
use App\Models\Shop;
use App\Models\User;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

require __DIR__.'/../../vendor/autoload.php';
$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
if (! str_contains(DB::getDatabaseName(), 'charge')) {
    exit('Base refusée : son nom doit contenir « charge ».'.PHP_EOL);
}
$workers = (int) ($argv[1] ?? 8);
$count = (int) ($argv[2] ?? 25);
$shops = Shop::where('receipt_prefix', 'like', 'V%X')->orderBy('id')->limit(2)->pluck('id');
$patron = User::role('patron')->first();
Auth::login($patron);

if (($argv[3] ?? '') === 'vendeur') {
    [$sold, $refused, $times] = [0, 0, []];
    for ($i = 0; $i < $count; $i++) {
        $shop = $shops[$i % 2];
        $app->forgetScopedInstances();
        $product = Product::withoutGlobalScopes()->where('shop_id', $shop)->first();
        // Une fois sur deux, tous visent le même appareil au même moment.
        $device = Device::withoutGlobalScopes()->where('shop_id', $shop)->where('status', 'en_stock')->orderBy('id')->skip(random_int(0, 1) * random_int(1, 80))->first();
        $start = microtime(true);
        try {
            app(RecordSale::class)->handle($patron, [
                'shop_id' => $shop, 'idempotency_key' => (string) Str::uuid(), 'customer_id' => 100001, 'imeis' => [$device->imei],
                'accessories' => [['product_id' => $product->id, 'quantity' => 1]], 'discount' => 0, 'warranty_days' => 0,
                'payments' => [['method' => 'especes', 'amount' => $device->sale_price + $product->sale_price]],
            ]);
            $sold++;
        } catch (StockRuleViolation $e) {
            // Seul refus attendu : le téléphone vient d'être vendu par un autre.
            if (! str_contains(implode(' ', array_keys($e->errors)), 'imei')) {
                exit(json_encode($e->errors, JSON_UNESCAPED_UNICODE));
            }
            $refused++;
        }
        $times[] = microtime(true) - $start;
    }
    sort($times);
    exit(json_encode([$sold, $refused, $times[(int) (count($times) * .95)]]));
}

foreach ($shops as $shop) {
    if (! Product::withoutGlobalScopes()->where('shop_id', $shop)->exists()) {
        $product = Product::create(['shop_id' => $shop, 'accessory_id' => DB::table('accessories')->value('id'), 'quantity' => 100000, 'average_cost' => 1000, 'sale_price' => 3000]);
        DB::table('stock_movements')->insert(['shop_id' => $shop, 'item_type' => 'product', 'item_id' => $product->id, 'type' => 'achat', 'quantity' => 100000, 'unit_cost' => 1000, 'created_at' => now()]);
    }
}
$last = DB::table('sales')->max('id');
$processes = [];
$start = microtime(true);
for ($w = 0; $w < $workers; $w++) {
    $processes[] = [proc_open([PHP_BINARY, __FILE__, (string) $workers, (string) $count, 'vendeur'], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes), $pipes];
}
$sold = $refused = $slowest = 0;
foreach ($processes as [$process, $pipes]) {
    $out = stream_get_contents($pipes[1]);
    $result = json_decode($out, true);
    if (! is_array($result) || ! array_is_list($result)) {
        echo 'ÉCHEC : ', Str::limit($out.stream_get_contents($pipes[2]), 600), PHP_EOL;

        continue;
    }
    $sold += $result[0];
    $refused += $result[1];
    $slowest = max($slowest, $result[2]);
}
printf("%d ventes, %d refus (téléphone déjà pris), %.1f s ; 95 %% des ventes en moins de %.2f s.\n", $sold, $refused, microtime(true) - $start, $slowest);

$twice = DB::table('sale_items')->where('sale_id', '>', $last)->where('item_type', 'device')->select('item_id')->groupBy('item_id')->havingRaw('COUNT(*) > 1')->count();
$stock = DB::table('products as p')->whereRaw('p.quantity <> (SELECT SUM(m.quantity) FROM stock_movements m WHERE m.item_type = "product" AND m.item_id = p.id)')->count();
$cash = DB::table('payments as p')->where('p.sale_id', '>', $last)
    ->whereRaw('(SELECT COUNT(*) FROM cash_movements c WHERE c.source_type = "payment" AND c.source_id = p.id AND c.amount = p.amount) <> 1')->count();
$recorded = DB::table('sales')->where('id', '>', $last)->count();
$numbers = DB::table('sales')->where('id', '>', $last)->distinct()->count('number');
echo $sold > 0 && $twice + $stock + $cash === 0 && $recorded === $sold && $numbers === $sold ? 'Tout est juste.' : "FAUX : $twice doublons, $stock stocks, $cash paiements, $recorded ventes écrites, $numbers numéros.", PHP_EOL;
