<?php

namespace App\Providers;

use App\Listeners\LogAuthEvents;
use App\Models\AfterSale;
use App\Models\CashClosing;
use App\Models\CashCollection;
use App\Models\CashMovement;
use App\Models\CreditPayment;
use App\Models\CreditPlan;
use App\Models\Customer;
use App\Models\CustomerIdentity;
use App\Models\Device;
use App\Models\DeviceRepair;
use App\Models\Inventory;
use App\Models\Payment;
use App\Models\Product;
use App\Models\Purchase;
use App\Models\RecurringExpense;
use App\Models\Sale;
use App\Models\StockTransfer;
use App\Models\Supplier;
use App\Models\SupplierLedgerEntry;
use App\Models\SupplierPayment;
use App\Models\SupplierReturn;
use App\Models\TradeIn;
use App\Models\User;
use App\Support\ShopContext;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        // Une instance par requête (et par tâche de file d'attente) : runAs() et le cache du contexte en dépendent.
        $this->app->scoped(ShopContext::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // Noms courts et stables pour les liens polymorphes (historique de stock, journal).
        Relation::morphMap([
            'customer' => Customer::class,
            'device' => Device::class,
            'product' => Product::class,
            'purchase' => Purchase::class,
            'transfer' => StockTransfer::class,
            'inventory' => Inventory::class,
            'sale' => Sale::class,
            'payment' => Payment::class,
            'cash_movement' => CashMovement::class,
            'cash_closing' => CashClosing::class,
            'cash_collection' => CashCollection::class,
            'recurring_expense' => RecurringExpense::class,
            'after_sale' => AfterSale::class,
            'supplier' => Supplier::class,
            'supplier_payment' => SupplierPayment::class,
            'supplier_ledger_entry' => SupplierLedgerEntry::class,
            'supplier_return' => SupplierReturn::class,
            'trade_in' => TradeIn::class,
            'device_repair' => DeviceRepair::class,
            'credit_plan' => CreditPlan::class,
            'credit_payment' => CreditPayment::class,
            'customer_identity' => CustomerIdentity::class,
        ]);

        // Le patron a tous les droits, quelles que soient ses cases.
        Gate::before(fn (User $user) => $user->isPatron() ? true : null);

        Route::resourceVerbs(['create' => 'creer', 'edit' => 'modifier']);

        Event::subscribe(LogAuthEvents::class);

        // Seuls les caractères utilisés entrent dans les PDF : un reçu pèse 55 Ko au lieu de 900.
        config(['dompdf.options.enable_font_subsetting' => true]);

        if ($this->app->isProduction()) {
            URL::forceScheme('https');
        }
    }
}
