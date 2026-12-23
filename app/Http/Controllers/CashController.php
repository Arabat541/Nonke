<?php

namespace App\Http\Controllers;

use App\Actions\Cash\AdjustCash;
use App\Actions\Cash\ApproveRecurringExpense;
use App\Actions\Cash\CloseCash;
use App\Actions\Cash\CollectSafe;
use App\Actions\Cash\CountCash;
use App\Actions\Cash\MoveSafeToDrawer;
use App\Actions\Cash\RecordExpense;
use App\Actions\Cash\ReviewCashCount;
use App\Enums\CashBucket;
use App\Enums\CashClosingStatus;
use App\Enums\CashPlace;
use App\Enums\SaleStatus;
use App\Exceptions\StockRuleViolation;
use App\Http\Requests\CashAmountsRequest;
use App\Models\CashClosing;
use App\Models\CashCollection;
use App\Models\CashMovement;
use App\Models\RecurringExpense;
use App\Models\Sale;
use App\Support\Cash;
use App\Support\ShopContext;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

/** Page caisse de la boutique consultée, clôture en trois temps (comptage, vérification, clôture) et fiches de clôture. */
class CashController extends Controller
{
    /** Droits qui donnent accès à l'écran de caisse (l'un d'eux suffit). */
    public const ACCESS = ['caisse.compter_cloturer', 'caisse.verifier', 'caisse.sortie', 'depenses.approuver'];

    /** Droits qui montrent les soldes calculés ; un compteur seul ne les voit pas (comptage à l'aveugle). */
    public const SEE_BALANCES = ['caisse.verifier', 'caisse.sortie', 'caisse.collecter'];

    public function index(Request $request, ShopContext $context): View
    {
        $user = $request->user();
        abort_unless(Gate::any(self::ACCESS), 403);

        $shopId = $context->shopId();
        if ($shopId === null) {
            return view('cash.index', ['needsShop' => true]);
        }

        $canSeeBalances = $user->canAny(self::SEE_BALANCES);
        $canSeeSafe = $canSeeBalances || $user->can('caisse.coffre');
        $open = CashClosing::open($shopId);

        return view('cash.index', [
            'needsShop' => false,
            'canSeeBalances' => $canSeeBalances,
            'canSeeSafe' => $canSeeSafe,
            'drawer' => $canSeeBalances ? Cash::balances($shopId, CashPlace::Tiroir) : null,
            'safe' => $canSeeBalances ? Cash::balances($shopId, CashPlace::Coffre) : null,
            'movements' => $this->periodLines($shopId)->with(['user', 'source'])->latest('id')
                ->paginate(25, pageName: 'page')->withQueryString(),
            'safeMovements' => $canSeeSafe
                ? CashMovement::where('shop_id', $shopId)->where('place', CashPlace::Coffre)->with(['user', 'source'])
                    ->latest('id')->paginate(25, pageName: 'coffre')->withQueryString()
                : null,
            'dueExpenses' => RecurringExpense::due()->orderBy('next_due_on')->get()
                ->filter(fn (RecurringExpense $expense) => ApproveRecurringExpense::allowed($user, $expense))->values(),
            'open' => $open,
            'closings' => CashClosing::where('shop_id', $shopId)->with(['counter', 'verifier'])->latest('id')->limit(10)->get(),
            'collections' => CashCollection::where('shop_id', $shopId)->with('user')->latest('id')->limit(10)->get(),
            'can' => [
                'count' => CountCash::allowed($user, $shopId),
                'review' => $open && ReviewCashCount::allowed($user, $open),
                'close' => $open && CloseCash::allowed($user, $open),
                'expense' => RecordExpense::allowed($user, $shopId),
                'safeMove' => MoveSafeToDrawer::allowed($user, $shopId),
                'collect' => CollectSafe::allowed($user, $shopId),
                'adjust' => AdjustCash::allowed($user, $shopId),
            ],
        ]);
    }

    public function countForm(Request $request, ShopContext $context): View|RedirectResponse
    {
        abort_unless($request->user()->can('caisse.compter_cloturer'), 403);

        $shopId = $context->shopId();
        if ($shopId === null) {
            return view('cash.count', ['needsShop' => true]);
        }

        $open = CashClosing::open($shopId);
        if ($open && $open->status !== CashClosingStatus::ARecompter) {
            return redirect()->route('caisse.closings.show', $open)->with('warning', 'Un comptage de cette caisse est déjà en cours.');
        }

        // Moyens qui ont bougé dans le tiroir depuis la dernière clôture terminée ; les espèces sont toujours demandées.
        $moved = $this->periodLines($shopId)->select('method', 'network')->distinct()->get()
            ->map(fn (CashMovement $line) => $line->bucket)->all();
        $buckets = array_values(array_filter(CashBucket::cases(), fn (CashBucket $b) => $b === CashBucket::Especes || in_array($b, $moved, true)));

        return view('cash.count', [
            'needsShop' => false,
            'buckets' => $buckets,
            'recount' => $open,
            'pendingSales' => Sale::where('shop_id', $shopId)->whereIn('status', [SaleStatus::EnAttente, SaleStatus::AEncaisser])->count(),
        ]);
    }

