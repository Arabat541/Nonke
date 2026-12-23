<?php

namespace Database\Seeders;

use App\Actions\AfterSales\ExchangeDevice;
use App\Actions\AfterSales\FinishRepair;
use App\Actions\AfterSales\OpenAfterSale;
use App\Actions\AfterSales\RefundAfterSale;
use App\Actions\AfterSales\StartRepair;
use App\Actions\Cash\ApproveRecurringExpense;
use App\Actions\Cash\CloseCash;
use App\Actions\Cash\CollectSafe;
use App\Actions\Cash\CountCash;
use App\Actions\Cash\RecordExpense;
use App\Actions\Cash\ReviewCashCount;
use App\Actions\CreateUser;
use App\Actions\Credits\RecordCredit;
use App\Actions\Credits\RecordCreditPayment;
use App\Actions\Credits\SignCredit;
use App\Actions\Sales\CancelSale;
use App\Actions\Sales\RecordSale;
use App\Actions\Stock\FinishDeviceRepair;
use App\Actions\Stock\OpenInventory;
use App\Actions\Stock\ReceiveTransfer;
use App\Actions\Stock\RecordInventoryCount;
use App\Actions\Stock\RecordInventoryScan;
use App\Actions\Stock\RecordPurchase;
use App\Actions\Stock\ReviewInventory;
use App\Actions\Stock\SendTransfer;
use App\Actions\Stock\SetDevicePrice;
use App\Actions\Stock\ValidateInventory;
use App\Actions\Suppliers\AnswerSupplierReturnLine;
use App\Actions\Suppliers\RecordSupplierPayment;
use App\Actions\Suppliers\SendSupplierReturn;
use App\Actions\TradeIns\RecordTradeIn;
use App\Enums\CashBucket;
use App\Enums\CashPlace;
use App\Enums\DeviceStatus;
use App\Enums\ExpenseRhythm;
use App\Enums\SupplierPaymentSource;
use App\Enums\SupplierReturnOutcome;
use App\Models\Accessory;
use App\Models\CreditPlan;
use App\Models\Customer;
use App\Models\CustomerIdentity;
use App\Models\DeductionRule;
use App\Models\Device;
use App\Models\PhoneModel;
use App\Models\Product;
use App\Models\Purchase;
use App\Models\RecurringExpense;
use App\Models\Shop;
use App\Models\Supplier;
use App\Models\User;
use App\Support\Cash;
use App\Support\TradeInForm;
use Illuminate\Database\Seeder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Données d'essai locales (jamais en production) : 2 boutiques, un patron,
 * un gérant et un vendeur par boutique, un catalogue et un arrivage par boutique, un transfert reçu, un transfert en alerte, un inventaire validé, des clients et des ventes (payées dans chaque boutique, une en attente de validation, une annulée) ;
 * dans la première boutique : une caisse clôturée avant-hier, une caisse comptée à vérifier, deux dépenses récurrentes
 * (une approuvée, une à approuver par le patron), un arrivage partiellement payé, un SAV par décision,
 * trois fournisseurs avec une facture payée comptant, une en retard, un retour clos par un avoir et un retour en cours,
 * les déductions du troc, deux trocs payés (un ancien téléphone à réparer, l'autre réparé et en vente) et un troc à valider ;
 * dix semaines de ventes passées dans les deux boutiques (page Évolution) ;
 * des crédits : un soldé, un en retard et un en cours dans la seconde boutique, un à signer dans la première. Mot de passe de tous les comptes : « password ».
 *
 *   php artisan migrate:fresh --seed && php artisan db:seed --class=DemoSeeder
 */
class DemoSeeder extends Seeder
{
    public function run(CreateUser $createUser, RecordPurchase $recordPurchase): void
    {
        if (app()->isProduction()) {
            throw new RuntimeException('DemoSeeder est réservé aux essais locaux.');
        }

        // Tout se passe avant-hier à partir de 9 h, puis hier (voir seedCashAndAfterSales) : aucune date dans le futur.
        Carbon::setTestNow(now()->subDays(2)->setTime(9, 0));

        $patron = $createUser->handle(['name' => 'Patron Essai', 'phone' => '0101010101', 'password' => 'password', 'role' => 'patron']);

        $shops = [
            ['city' => 'Abengourou', 'receipt_prefix' => 'ABG', 'address' => 'Quartier Commerce', 'phone_1' => '0707070707',
                'gerant' => ['Gérant Abengourou', '0202020201'], 'vendeur' => ['Vendeur Abengourou', '0202020202']],
            ['city' => 'Agnibilékrou', 'receipt_prefix' => 'AGN', 'address' => null, 'phone_1' => null,
                'gerant' => ['Gérant Agnibilékrou', '0303030301'], 'vendeur' => ['Vendeur Agnibilékrou', '0303030302']],
        ];

        $shopIds = [];
        foreach ($shops as $data) {
            $shop = Shop::create([
                'name' => 'Nonké',
                'city' => $data['city'],
                'receipt_prefix' => $data['receipt_prefix'],
                'address' => $data['address'],
                'phone_1' => $data['phone_1'],
            ]);

            foreach (['gerant', 'vendeur'] as $role) {
                [$name, $phone] = $data[$role];
                $createUser->handle(['name' => $name, 'phone' => $phone, 'password' => 'password', 'role' => $role, 'shop_id' => $shop->id]);
            }

            $shopIds[] = $shop->id;
        }

        $this->seedStock($patron, $recordPurchase, $shopIds);
        $this->seedSuppliers($patron, $recordPurchase, $shopIds[0]);
        $this->seedTradeIns($patron, $recordPurchase, $shopIds[0]);
        $this->seedCashAndAfterSales($patron, $recordPurchase, $shopIds[0]);
        $this->seedCredits($patron, $recordPurchase, $shopIds);
        Carbon::setTestNow();
        Auth::logout();
    }

    /**
     * Étape 8, par les actions. Dans la seconde boutique : un crédit soldé en avance, un en retard avec sa pénalité, un
     * hebdomadaire à jour. Dans la première, daté d'aujourd'hui : un crédit préparé, contrat à faire signer.
     *
     * @param  list<int>  $shopIds
     */
    private function seedCredits(User $patron, RecordPurchase $recordPurchase, array $shopIds): void
    {
        $today = Carbon::now()->addDay()->setTime(8, 0);
        $model = PhoneModel::where('name', 'Galaxy A15')->value('id');
        $supplier = Supplier::where('name', 'Grossiste Adjamé')->value('id');

        $prepare = function (int $n, int $shopId, Carbon $date, string $name, array $terms) use ($patron, $recordPurchase, $model, $supplier): CreditPlan {
            Carbon::setTestNow($date);
            $this->actAs($patron);
            $imei = (string) (352099500000000 + $n);
            $recordPurchase->handle($patron, [
                'shop_id' => $shopId, 'supplier_id' => $supplier, 'invoice_number' => 'F-CR'.$n,
                'purchased_on' => now()->toDateString(), 'idempotency_key' => (string) Str::uuid(), 'accessories' => [],
                'devices' => [['phone_model_id' => $model, 'imei' => $imei, 'condition' => 'neuf', 'acquisition_cost' => 100000,
                    'sale_price' => 150000, 'storage' => '128 Go', 'color' => 'Bleu']],
                'settlement' => ['mode' => 'entier', 'source' => 'banque', 'reference' => 'VIR-CR'.$n],
            ]);
            $customer = Customer::create(['name' => $name, 'phone' => '050505051'.$n, 'address' => 'Quartier Dioulakro', 'origin_shop_id' => $shopId]);
            CustomerIdentity::create(['shop_id' => $shopId, 'customer_id' => $customer->id, 'type' => 'cni', 'number' => 'CI00000000'.$n,
                'issued_on' => now()->subYears(2)->toDateString(), 'expires_on' => now()->addYears(8)->toDateString(),
                'photo_path' => $this->demoPhoto("boutiques/{$shopId}/identites/demo-{$n}.png"), 'user_id' => $patron->id]);

            $seller = User::where('shop_id', $shopId)->whereHas('roles', fn ($q) => $q->where('name', 'vendeur'))->firstOrFail();
            $this->actAs($seller);

            return app(RecordCredit::class)->handle($seller, $terms + [
                'shop_id' => $shopId, 'idempotency_key' => (string) Str::uuid(), 'customer_id' => $customer->id, 'imei' => $imei,
                'warranty_days' => 90, 'discount' => 0, 'accessories' => [], 'deposit' => 60000, 'rhythm' => 'mensuel', 'installment_amount' => 30000,
                'reference_name' => 'Kouamé Adjoua', 'reference_phone' => '0505050520', 'reference_link' => 'Sœur',
            ]);
        };
        $sign = fn (CreditPlan $plan) => app(SignCredit::class)->handle(Auth::user(), $plan, [['method' => 'especes', 'amount' => $plan->deposit]],
            [$this->demoPhoto("boutiques/{$plan->shop_id}/contrats/demo-{$plan->id}.png")]);
        $pay = function (CreditPlan $plan, Carbon $date, int $amount): void {
            Carbon::setTestNow($date);
            app(RecordCreditPayment::class)->handle(Auth::user(), $plan, $amount, [['method' => 'especes', 'amount' => $amount]], (string) Str::uuid());
        };

        $settled = $sign($prepare(1, $shopIds[1], $today->copy()->subDays(65), 'Yao Estelle', []));
        $pay($settled, $today->copy()->subDays(50), 90000);

        $sign($prepare(2, $shopIds[1], $today->copy()->subDays(45), 'Bamba Issouf', []));

        $weekly = $sign($prepare(3, $shopIds[1], $today->copy()->subDays(17), 'N\'Guessan Paul', ['rhythm' => 'hebdomadaire', 'installment_amount' => 10000]));
        $pay($weekly, $today->copy()->subDays(10), 10000);
        $pay($weekly, $today->copy()->subDays(3), 10000);

        $prepare(4, $shopIds[0], $today, 'Coulibaly Salimata', []);
    }

    /** Image vide à la place d'une vraie photo ; rien n'est écrit pendant les tests. */
    private function demoPhoto(string $path): string
    {
        if (! app()->runningUnitTests()) {
            Storage::disk('local')->put($path, base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg=='));
        }

        return $path;
    }

    /**
     * Catalogue et un arrivage par boutique, enregistrés par le patron. Le gérant d'Abengourou reçoit les droits d'acheter et de payer les fournisseurs.
     *
     * @param  list<int>  $shopIds
     */
    private function seedStock(User $patron, RecordPurchase $recordPurchase, array $shopIds): void
    {
        $models = collect([
            ['Samsung', 'Galaxy A15', 'telephone'], ['Samsung', 'Galaxy A05', 'telephone'], ['Tecno', 'Spark 20', 'telephone'],
            ['Infinix', 'Hot 40i', 'telephone'], ['Apple', 'iPhone 11', 'telephone'], ['Samsung', 'Galaxy Tab A9', 'tablette'],
        ])->map(fn ($m) => PhoneModel::create(['brand' => $m[0], 'name' => $m[1], 'category' => $m[2]]));

        $accessories = collect([
            ['Chargeur rapide 25 W USB-C', 'Chargeur'], ['Câble USB-C 1 m', 'Câble'], ['Écouteurs filaires', 'Audio'], ['Coque silicone A15', 'Coque'],
        ])->map(fn ($a) => Accessory::create(['name' => $a[0], 'category' => $a[1]]));

        User::where('phone', '0202020201')->first()?->givePermissionTo('stock.acheter', 'fournisseurs.payer');
        $grossiste = Supplier::create(['name' => 'Grossiste Adjamé', 'payment_terms_days' => 30, 'warranty_days' => 90]);

        $this->seedHistory($patron, $recordPurchase, $shopIds, $grossiste, $models->pluck('id', 'name')->all());

        Auth::login($patron);
        $imei = 352099000000000;
        foreach ($shopIds as $n => $shopId) {
            $devices = [];
            foreach ([[0, 'neuf', 95000, 120000], [0, 'occasion', 70000, 90000], [1, 'neuf', 60000, null], [2, 'neuf', 55000, 72000], [4, 'occasion', 120000, 160000], [5, 'neuf', 85000, null]] as [$m, $condition, $cost, $price]) {
                $devices[] = ['phone_model_id' => $models[$m]->id, 'imei' => (string) $imei++, 'condition' => $condition,
                    'acquisition_cost' => $cost, 'sale_price' => $price, 'storage' => '128 Go', 'color' => 'Noir'];
            }

            $recordPurchase->handle($patron, [
                'shop_id' => $shopId, 'supplier_id' => $grossiste->id, 'invoice_number' => 'F-'.(100 + $n),
                'purchased_on' => now()->toDateString(), 'idempotency_key' => (string) Str::uuid(),
                'devices' => $devices,
                'accessories' => [
                    ['accessory_id' => $accessories[0]->id, 'quantity' => 20, 'unit_cost' => 1500, 'sale_price' => 3000],
                    ['accessory_id' => $accessories[1]->id, 'quantity' => 30, 'unit_cost' => 500, 'sale_price' => 1500],
                    ['accessory_id' => $accessories[2]->id, 'quantity' => 2, 'unit_cost' => 1000, 'sale_price' => 2500],
                ],
            ]);
        }
        Product::withoutGlobalScopes()->where('accessory_id', $accessories[2]->id)->get()->each->update(['alert_threshold' => 5]);

        $this->seedTransfersAndInventory($patron, $shopIds, $accessories[0]);
        $this->seedSales($shopIds, $accessories[0]);
        Auth::logout();
    }

    /**
     * Étape 9 : dix semaines de ventes au comptant, avant tout le reste, pour que la page Évolution ait un passé. La première
     * boutique progresse, la seconde ralentit ; trois tablettes sans prix dorment dans la seconde. Chaque arrivage est payé
     * par la banque et vendu en entier, la caisse est clôturée puis collectée : rien ne reste pour la suite des essais.
     *
     * @param  list<int>  $shopIds
     * @param  array<string, int>  $models
     */
    private function seedHistory(User $patron, RecordPurchase $recordPurchase, array $shopIds, Supplier $supplier, array $models): void
    {
        $end = Carbon::now();
        $catalog = [['Galaxy A15', 'neuf', 95000, 120000], ['Spark 20', 'neuf', 55000, 72000], ['iPhone 11', 'occasion', 115000, 150000], ['Hot 40i', 'neuf', 65000, 85000]];
        $imei = 352098000000000;
        $customer = Customer::create(['name' => 'Client de passage', 'phone' => '0505050599', 'origin_shop_id' => $shopIds[0]]);

        foreach ($shopIds as $n => $shopId) {
            [$gerant, $vendeur] = array_map(fn (string $role) => User::where('shop_id', $shopId)->whereHas('roles', fn ($q) => $q->where('name', $role))->firstOrFail(), ['gerant', 'vendeur']);
            // Téléphones vendus par semaine, de la plus ancienne à la dernière.
            foreach ($n === 0 ? [2, 2, 3, 3, 3, 4, 4, 5, 5, 5] : [4, 4, 5, 4, 4, 3, 2, 2, 1, 1] as $week => $count) {
                $monday = $end->copy()->subDays(7 * (10 - $week) + 2);
                Carbon::setTestNow($monday);
                $lines = array_map(function (int $i) use (&$imei, $catalog, $models, $week) {
                    [$model, $condition, $cost, $price] = $catalog[($i + $week) % 4];

                    return ['phone_model_id' => $models[$model], 'imei' => (string) $imei++, 'condition' => $condition, 'acquisition_cost' => $cost,
                        'sale_price' => $price, 'storage' => '128 Go', 'color' => 'Noir'];
                }, range(0, $count - 1));
                $tablets = $n === 1 && $week === 0 ? array_map(function () use (&$imei, $models) {
                    return ['phone_model_id' => $models['Galaxy Tab A9'], 'imei' => (string) $imei++, 'condition' => 'neuf', 'acquisition_cost' => 85000, 'storage' => '64 Go', 'color' => 'Gris'];
                }, range(1, 3)) : [];
                $this->actAs($patron);
                $recordPurchase->handle($patron, ['shop_id' => $shopId, 'supplier_id' => $supplier->id, 'invoice_number' => 'H-'.$n.$week, 'purchased_on' => now()->toDateString(),
                    'idempotency_key' => (string) Str::uuid(), 'devices' => [...$lines, ...$tablets], 'accessories' => [],
                    'settlement' => ['mode' => 'entier', 'source' => 'banque', 'reference' => 'VIR-H'.$n.$week]]);

                $this->actAs($vendeur);
                foreach ($lines as $i => $line) {
                    Carbon::setTestNow($monday->copy()->addDays($i)->setTime(11 + $i, 15));
                    app(RecordSale::class)->handle($vendeur, ['shop_id' => $shopId, 'idempotency_key' => (string) Str::uuid(), 'customer_id' => $customer->id, 'warranty_days' => 30,
                        'discount' => 0, 'imeis' => [$line['imei']], 'accessories' => [], 'payments' => [['method' => 'especes', 'amount' => $line['sale_price']]]]);
                }

                Carbon::setTestNow($monday->copy()->addDays(5)->setTime(18, 0));
                $this->actAs($patron);
                app(RecordExpense::class)->handle($patron, $shopId, CashPlace::Tiroir, CashBucket::Especes, 12000 + 1000 * $week, 'Transport et internet', null, (string) Str::uuid());
                if ($week % 3 === 0) {
                    $this->closeCash($vendeur, $gerant, $shopId);
                    $this->actAs($patron);
                    app(CollectSafe::class)->handle($patron, $shopId, Cash::balances($shopId, CashPlace::Coffre), null, (string) Str::uuid());
                }
            }
        }
        Carbon::setTestNow($end);
    }

    /**
     * Un transfert reçu, un inventaire validé avec un écart (dans la 2e boutique), puis un transfert
     * toujours en route depuis 30 heures, donc en alerte.
     *
     * @param  list<int>  $shopIds
     */
    private function seedTransfersAndInventory(User $patron, array $shopIds, Accessory $chargeur): void
    {
        [$from, $to] = $shopIds;
        $sendable = fn () => Device::withoutGlobalScopes()->where('shop_id', $from)->where('status', DeviceStatus::EnStock)
            ->whereNotNull('sale_price')->orderBy('id');

        $received = app(SendTransfer::class)->handle($patron, [
            'from_shop_id' => $from, 'to_shop_id' => $to, 'idempotency_key' => (string) Str::uuid(),
            'note' => 'Par le car du matin', 'imeis' => [$sendable()->value('imei')], 'accessories' => [],
        ]);
        app(ReceiveTransfer::class)->handle($patron, $received, []);

        $inventory = app(OpenInventory::class)->handle($patron, $to);
        foreach (Device::withoutGlobalScopes()->where('shop_id', $to)->whereIn('status', ReviewInventory::EXPECTED)->pluck('imei') as $imei) {
            app(RecordInventoryScan::class)->handle($inventory, $imei);
        }
        foreach (Product::withoutGlobalScopes()->where('shop_id', $to)->get() as $product) {
            $broken = $product->accessory_id === $chargeur->id;
            app(RecordInventoryCount::class)->handle($inventory, $product->accessory_id, $product->quantity - ($broken ? 1 : 0), $broken ? 'Casse' : null);
        }
        app(ValidateInventory::class)->handle($patron, $inventory);

        $late = app(SendTransfer::class)->handle($patron, [
            'from_shop_id' => $from, 'to_shop_id' => $to, 'idempotency_key' => (string) Str::uuid(),
            'note' => null, 'imeis' => [$sendable()->value('imei')], 'accessories' => [],
        ]);
        $late->update(['sent_at' => now()->subHours(30)]);
    }

    /**
     * Clients et ventes, toujours par les actions, au nom du vendeur de la boutique : une vente payée en deux parts
     * dans chaque boutique, une vente en attente de validation (remise au-dessus du plafond) dans la première,
     * une vente payée puis annulée par le patron dans la seconde.
     *
     * @param  list<int>  $shopIds
     */
    private function seedSales(array $shopIds, Accessory $chargeur): void
    {
        foreach ($shopIds as $n => $shopId) {
            $seller = User::where('shop_id', $shopId)->where('phone', $n === 0 ? '0202020202' : '0303030302')->firstOrFail();
            $customers = [
                Customer::create(['name' => $n === 0 ? 'Kouassi Aya' : 'Traoré Moussa', 'phone' => $n === 0 ? '0505050501' : '0505050503', 'origin_shop_id' => $shopId]),
                Customer::create(['name' => $n === 0 ? 'Koffi Yao' : 'Konaté Awa', 'phone' => $n === 0 ? '0505050502' : '0505050504', 'origin_shop_id' => $shopId]),
            ];
            $chargeurId = Product::withoutGlobalScopes()->where('shop_id', $shopId)->where('accessory_id', $chargeur->id)->value('id');

            $this->actAs($seller);
            $sell = function (Customer $customer, int $discount, bool $payNow) use ($seller, $shopId, $chargeurId) {
                $device = Device::withoutGlobalScopes()->where('shop_id', $shopId)->where('status', DeviceStatus::EnStock)
                    ->whereNotNull('sale_price')->orderBy('id')->firstOrFail();
                $total = $device->sale_price + 2 * 3000 - $discount;
                $payments = $payNow ? [
                    ['method' => 'especes', 'amount' => intdiv($total, 2)],
                    ['method' => 'mobile_money', 'network' => 'wave', 'reference' => 'DEMO'.$device->id, 'amount' => $total - intdiv($total, 2)],
                ] : [];

                return app(RecordSale::class)->handle($seller, [
                    'shop_id' => $shopId, 'idempotency_key' => (string) Str::uuid(), 'customer_id' => $customer->id,
                    'warranty_days' => 90, 'discount' => $discount, 'imeis' => [$device->imei],
                    'accessories' => [['product_id' => $chargeurId, 'quantity' => 2]], 'payments' => $payments,
                ]);
            };

            // Remise de 3 000 FCFA, sous le plafond de 5 % : encaissée tout de suite, en deux parts.
            $sell($customers[0], 3000, true);

            if ($n === 0) {
                // Remise de 40 000 FCFA, au-dessus du plafond : en attente de validation, appareil réservé.
                $sell($customers[1], 40000, false);
            } else {
                $cancelled = $sell($customers[1], 0, true);
                $this->actAs(User::where('phone', '0101010101')->firstOrFail());
                app(CancelSale::class)->handle(Auth::user(), $cancelled, 'Client revenu sur sa décision');
            }
        }
    }

    /**
     * Étape 6, dans la première boutique, par les actions : une facture payée comptant hors caisse chez un troisième
     * fournisseur ; une facture à crédit vieille de 45 jours, donc en retard, réduite par l'avoir d'un appareil renvoyé ; un retour
     * en cours (un appareil et trois chargeurs). La facture payée en partie depuis la caisse vient de seedCashAndAfterSales.
     */
    private function seedSuppliers(User $patron, RecordPurchase $recordPurchase, int $shopId): void
    {
        $grossiste = Supplier::where('name', 'Grossiste Adjamé')->firstOrFail();
        $models = PhoneModel::pluck('id', 'name');
        $purchase = fn (array $data) => $recordPurchase->handle($patron, $data + [
            'shop_id' => $shopId, 'purchased_on' => now()->toDateString(), 'idempotency_key' => (string) Str::uuid(),
            'devices' => [], 'accessories' => [],
        ]);

        $this->actAs($patron);
        $purchase([
            'supplier_id' => Supplier::create(['name' => 'Fournisseur Essai Accessoires', 'payment_terms_days' => 0, 'warranty_days' => 0])->id,
            'invoice_number' => 'EA-01',
            'accessories' => [['accessory_id' => Accessory::where('name', 'Coque silicone A15')->value('id'), 'quantity' => 20, 'unit_cost' => 500, 'sale_price' => 1500]],
            'settlement' => ['mode' => 'entier', 'source' => 'hors_caisse', 'bucket' => 'especes'],
        ]);

        // Délai de 30 jours : la date limite est déjà passée.
        $devices = [];
        foreach ([['Galaxy A05', 60000, 80000], ['Hot 40i', 65000, 85000], ['Spark 20', 55000, 72000]] as $n => [$model, $cost, $price]) {
            $devices[] = ['phone_model_id' => $models[$model], 'imei' => (string) (352099200000000 + $n), 'condition' => 'occasion',
                'acquisition_cost' => $cost, 'sale_price' => $price, 'storage' => '128 Go', 'color' => 'Vert'];
        }
        $purchase(['supplier_id' => $grossiste->id, 'invoice_number' => 'F-087', 'purchased_on' => now()->subDays(45)->toDateString(), 'devices' => $devices]);

        $gerant = User::where('phone', '0202020201')->firstOrFail();
        $this->actAs($gerant);
        $send = fn (string $reason, string $imei, array $accessories = []) => app(SendSupplierReturn::class)->handle($gerant, [
            'shop_id' => $shopId, 'supplier_id' => $grossiste->id, 'reason' => $reason,
            'idempotency_key' => (string) Str::uuid(), 'imeis' => [$imei], 'accessories' => $accessories,
        ]);

        $closed = $send('Écran défectueux', $devices[0]['imei']);
        app(AnswerSupplierReturnLine::class)->handle($gerant, $closed->lines()->sole(), SupplierReturnOutcome::Avoir, ['idempotency_key' => (string) Str::uuid()]);

        $send('Ne chargent plus', $devices[1]['imei'], [[
            'purchase_id' => Purchase::where('invoice_number', 'F-100')->value('id'),
            'product_id' => Product::whereRelation('accessory', 'name', 'Chargeur rapide 25 W USB-C')->value('id'),
            'quantity' => 3,
        ]]);
    }

    /**
     * Étape 7, dans la première boutique, avant-hier donc avant la première clôture, par les actions : déductions réglées
     * par le patron, un troc payé en espèces (ancien téléphone encore à réparer), un troc payé en deux moyens dont l'ancien
     * téléphone est réparé depuis le tiroir puis mis en vente, un troc au-dessus du plafond qui attend la validation.
     */
    private function seedTradeIns(User $patron, RecordPurchase $recordPurchase, int $shopId): void
    {
        $vendeur = User::where('phone', '0202020202')->firstOrFail();
        $models = PhoneModel::pluck('id', 'name');

        $this->actAs($patron);
        DeductionRule::setMany([
            'fissures' => ['leger' => 5000, 'grave' => 20000], 'tactile' => ['leger' => 5000, 'grave' => 25000],
            'sante_batterie' => ['leger' => 4000, 'grave' => 12000], 'port_charge' => ['leger' => 3000, 'grave' => 8000],
            'dos_bords' => ['leger' => 2000, 'grave' => 8000], 'cameras' => ['leger' => 5000, 'grave' => 15000],
            'chargeur' => ['leger' => 1000, 'grave' => 3000],
        ]);

        $devices = [];
        foreach (range(0, 2) as $n) {
            $devices[] = ['phone_model_id' => $models['iPhone 11'], 'imei' => (string) (352099300000000 + $n), 'condition' => 'occasion',
                'acquisition_cost' => 110000, 'sale_price' => 150000, 'storage' => '64 Go', 'color' => 'Blanc'];
        }
        $recordPurchase->handle($patron, [
            'shop_id' => $shopId, 'supplier_id' => Supplier::where('name', 'Fournisseur Essai Accessoires')->value('id'),
            'invoice_number' => 'EA-02', 'purchased_on' => now()->toDateString(), 'idempotency_key' => (string) Str::uuid(),
            'devices' => $devices, 'accessories' => [],
            'settlement' => ['mode' => 'entier', 'source' => 'banque', 'reference' => 'VIR-0001'],
        ]);

        $trade = function (int $n, string $model, string $customer, int $start, array $defects, int $suggested, int $final, array $payments) use ($vendeur, $shopId, $devices, $models) {
            $this->actAs($vendeur);

            return app(RecordTradeIn::class)->handle($vendeur, [
                'shop_id' => $shopId, 'idempotency_key' => (string) Str::uuid(), 'imei' => $devices[$n]['imei'],
                'customer_id' => Customer::where('phone', $customer)->value('id'), 'warranty_days' => 90,
                'trade' => [
                    'phone_model_id' => $models[$model], 'imei' => (string) (352099400000000 + $n), 'storage' => '64 Go', 'color' => 'Noir',
                    'starting_value' => $start, 'declared' => true, 'suggested_price' => $suggested, 'final_price' => $final,
                    'answers' => $defects + array_fill_keys(array_keys(TradeInForm::points()), 'correct') + array_fill_keys(array_keys(TradeInForm::BLOCKING), 'oui'),
                ],
                'payments' => $payments,
            ]);
        };

        $trade(0, 'Galaxy A15', '0505050501', 70000, ['fissures' => 'grave', 'chargeur' => 'grave'], 47000, 47000, [['method' => 'especes', 'amount' => 103000]]);
        $trade(1, 'Spark 20', '0505050502', 45000, ['port_charge' => 'grave'], 37000, 38000, [
            ['method' => 'especes', 'amount' => 60000],
            ['method' => 'mobile_money', 'network' => 'orange', 'reference' => 'DEMO-T1', 'amount' => 52000],
        ]);
        // 60 000 F demandés pour 50 000 F suggérés : au-dessus du plafond.
        $trade(2, 'Hot 40i', '0505050502', 55000, ['cameras' => 'leger'], 50000, 60000, []);

        $this->actAs($patron);
        $repaired = Device::withoutGlobalScopes()->where('imei', '352099400000001')->firstOrFail();
        app(FinishDeviceRepair::class)->handle($patron, $repaired, 5000, CashPlace::Tiroir, CashBucket::Especes, null, 'Port de charge changé', (string) Str::uuid());
        app(SetDevicePrice::class)->handle($patron, $repaired->fresh(), 58000, false);
    }

    /**
     * Étape 5, dans la première boutique, toujours par les actions. Avant-hier : un arrivage (enregistré par le patron),
     * trois téléphones vendus avec 90 jours de garantie, puis la caisse comptée, vérifiée et clôturée (le coffre est
     * alimenté). Hier : l'arrivage payé en partie depuis le coffre, une dépense récurrente approuvée par le
     * gérant (l'autre reste à approuver par le patron), un SAV par décision (remboursement, échange avec complément,
     * réparation), puis la caisse comptée par le vendeur, à vérifier par le gérant.
     */
    private function seedCashAndAfterSales(User $patron, RecordPurchase $recordPurchase, int $shopId): void
    {
        $gerant = User::where('phone', '0202020201')->firstOrFail();
        $vendeur = User::where('phone', '0202020202')->firstOrFail();
        $customer = Customer::where('phone', '0505050502')->firstOrFail();
        $models = PhoneModel::pluck('id', 'name');

        $this->actAs($patron);
        $lines = [];
        foreach ([['Galaxy A15', 'neuf', 95000, 120000], ['Spark 20', 'neuf', 55000, 72000], ['Hot 40i', 'neuf', 65000, 85000],
            ['Hot 40i', 'neuf', 65000, 85000], ['iPhone 11', 'occasion', 120000, 160000]] as $n => [$model, $condition, $cost, $price]) {
            $lines[] = ['phone_model_id' => $models[$model], 'imei' => (string) (352099100000000 + $n), 'condition' => $condition,
                'acquisition_cost' => $cost, 'sale_price' => $price, 'storage' => '128 Go', 'color' => 'Bleu'];
        }
        $kone = Supplier::create(['name' => 'Ets Koné Téléphonie', 'payment_terms_days' => 15, 'warranty_days' => 0]);
        $purchase = $recordPurchase->handle($patron, [
            'shop_id' => $shopId, 'supplier_id' => $kone->id, 'invoice_number' => 'KT-2041',
            'purchased_on' => now()->toDateString(), 'idempotency_key' => (string) Str::uuid(),
            'devices' => $lines, 'accessories' => [],
        ]);
        // Réparé, échangé, remboursé, remplaçant (le 5e reste en stock).
        [$repaired, $exchanged, $refunded, $replacement] = array_map(
            fn (array $line) => Device::withoutGlobalScopes()->where('imei', $line['imei'])->firstOrFail(),
            array_slice($lines, 0, 4),
        );

        $this->actAs($vendeur);
        $sell = fn (array $devices, array $payments) => app(RecordSale::class)->handle($vendeur, [
            'shop_id' => $shopId, 'idempotency_key' => (string) Str::uuid(), 'customer_id' => $customer->id,
            'warranty_days' => 90, 'discount' => 0, 'imeis' => array_map(fn (Device $d) => $d->imei, $devices),
            'accessories' => [], 'payments' => $payments,
        ]);
        $sell([$repaired, $exchanged], [['method' => 'especes', 'amount' => 192000]]);
        $sell([$refunded], [['method' => 'mobile_money', 'network' => 'wave', 'reference' => 'DEMO-W1', 'amount' => 85000]]);

        Carbon::setTestNow(now()->setTime(19, 0));
        $this->closeCash($vendeur, $gerant, $shopId);

        Carbon::setTestNow(now()->addDay()->setTime(9, 0));
        $this->actAs($gerant);
        app(RecordSupplierPayment::class)->handle(
            $gerant, $kone, $shopId, SupplierPaymentSource::Caisse, CashPlace::Coffre, CashBucket::Especes,
            150000, null, null, null, $purchase, (string) Str::uuid(),
        );

        $electricity = RecurringExpense::create(['shop_id' => $shopId, 'label' => 'Électricité', 'planned_amount' => 15000,
            'rhythm' => ExpenseRhythm::Mensuel, 'next_due_on' => now()->subDay()->toDateString(), 'approvable_by_manager' => true]);
        RecurringExpense::create(['shop_id' => $shopId, 'label' => 'Loyer', 'planned_amount' => 100000,
            'rhythm' => ExpenseRhythm::Mensuel, 'next_due_on' => now()->toDateString(), 'approvable_by_manager' => false]);
        app(ApproveRecurringExpense::class)->handle($gerant, $electricity, CashPlace::Coffre, CashBucket::Especes, 15000, null, $electricity->next_due_on->toDateString());

        $open = function (Device $device, string $reason) use ($vendeur, $gerant) {
            $this->actAs($vendeur);
            $afterSale = app(OpenAfterSale::class)->handle($vendeur, $device->fresh(), $reason, (string) Str::uuid());
            $this->actAs($gerant);

            return $afterSale;
        };

        // Remboursement par Wave depuis le coffre (le client avait payé par Wave).
        app(RefundAfterSale::class)->handle($gerant, $open($refunded, 'Ne s\'allume plus'), CashPlace::Coffre, CashBucket::Wave, 'DEMO-RMB1');

        // Échange contre un modèle plus cher : complément de 13 000 F encaissé en espèces dans le tiroir.
        app(ExchangeDevice::class)->handle($gerant, $open($exchanged, 'Micro défectueux'), $replacement->imei,
            [['method' => 'especes', 'amount' => 13000]], (string) Str::uuid());

        // Réparation payée depuis le tiroir.
        $repair = app(StartRepair::class)->handle($gerant, $open($repaired, 'Connecteur de charge'), 'Connecteur à changer');
        app(FinishRepair::class)->handle($gerant, $repair, 10000, CashPlace::Tiroir, CashBucket::Especes, null);

        // Caisse de la journée comptée par le vendeur (3 000 F en espèces), à vérifier par le gérant.
        Carbon::setTestNow(now()->setTime(18, 0));
        $this->actAs($vendeur);
        app(CountCash::class)->handle($vendeur, $shopId, ['especes' => 3000]);
    }

    /** Comptage = calculé par le vendeur, vérification par le gérant, clôture par le vendeur. */
    private function closeCash(User $vendeur, User $gerant, int $shopId): void
    {
        $this->actAs($vendeur);
        $closing = app(CountCash::class)->handle($vendeur, $shopId, Cash::balances($shopId, CashPlace::Tiroir));
        $this->actAs($gerant);
        $closing = app(ReviewCashCount::class)->handle($gerant, $closing, true);
        $this->actAs($vendeur);
        app(CloseCash::class)->handle($vendeur, $closing);
    }

    /** Se connecte au nom de l'utilisateur et remet à zéro le contexte de boutique mis en cache. */
    private function actAs(User $user): void
    {
        Auth::login($user);
        app()->forgetScopedInstances();
    }
}
