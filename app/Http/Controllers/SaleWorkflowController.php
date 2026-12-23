<?php

namespace App\Http\Controllers;

use App\Actions\Sales\AbandonSale;
use App\Actions\Sales\CancelSale;
use App\Actions\Sales\ChangeDiscount;
use App\Actions\Sales\CollectSale;
use App\Actions\Sales\ReviewDiscount;
use App\Actions\TradeIns\ChangeTradeInPrice;
use App\Enums\CashPlace;
use App\Enums\SaleStatus;
use App\Exceptions\StockRuleViolation;
use App\Http\Requests\PaymentPartsRequest;
use App\Models\Sale;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/** Suites d'une vente : validation de la remise ou du prix de reprise, changement de l'un ou de l'autre, encaissement, abandon, annulation. */
class SaleWorkflowController extends Controller
{
    public function review(Request $request, Sale $sale, ReviewDiscount $action): RedirectResponse
    {
        abort_unless(ReviewDiscount::allowed($request->user(), $sale), 403);
        $data = $request->validate([
            'decision' => ['required', 'in:accepter,refuser'],
            'note' => ['nullable', 'string', 'max:500'],
        ]);

        $accept = $data['decision'] === 'accepter';
        $sale = $this->run(fn () => $action->handle($request->user(), $sale, $accept, $data['note'] ?? null));

        return $this->done($sale, match (true) {
            $sale->isTradeIn() => $accept ? 'Prix de reprise accepté : le troc peut être encaissé.' : 'Prix de reprise refusé.',
            $sale->isCredit() => $accept ? 'Remise acceptée.' : 'Remise refusée.',
            default => $accept ? 'Remise acceptée : la vente peut être encaissée.' : 'Remise refusée.',
        });
    }

    public function tradePrice(Request $request, Sale $sale, ChangeTradeInPrice $action): RedirectResponse
    {
        abort_unless(ChangeTradeInPrice::allowed($request->user(), $sale), 403);
        $data = $request->validate(['final_price' => ['required', 'integer', 'min:0', 'max:100000000']], [], ['final_price' => 'prix de reprise']);

        $sale = $this->run(fn () => $action->handle($request->user(), $sale, (int) $data['final_price']));

        return $this->done($sale, $sale->status === SaleStatus::EnAttente ? 'Prix de reprise modifié : le troc repart en validation.' : 'Prix de reprise modifié : le troc peut être encaissé.');
    }

    public function discount(Request $request, Sale $sale, ChangeDiscount $action): RedirectResponse
    {
        abort_unless(ChangeDiscount::allowed($request->user(), $sale), 403);
        $data = $request->validate(['discount' => ['required', 'integer', 'min:0']], [], ['discount' => 'remise']);

        $sale = $this->run(fn () => $action->handle($request->user(), $sale, (int) $data['discount']));

        return $this->done($sale, $sale->status === SaleStatus::EnAttente ? 'Remise modifiée : la vente repart en validation.' : 'Remise modifiée : la vente peut être encaissée.');
    }

    public function collect(PaymentPartsRequest $request, Sale $sale, CollectSale $action): RedirectResponse
    {
        // Double appui : déjà encaissée, on la montre.
        if ($sale->status === SaleStatus::Payee) {
            return $this->done($sale, 'Cette vente est déjà encaissée.');
        }
        abort_unless(CollectSale::allowed($request->user(), $sale), 403);

        $sale = $this->run(fn () => $action->handle($request->user(), $sale, $request->validated()['payments'] ?? []));

        return $this->done($sale, $sale->isTradeIn() ? "Troc encaissé : l'ancien téléphone est entré en stock « à réparer »." : 'Vente encaissée.');
    }

    public function abandon(Request $request, Sale $sale, AbandonSale $action): RedirectResponse
    {
        abort_unless(AbandonSale::allowed($request->user(), $sale), 403);

        $sale = $this->run(fn () => $action->handle($request->user(), $sale));

        return $this->done($sale, ($sale->isCredit() ? 'Crédit abandonné' : 'Vente abandonnée').' : les articles sont de retour en stock.');
    }

    public function cancel(Request $request, Sale $sale, CancelSale $action): RedirectResponse
    {
        abort_unless(CancelSale::allowed($request->user(), $sale), 403);
        $data = $request->validate([
            'reason' => ['nullable', 'string', 'max:255'],
            'place' => ['nullable', Rule::enum(CashPlace::class)],
        ], [], ['reason' => 'motif', 'place' => 'lieu']);

        $place = CashPlace::tryFrom($data['place'] ?? '') ?? CashPlace::Tiroir;
        if (! CancelSale::allowed($request->user(), $sale, $place)) {
            throw ValidationException::withMessages(['place' => "Vous n'avez pas le droit de sortir de l'argent du coffre."]);
        }

        $sale = $this->run(fn () => $action->handle($request->user(), $sale, (string) ($data['reason'] ?? ''), $place));

        return $this->done($sale, $sale->isTradeIn() ? 'Troc annulé : rendez au client son ancien téléphone et son complément.' : ($sale->isCredit() ? 'Crédit annulé : rendez au client tout ce qu\'il a versé.' : 'Vente annulée : les articles sont de retour en stock.'));
    }

    private function run(callable $fn): Sale
    {
        try {
            return $fn();
        } catch (StockRuleViolation $e) {
            throw ValidationException::withMessages($e->errors);
        }
    }

    private function done(Sale $sale, string $message): RedirectResponse
    {
        // Un crédit se suit sur sa fiche ; seule une vente payée ou annulée se lit sur la fiche vente.
        $url = $sale->isCredit() && $sale->number === null ? route('credits.show', $sale->creditPlan) : route('ventes.show', $sale);

        return redirect($url)->with('status', $message);
    }
}