    public function count(CashAmountsRequest $request, ShopContext $context, CountCash $action): RedirectResponse
    {
        $shopId = $this->requireShop($context);
        abort_unless($request->user()->can('caisse.compter_cloturer'), 403);

        try {
            $closing = $action->handle($request->user(), $shopId, $request->amounts(), $request->validated()['note'] ?? null);
        } catch (AuthorizationException) {
            throw ValidationException::withMessages(['closing' => 'Un comptage de cette caisse est déjà en cours.']);
        } catch (StockRuleViolation $e) {
            throw ValidationException::withMessages($e->errors);
        }

        return redirect()->route('caisse.closings.show', $closing)->with('status', 'Comptage enregistré : il attend la vérification.');
    }

    public function show(Request $request, CashClosing $closing): View
    {
        abort_unless(Gate::any(self::ACCESS), 403);
        $closing->load(['counter', 'verifier', 'closer']);
        $user = $request->user();

        return view('cash.closing', [
            'closing' => $closing,
            'canReview' => ReviewCashCount::allowed($user, $closing),
            'canClose' => CloseCash::allowed($user, $closing),
            'canRecount' => $closing->status === CashClosingStatus::ARecompter && CountCash::allowed($user, $closing->shop_id),
        ]);
    }

    public function reviewForm(Request $request, CashClosing $closing): View
    {
        abort_unless(ReviewCashCount::allowed($request->user(), $closing), 403);
        $closing->load('counter');

        return view('cash.review', ['closing' => $closing]);
    }

    public function review(Request $request, CashClosing $closing, ReviewCashCount $action): RedirectResponse
    {
        $user = $request->user();
        // Double appui : le comptage n'est plus à vérifier, on montre la fiche plutôt qu'un refus.
        if ($closing->status !== CashClosingStatus::Comptee && $user->can('caisse.verifier')) {
            $done = in_array($closing->status, [CashClosingStatus::Verifiee, CashClosingStatus::Cloturee], true);

            return redirect()->route('caisse.closings.show', $closing)
                ->with('status', $done ? 'Ce comptage est déjà vérifié.' : "Ce comptage n'est plus à vérifier.");
        }
        abort_unless(ReviewCashCount::allowed($user, $closing), 403);
        $data = $request->validate([
            'decision' => ['required', 'in:valider,recompter'],
            'note' => ['nullable', 'string', 'max:255'],
        ]);

        $approve = $data['decision'] === 'valider';
        try {
            $action->handle($user, $closing, $approve, $data['note'] ?? null);
        } catch (StockRuleViolation $e) {
            throw ValidationException::withMessages($e->errors);
        }

        return redirect()->route('caisse.closings.show', $closing)
            ->with('status', $approve ? 'Comptage vérifié : la caisse peut être clôturée.' : 'Comptage renvoyé au recomptage.');
    }

    public function close(Request $request, CashClosing $closing, CloseCash $action): RedirectResponse
    {
        // Double appui : déjà clôturée, on la montre.
        if ($closing->status === CashClosingStatus::Cloturee) {
            return redirect()->route('caisse.closings.show', $closing)->with('status', 'Cette caisse est déjà clôturée.');
        }
        abort_unless(CloseCash::allowed($request->user(), $closing), 403);

        try {
            $action->handle($request->user(), $closing);
        } catch (StockRuleViolation $e) {
            throw ValidationException::withMessages($e->errors);
        }

        return redirect()->route('caisse.closings.show', $closing)->with('status', 'Caisse clôturée : le compté est passé au coffre.');
    }

    /**
     * Lignes du tiroir de la période : après le repère de la dernière clôture terminée, sans les lignes écrites par
     * les clôtures elles-mêmes (écarts et versements au coffre).
     */
    private function periodLines(int $shopId): Builder
    {
        return CashMovement::where('shop_id', $shopId)
            ->where('place', CashPlace::Tiroir)
            ->where('id', '>', CashClosing::lastClosedMark($shopId))
            ->where(fn (Builder $q) => $q->whereNull('source_type')->orWhere('source_type', '!=', (new CashClosing)->getMorphClass()));
    }

    private function requireShop(ShopContext $context): int
    {
        return $context->shopId() ?? throw ValidationException::withMessages(['shop' => 'Choisissez la boutique de la caisse.']);
    }
}
