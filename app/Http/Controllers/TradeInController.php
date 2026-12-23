<?php

namespace App\Http\Controllers;

use App\Actions\TradeIns\RecordTradeIn;
use App\Enums\InventoryStatus;
use App\Enums\SaleStatus;
use App\Exceptions\StockRuleViolation;
use App\Http\Controllers\Concerns\AnnouncesReplay;
use App\Http\Requests\TradeInRequest;
use App\Models\DeductionRule;
use App\Models\Inventory;
use App\Models\PhoneModel;
use App\Support\Settings;
use App\Support\ShopContext;
use App\Support\TradeInForm;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

/** Nouveau troc, en quatre étapes. La suite (validation, encaissement, annulation) se fait sur la fiche de la vente. */
class TradeInController extends Controller
{
    use AnnouncesReplay;

    public function create(Request $request, ShopContext $context, Settings $settings): View
    {
        $user = $request->user();
        $shopId = $context->shopId();

        return view('trade-ins.create', [
            'needsShop' => $shopId === null,
            'inventoryOpen' => $shopId !== null && Inventory::where('shop_id', $shopId)->where('status', InventoryStatus::Ouvert)->exists(),
            'config' => $shopId === null ? [] : [
                'shopId' => $shopId,
                'idempotencyKey' => (string) Str::uuid(),
                'capPct' => (int) $settings->get('remise_plafond_pct'),
                'canExceed' => $user->can('remises.accorder'),
                'canValidate' => $user->can('remises.valider'),
                'amounts' => DeductionRule::amounts(),
                'points' => collect(TradeInForm::points())->map(fn (string $label, string $point) => ['label' => $label, 'answers' => TradeInForm::answers($point)]),
                'blocking' => collect(TradeInForm::BLOCKING)->map(fn (array $texts) => $texts[1]),
                // Archivés compris : un modèle que la boutique ne vend plus revient en troc.
                'models' => PhoneModel::whereIn('category', ['telephone', 'tablette'])->orderBy('brand')->orderBy('name')->get()
                    ->map(fn (PhoneModel $model) => ['id' => $model->id, 'label' => $model->label()]),
                'modelStoreUrl' => route('modeles.store'),
                'lookupUrl' => route('ventes.lookup'),
                'customerSearchUrl' => route('clients.search'),
                'customerStoreUrl' => route('clients.store'),
                'csrf' => csrf_token(),
                'errors' => (object) ($request->session()->get('errors')?->getBag('default')->toArray() ?? []),
            ],
        ]);
    }

    public function store(TradeInRequest $request, ShopContext $context, RecordTradeIn $action): RedirectResponse
    {
        $shopId = $context->shopId();
        if ($shopId === null) {
            throw ValidationException::withMessages(['shop' => 'Choisissez la boutique où se fait le troc.']);
        }

        try {
            $sale = $action->handle($request->user(), ['shop_id' => $shopId] + $request->validated());
        } catch (StockRuleViolation $e) {
            throw ValidationException::withMessages($e->errors);
        }

        $kind = $sale->isTradeIn() ? 'troc' : 'vente';

        // `trade_saved_shop` vide le brouillon du navigateur, au rejeu aussi : gardé, il ferait saisir le troc deux fois.
        return $this->announceOnce(
            $sale, $sale->shop_id, route('ventes.show', $sale), route('ventes.index'),
            $sale->status === SaleStatus::Payee ? "Troc enregistré : l'ancien téléphone est entré en stock « à réparer »." : 'Troc envoyé pour validation : le client garde son téléphone en attendant.',
            $sale->number !== null ? "{$kind} {$sale->number} enregistré".($kind === 'vente' ? 'e' : '') : "{$kind} en attente n° {$sale->id} envoyé".($kind === 'vente' ? 'e' : '').' pour validation',
        )->with('trade_saved_shop', $sale->shop_id);
    }
}
