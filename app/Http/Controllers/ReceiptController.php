<?php

namespace App\Http\Controllers;

use App\Enums\PaymentKind;
use App\Enums\SaleStatus;
use App\Models\Sale;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Contracts\View\View;
use Illuminate\Http\Response;

/** Reçus d'une vente encaissée ou annulée : jamais de coût ni de marge, même pour le patron. */
class ReceiptController extends Controller
{
    public function ticket(Sale $sale): View
    {
        return view('receipts.ticket', $this->data($sale));
    }

    public function pdf(Sale $sale): Response
    {
        $data = $this->data($sale);

        return Pdf::loadView('receipts.a5', $data)->setPaper('a5', 'portrait')
            ->stream('recu-'.$sale->number.'.pdf');
    }

    /** Données communes au ticket, au PDF et à leurs tests. */
    public function data(Sale $sale): array
    {
        abort_if($sale->number === null || ! in_array($sale->status, [SaleStatus::Payee, SaleStatus::Annulee], true), 404);

        $sale->load(['shop', 'customer', 'seller', 'items', 'payments', 'tradeIn', 'creditPlan']);

        return [
            'sale' => $sale,
            'shop' => $sale->shop,
            // Les échéances d'un crédit ont leurs propres reçus.
            'payments' => $sale->payments->where('kind', PaymentKind::Encaissement)->whereNull('credit_payment_id'),
        ];
    }
}
