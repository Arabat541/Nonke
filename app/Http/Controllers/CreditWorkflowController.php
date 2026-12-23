<?php

namespace App\Http\Controllers;

use App\Actions\Credits\CancelCreditPayment;
use App\Actions\Credits\ChangeCreditTerms;
use App\Actions\Credits\RecordCredit;
use App\Actions\Credits\RecordCreditPayment;
use App\Actions\Credits\RecordFormalNotice;
use App\Actions\Credits\ReviewLateCustomer;
use App\Actions\Credits\SignCredit;
use App\Actions\Credits\WaivePenalty;
use App\Actions\Credits\WithdrawCredit;
use App\Enums\CashPlace;
use App\Exceptions\StockRuleViolation;
use App\Http\Controllers\Concerns\AnnouncesReplay;
use App\Http\Requests\PaymentPartsRequest;
use App\Models\CreditPayment;
use App\Models\CreditPlan;
use App\Models\Installment;
use App\Support\CreditMessages;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Throwable;

/** Suites d'un crédit : accord du patron, signature, paiements, pénalités, mise en demeure, rétractation. */
class CreditWorkflowController extends Controller
{
    use AnnouncesReplay;

    public function review(Request $request, CreditPlan $creditPlan, ReviewLateCustomer $action): RedirectResponse
    {
        abort_unless(ReviewLateCustomer::allowed($request->user(), $creditPlan), 403);
        $data = $request->validate(['decision' => ['required', 'in:accepter,refuser'], 'note' => ['nullable', 'string', 'max:500']]);
        $accept = $data['decision'] === 'accepter';

        $plan = $this->run(fn () => $action->handle($request->user(), $creditPlan, $accept, $data['note'] ?? null));

        return $this->done($plan, match (true) {
            ! $accept => 'Crédit refusé.',
            $plan->awaitsSignature() => 'Crédit accordé : le contrat peut être imprimé.',
            default => 'Crédit accordé : la remise reste à valider.',
        });
    }

    /** Contrat d'un autre jour : même numéro, échéances recomptées depuis aujourd'hui. */
    public function refresh(Request $request, CreditPlan $creditPlan, ChangeCreditTerms $action): RedirectResponse
    {
        abort_unless(ChangeCreditTerms::allowed($request->user(), $creditPlan), 403);
        $plan = $this->run(fn () => $action->refresh($request->user(), $creditPlan));

        return $this->done($plan, $plan->awaitsSignature() ? 'Contrat refait à la date du jour : imprimez-le, l\'ancien ne vaut plus.' : 'Ce crédit attend de nouveau un accord.');
    }

    public function sign(Request $request, CreditPlan $creditPlan, SignCredit $action): RedirectResponse
    {
        // Double appui : déjà signé, on le montre.
        if ($creditPlan->signed_at !== null) {
            return $this->done($creditPlan, 'Ce contrat est déjà signé.');
        }
        abort_unless(RecordCredit::allowed($request->user(), $creditPlan->shop_id), 403);
        $data = $request->validate([
            'photos' => ['required', 'array', 'max:'.SignCredit::MAX_PHOTOS],
            'photos.*' => ['file', 'mimes:jpg,jpeg,png,webp', 'max:8192'],
            ...PaymentPartsRequest::partRules(),
        ], ['photos.required' => 'Ajoutez la photo du contrat signé.'], ['photos' => 'photos du contrat', 'photos.*' => 'photo du contrat', ...PaymentPartsRequest::partAttributes()]);

        $paths = array_map(fn ($photo) => $photo->store("boutiques/{$creditPlan->shop_id}/contrats", 'local'), array_values($data['photos']));
        try {
            $plan = $this->run(fn () => $action->handle($request->user(), $creditPlan, $data['payments'] ?? [], $paths));
        } catch (Throwable $e) {
            Storage::disk('local')->delete($paths);

            throw $e;
        }
        // Photos gardées seulement si cette signature est celle qui a été enregistrée.
        if ($plan->signed_photos !== $paths) {
            Storage::disk('local')->delete($paths);
        }
        if ($plan->signed_at === null) {
            return redirect()->route('credits.show', $plan)
                ->with('warning', "Rien n'a été encaissé : ce client a maintenant une échéance en retard. Le crédit attend l'accord du patron, gardez le téléphone.");
        }

        return $this->done($plan, 'Contrat signé et acompte encaissé : remettez le téléphone au client.');
    }

