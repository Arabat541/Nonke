@php $credit = $sale->creditPlan; @endphp
{{-- Contenu commun au ticket et au PDF : aucun coût, aucune marge. --}}
<div class="center">
    <div class="shop">{{ $shop->name }}</div>
    @if ($shop->address)<div>{{ $shop->address }}</div>@endif
    @if ($shop->phone_1 || $shop->phone_2)<div>{{ collect([$shop->phone_1, $shop->phone_2])->filter()->map(fn ($p) => \App\Support\Phone::format($p))->implode(' / ') }}</div>@endif
</div>

<div class="center title">Reçu {{ $sale->number }}@if ($sale->tradeIn) · Troc @elseif ($credit) · Crédit {{ $credit->number }}@endif</div>
@if ($sale->status === \App\Enums\SaleStatus::Annulee)
    <div class="center cancelled">ANNULÉE</div>
    @if ($sale->cancellation_reason)<div class="center">Motif : {{ $sale->cancellation_reason }}</div>@endif
@endif

<div class="meta">
    <div>{{ $sale->paid_at?->format('d/m/Y H:i') }}</div>
    <div>Vendeur : {{ $sale->seller?->name }}</div>
    @if ($sale->customer)<div>Client : {{ $sale->customer->name }}@if ($sale->customer->phone) · {{ \App\Support\Phone::format($sale->customer->phone) }}@endif</div>@endif
</div>

<table class="lines">
    @foreach ($sale->items as $item)
        <tr>
            <td colspan="2">{{ $item->label }}</td>
        </tr>
        <tr>
            <td>{{ $item->quantity }} × {{ fcfa($item->unit_price) }}</td>
            <td class="right">{{ fcfa($item->line_total) }}</td>
        </tr>
    @endforeach
</table>

@if ($trade = $sale->tradeIn)
<table class="lines">
    <tr><td colspan="2">Ancien téléphone repris : {{ $trade->label }}</td></tr>
</table>

<table class="totals">
    <tr><td>Prix du téléphone</td><td class="right">{{ fcfa($sale->total) }}</td></tr>
    <tr><td>Prix de reprise</td><td class="right">− {{ fcfa($trade->final_price) }}</td></tr>
    <tr class="total"><td>Complément payé</td><td class="right">{{ fcfa($sale->amountDue()) }}</td></tr>
</table>
@else
<table class="totals">
    <tr><td>Sous-total</td><td class="right">{{ fcfa($sale->subtotal) }}</td></tr>
    @if ($sale->discount > 0)<tr><td>Remise</td><td class="right">− {{ fcfa($sale->discount) }}</td></tr>@endif
    <tr class="total"><td>Total</td><td class="right">{{ fcfa($sale->total) }}</td></tr>
</table>
@endif

<table class="totals">
    @foreach ($payments as $payment)
        <tr>
            <td>{{ $payment->method->label() }}@if ($payment->network) · {{ $payment->network->label() }}@endif @if ($payment->reference) · réf {{ $payment->reference }}@endif</td>
            <td class="right">{{ fcfa($payment->amount) }}</td>
        </tr>
    @endforeach
</table>

@if ($credit)
<table class="totals">
    <tr><td>Acompte payé</td><td class="right">{{ fcfa($credit->deposit) }}</td></tr>
    <tr class="total"><td>Reste à payer</td><td class="right">{{ fcfa($sale->total - $credit->deposit) }}</td></tr>
    <tr><td>Première échéance</td><td class="right">{{ $credit->contract['installments'][0]['due_on'] }} · {{ fcfa($credit->contract['installments'][0]['amount']) }}</td></tr>
</table>
@endif

<div class="center warranty">
    @if ($sale->warranty_days > 0)
        Garantie : {{ $sale->warranty_days }} {{ $sale->warranty_days > 1 ? 'jours' : 'jour' }}, jusqu'au {{ $sale->warrantyEndsAt()?->format('d/m/Y') }}
    @else
        Sans garantie
    @endif
</div>
@if ($trade)
    <div class="center">Le client déclare que l'ancien téléphone est à lui, qu'il n'est pas volé et qu'il n'est pas à crédit chez un tiers.</div>
@endif
<div class="center">Merci de votre confiance.</div>
