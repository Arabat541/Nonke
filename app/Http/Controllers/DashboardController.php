<?php

namespace App\Http\Controllers;

use App\Actions\Cash\ApproveRecurringExpense;
use App\Enums\AfterSaleStatus;
use App\Enums\CashClosingStatus;
use App\Enums\CreditState;
use App\Enums\DeviceCondition;
use App\Enums\DeviceStatus;
use App\Enums\SaleStatus;
use App\Enums\TransferStatus;
use App\Models\AfterSale;
use App\Models\CashClosing;
use App\Models\CreditPlan;
use App\Models\Device;
use App\Models\Product;
use App\Models\RecurringExpense;
use App\Models\Sale;
use App\Models\Shop;
use App\Models\StockTransfer;
use App\Models\SupplierReturn;
use App\Models\User;
use App\Support\ShopContext;
use App\Support\SupplierAccess;
use App\Support\SupplierAccount;
use Illuminate\Http\Request;
use Illuminate\View\View;

class DashboardController extends Controller
{
    public function __invoke(Request $request, ShopContext $context): View
    {
        $user = $request->user();

        $shops = $user->isPatron() && $context->isAllShops()
            ? Shop::active()->withCount(['users as staff_count' => fn ($q) => $q->where('is_active', true)])->orderBy('city')->get()
            : collect();

        // Un compte par fournisseur : dettes seules, les avoirs restent à part.
        $accounts = SupplierAccess::seesAmounts($user) ? SupplierAccount::totalsBy('supplier_id', $context->shopId())->get() : collect();

        $today = [now()->startOfDay(), now()->endOfDay()];

        return view('dashboard', [
            'user' => $user,
            'shop' => $context->shop(),
            'shops' => $shops,
            // Compteurs de la boutique consultée (ou de toutes pour le patron en vue « toutes »).
            'stock' => [
                'devices' => Device::whereNotIn('status', [DeviceStatus::Vendu, DeviceStatus::Perdu, DeviceStatus::RetourFournisseur, DeviceStatus::Rendu, DeviceStatus::RenduClient])->count(),
                'toRepair' => $user->can('reparations.saisir_cout') ? Device::where('status', DeviceStatus::AReparer)->count() : 0,
                'below' => Product::where('alert_threshold', '>', 0)->whereColumn('quantity', '<=', 'alert_threshold')->count(),
                'newWithoutPrice' => $user->isPatron()
                    ? Device::where('condition', DeviceCondition::Neuf)->whereNull('sale_price')->whereIn('status', DeviceStatus::sellable())->count()
                    : 0,
            ],
            'sales' => $user->can('ventes.vendre') ? [
                'toValidate' => $user->can('remises.valider') ? Sale::doesntHave('creditPlan')->where('status', SaleStatus::EnAttente)->count() : 0,
                'toCollect' => Sale::doesntHave('creditPlan')->where('status', SaleStatus::AEncaisser)->count(),
                'refused' => Sale::doesntHave('creditPlan')->where('status', SaleStatus::Refusee)->count(),
                'afterSalesToDecide' => $user->can('sav.valider') ? AfterSale::where('status', AfterSaleStatus::Ouvert)->count() : 0,
                'todayCount' => Sale::where('status', SaleStatus::Payee)->whereBetween('paid_at', $today)->count(),
                'todayTotal' => (int) Sale::where('status', SaleStatus::Payee)->whereBetween('paid_at', $today)->sum('total'),
            ] : null,
            'credits' => $user->can('ventes.vendre') ? self::credits($user) : null,
            // Clôtures de caisse en attente : à vérifier (jamais son propre comptage), vérifiées à clôturer.
            'cash' => [
                'toVerify' => $user->can('caisse.verifier')
                    ? CashClosing::where('status', CashClosingStatus::Comptee)->where('counted_by', '!=', $user->id)->count() : 0,
                'toClose' => $user->can('caisse.compter_cloturer')
                    ? CashClosing::where('status', CashClosingStatus::Verifiee)->count() : 0,
                'expenses' => RecurringExpense::due()->get()->filter(fn ($e) => ApproveRecurringExpense::allowed($user, $e))->count(),
            ],
            'suppliers' => [
                'soon' => (int) $accounts->sum('soon'),
                'late' => (int) $accounts->sum('late'),
                'lateCount' => $accounts->where('late', '>', 0)->count(),
                'returnsAlert' => $user->can('fournisseurs.retourner') ? SupplierReturn::alert()->count() : 0,
            ],
            'transfers' => $user->can('transferts.valider') ? [
                'toReceive' => StockTransfer::where('status', TransferStatus::EnTransit)
                    ->when($context->shopId(), fn ($q, $id) => $q->where('to_shop_id', $id))->count(),
                'alert' => StockTransfer::alert()->count(),
                'toSettle' => $user->isPatron() ? StockTransfer::where('status', TransferStatus::ARegler)->count() : 0,
            ] : null,
        ]);
    }

    /** @return array<string, int> crédits à suivre ; ceux en préparation sont ici et pas dans les compteurs de ventes */
    private static function credits(User $user): array
    {
        $pending = CreditPlan::where('state', CreditState::EnPreparation)->with('sale')->get();
        $atRisk = CreditPlan::late()->with('installments')
            ->whereHas('installments', fn ($q) => $q->where('due_on', '<', today()->toDateString())->whereColumn('paid_amount', '<', 'amount'), '>=', CreditPlan::DEFAULT_INSTALLMENTS)->get();

        return [
            'late' => CreditPlan::late()->count(),
            'inDefault' => $atRisk->filter->isInDefault()->count(),
            'toSign' => $pending->filter->awaitsSignature()->count(),
            'toReview' => $user->can('remises.valider') ? $pending->filter->awaitsDiscount()->count() : 0,
            'toApprove' => $user->isPatron() ? $pending->filter->awaitsPatron()->count() : 0,
            'refused' => $pending->filter(fn (CreditPlan $plan) => $plan->sale->status === SaleStatus::Refusee)->count(),
        ];
    }
}
