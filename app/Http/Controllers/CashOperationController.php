<?php

namespace App\Http\Controllers;

use App\Actions\Cash\AdjustCash;
use App\Actions\Cash\CollectSafe;
use App\Actions\Cash\MoveSafeToDrawer;
use App\Actions\Cash\RecordExpense;
use App\Enums\CashBucket;
use App\Enums\CashPlace;
use App\Exceptions\StockRuleViolation;
use App\Http\Requests\CashAmountsRequest;
use App\Support\Cash;
use App\Support\ShopContext;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

/** Saisies manuelles de caisse : dépense libre, passage coffre → tiroir, collecte du coffre, ajustement. */
class CashOperationController extends Controller
{
    public function expenseForm(Request $request, ShopContext $context): View
    {
        $shopId = $context->shopId();
        abort_unless($shopId === null ? $request->user()->can('caisse.sortie') : RecordExpense::allowed($request->user(), $shopId), 403);

        return view('cash.expense', [
            'needsShop' => $shopId === null,
            'places' => $shopId === null ? [] : array_values(array_filter(
                CashPlace::cases(), fn (CashPlace $place) => RecordExpense::allowed($request->user(), $shopId, $place),
            )),
        ]);
    }

    public function expense(Request $request, ShopContext $context, RecordExpense $action): RedirectResponse
    {
        $shopId = $this->requireShop($context);
        $user = $request->user();
        abort_unless(RecordExpense::allowed($user, $shopId), 403);

        $data = $request->validate($this->entryRules() + [
            'place' => ['required', Rule::enum(CashPlace::class)],
            'amount' => ['required', 'integer', 'min:1'],
            'reason' => ['nullable', 'string', 'max:255'],
        ], [], $this->attributes());

        $place = CashPlace::from($data['place']);
        if (! RecordExpense::allowed($user, $shopId, $place)) {
            throw ValidationException::withMessages(['place' => "Vous n'avez pas le droit de sortir de l'argent du coffre."]);
        }

        $this->run(fn () => $action->handle($user, $shopId, $place, CashBucket::from($data['bucket']), $data['amount'], $data['reason'] ?? null, $data['reference'] ?? null, $data['idempotency_key']));

        return redirect()->route('caisse.index')->with('status', 'Dépense enregistrée.');
    }

    public function safeMoveForm(Request $request, ShopContext $context): View
    {
        $shopId = $context->shopId();
        abort_unless($shopId === null ? $request->user()->can('caisse.coffre') : MoveSafeToDrawer::allowed($request->user(), $shopId), 403);

        return view('cash.safe-move', [
            'needsShop' => $shopId === null,
            'safe' => $shopId === null ? [] : Cash::balances($shopId, CashPlace::Coffre),
        ]);
    }

    public function safeMove(Request $request, ShopContext $context, MoveSafeToDrawer $action): RedirectResponse
    {
        $shopId = $this->requireShop($context);
        abort_unless(MoveSafeToDrawer::allowed($request->user(), $shopId), 403);

        $data = $request->validate($this->entryRules() + [
            'amount' => ['required', 'integer', 'min:1'],
            'reason' => ['nullable', 'string', 'max:255'],
        ], [], $this->attributes());

        $this->run(fn () => $action->handle($request->user(), $shopId, CashBucket::from($data['bucket']), $data['amount'], $data['reason'] ?? null, $data['reference'] ?? null, $data['idempotency_key']));

        return redirect()->route('caisse.index')->with('status', 'Argent passé du coffre au tiroir.');
    }

    public function collectForm(Request $request, ShopContext $context): View
    {
        $shopId = $context->shopId();
        abort_unless($shopId === null ? $request->user()->can('caisse.collecter') : CollectSafe::allowed($request->user(), $shopId), 403);

        $safe = $shopId === null ? [] : Cash::balances($shopId, CashPlace::Coffre);

        return view('cash.collect', [
            'needsShop' => $shopId === null,
            'safe' => $safe,
            'buckets' => array_values(array_filter(CashBucket::cases(), fn (CashBucket $b) => $b === CashBucket::Especes || ($safe[$b->value] ?? 0) !== 0)),
        ]);
    }

    public function collect(CashAmountsRequest $request, ShopContext $context, CollectSafe $action): RedirectResponse
    {
        $shopId = $this->requireShop($context);
        abort_unless(CollectSafe::allowed($request->user(), $shopId), 403);

        $this->run(fn () => $action->handle($request->user(), $shopId, $request->amounts(), $request->validated()['note'] ?? null, $request->validated()['idempotency_key']));

        return redirect()->route('caisse.index')->with('status', 'Collecte enregistrée : le coffre est vidé.');
    }

    public function adjustForm(Request $request, ShopContext $context): View
    {
        $shopId = $context->shopId();
        abort_unless($shopId === null ? $request->user()->can('caisse.ajuster') : AdjustCash::allowed($request->user(), $shopId), 403);

        return view('cash.adjust', ['needsShop' => $shopId === null]);
    }

    public function adjust(Request $request, ShopContext $context, AdjustCash $action): RedirectResponse
    {
        $shopId = $this->requireShop($context);
        abort_unless(AdjustCash::allowed($request->user(), $shopId), 403);

        $data = $request->validate([
            'place' => ['required', Rule::enum(CashPlace::class)],
            'bucket' => ['required', Rule::enum(CashBucket::class)],
            'amount' => ['required', 'integer', 'not_in:0'],
            'reason' => ['nullable', 'string', 'max:255'],
            'idempotency_key' => ['required', 'uuid'],
        ], [], $this->attributes());

        $this->run(fn () => $action->handle($request->user(), $shopId, CashPlace::from($data['place']), CashBucket::from($data['bucket']), $data['amount'], $data['reason'] ?? null, $data['idempotency_key']));

        return redirect()->route('caisse.index')->with('status', 'Ajustement enregistré.');
    }

    /** @return array<string, list<mixed>> */
    private function entryRules(): array
    {
        return [
            'bucket' => ['required', Rule::enum(CashBucket::class)],
            'reference' => ['nullable', 'string', 'max:100'],
            'idempotency_key' => ['required', 'uuid'],
        ];
    }

    /** @return array<string, string> */
    private function attributes(): array
    {
        return ['place' => 'lieu', 'bucket' => 'moyen', 'amount' => 'montant', 'reason' => 'motif', 'reference' => 'référence'];
    }

    private function run(callable $fn): void
    {
        try {
            $fn();
        } catch (StockRuleViolation $e) {
            throw ValidationException::withMessages($e->errors);
        }
    }

    private function requireShop(ShopContext $context): int
    {
        return $context->shopId() ?? throw ValidationException::withMessages(['shop' => 'Choisissez la boutique de la caisse.']);
    }
}