    public function pay(Request $request, CreditPlan $creditPlan, RecordCreditPayment $action): RedirectResponse
    {
        $data = $request->validate([
            'idempotency_key' => ['required', 'uuid'],
            'amount' => ['required', 'integer', 'min:1', 'max:100000000'],
            ...PaymentPartsRequest::partRules(),
        ], [], ['amount' => 'montant', ...PaymentPartsRequest::partAttributes()]);

        $payment = $this->run(fn () => $action->handle($request->user(), $creditPlan, $data['amount'], $data['payments'] ?? [], $data['idempotency_key']));

        return $this->announceOnce(
            $payment, $payment->shop_id, route('credits.show', $payment->credit_plan_id), route('credits.index'),
            'Paiement de '.fcfa($payment->amount)." enregistré, reçu {$payment->number}. ".($payment->balance_after === 0 ? 'Le crédit est soldé : imprimez l\'attestation.' : 'Reste à payer : '.fcfa($payment->balance_after).'.'),
            'paiement de '.fcfa($payment->amount)." enregistré, reçu {$payment->number}",
        );
    }

    public function cancelPayment(Request $request, CreditPlan $creditPlan, CreditPayment $creditPayment, CancelCreditPayment $action): RedirectResponse
    {
        abort_unless($request->user()->isPatron(), 403);
        $data = $this->validateMoneyOut($request);
        $this->run(fn () => $action->handle($request->user(), $creditPayment, $data['reason'] ?? null, CashPlace::tryFrom($data['place'] ?? '') ?? CashPlace::Tiroir));

        return $this->done($creditPlan, "Paiement {$creditPayment->number} annulé : rendez ".fcfa($creditPayment->amount).' au client.');
    }

    public function waive(Request $request, CreditPlan $creditPlan, Installment $installment, WaivePenalty $action): RedirectResponse
    {
        abort_unless($request->user()->isPatron(), 403);
        $data = $request->validate(['amount' => ['required', 'integer', 'min:1'], 'reason' => ['nullable', 'string', 'max:255']], [], ['amount' => 'montant', 'reason' => 'motif']);
        $this->run(fn () => $action->handle($request->user(), $installment, $data['amount'], $data['reason'] ?? null));

        return $this->done($creditPlan, 'Pénalité réduite de '.fcfa((int) $data['amount']).'.');
    }

    /** Enregistre la date, puis ouvre WhatsApp avec le message prérempli. */
    public function notice(Request $request, CreditPlan $creditPlan, RecordFormalNotice $action): RedirectResponse
    {
        abort_unless(RecordFormalNotice::allowed($request->user(), $creditPlan), 403);
        $plan = $this->run(fn () => $action->handle($request->user(), $creditPlan));

        return redirect()->away(CreditMessages::link($plan->customer->phone, CreditMessages::notice($plan)));
    }

    public function withdraw(Request $request, CreditPlan $creditPlan, WithdrawCredit $action): RedirectResponse
    {
        abort_unless(WithdrawCredit::allowed($request->user(), $creditPlan->sale), 403);
        $place = CashPlace::tryFrom($this->validateMoneyOut($request)['place'] ?? '') ?? CashPlace::Tiroir;
        if (! WithdrawCredit::allowed($request->user(), $creditPlan->sale, $place)) {
            throw ValidationException::withMessages(['place' => "Vous n'avez pas le droit de sortir de l'argent du coffre."]);
        }
        $this->run(fn () => $action->handle($request->user(), $creditPlan->sale, WithdrawCredit::REASON, $place));

        return $this->done($creditPlan, 'Rétractation enregistrée : reprenez le téléphone et rendez '.fcfa($creditPlan->deposit).' au client.');
    }

    /** @return array{reason?: ?string, place?: ?string} */
    private function validateMoneyOut(Request $request): array
    {
        return $request->validate(['reason' => ['nullable', 'string', 'max:255'], 'place' => ['nullable', Rule::enum(CashPlace::class)]], [], ['reason' => 'motif', 'place' => 'lieu']);
    }

    private function run(callable $fn): mixed
    {
        try {
            return $fn();
        } catch (StockRuleViolation $e) {
            throw ValidationException::withMessages($e->errors);
        }
    }

    private function done(CreditPlan $plan, string $message): RedirectResponse
    {
        return redirect()->route('credits.show', $plan)->with('status', $message);
    }
}
