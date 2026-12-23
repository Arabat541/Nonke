<?php

namespace App\Http\Controllers;

use App\Enums\CreditState;
use App\Models\CreditPayment;
use App\Models\CreditPlan;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** Contrat, photos du contrat signé, attestation de fin de paiement et reçus d'échéance. */
class CreditDocumentController extends Controller
{
    public function contract(CreditPlan $creditPlan): Response|RedirectResponse
    {
        abort_if($creditPlan->contract === null || $creditPlan->state === CreditState::Abandonne, 404);
        if ($creditPlan->signed_at === null && ! $creditPlan->isContractOfToday()) {
            return redirect()->route('credits.show', $creditPlan)
                ->withErrors(['credit' => 'Ce contrat date du '.$creditPlan->issued_on->format('d/m/Y').' : refaites-le avec la date du jour avant de l\'imprimer.']);
        }

        return Pdf::loadView('contracts.v'.$creditPlan->template_version, self::contractData($creditPlan))->setPaper('a4', 'portrait')
            ->stream('contrat-'.$creditPlan->number.'.pdf');
    }

    /** Seules les valeurs copiées au contrat : ni réglage, ni fiche client, ni fiche boutique d'aujourd'hui. */
    public static function contractData(CreditPlan $plan): array
    {
        return ['number' => $plan->number, 'version' => $plan->template_version, 'c' => $plan->contract];
    }

    public function signedPhoto(CreditPlan $creditPlan, int $index): StreamedResponse
    {
        $path = $creditPlan->signed_photos[$index] ?? null;
        abort_unless($path !== null && Storage::disk('local')->exists($path), 404);

        return Storage::disk('local')->response($path, null, ['Cache-Control' => 'private, no-store']);
    }

    public function settled(CreditPlan $creditPlan): Response
    {
        abort_unless($creditPlan->state === CreditState::Solde, 404);
        $creditPlan->load(['shop', 'customer', 'device.phoneModel', 'sale']);

        return Pdf::loadView('contracts.settled', ['plan' => $creditPlan])->setPaper('a5', 'portrait')
            ->stream('attestation-'.$creditPlan->number.'.pdf');
    }

    public function ticket(CreditPlan $creditPlan, CreditPayment $creditPayment): View
    {
        return view('receipts.ticket', $this->receipt($creditPlan, $creditPayment));
    }

    public function pdf(CreditPlan $creditPlan, CreditPayment $creditPayment): Response
    {
        return Pdf::loadView('receipts.a5', $this->receipt($creditPlan, $creditPayment))->setPaper('a5', 'portrait')
            ->stream('recu-'.$creditPayment->number.'.pdf');
    }

    private function receipt(CreditPlan $plan, CreditPayment $payment): array
    {
        $plan->load(['shop', 'customer', 'device.phoneModel', 'installments']);
        $payment->load(['user', 'payments', 'cancellation']);
        $latest = $plan->creditPayments()->reorder()->latest('id')->value('id') === $payment->id;

        return [
            'body' => 'receipts._credit-payment',
            'title' => 'Reçu '.$payment->number,
            'shop' => $plan->shop,
            'plan' => $plan,
            'payment' => $payment,
            // La prochaine échéance n'a de sens que sur le dernier reçu : elle change au paiement suivant.
            'next' => $latest ? $plan->nextInstallment() : null,
        ];
    }
}
