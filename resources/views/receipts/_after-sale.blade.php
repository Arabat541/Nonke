{{-- Reçu d'un SAV (échange ou remboursement), commun au ticket et au PDF : aucun coût. --}}
@php
    $sale = $afterSale->sale;
    $label = fn ($device) => trim($device->phoneModel->label().' '.$device->storage);
    $exchange = $afterSale->decision === \App\Enums\AfterSaleDecision::Echange;
    $warrantyEnd = $afterSale->warrantyEndsAt();
@endphp
<div class="center">
    <div class="shop">{{ $shop->name }}</div>
    @if ($shop->address)<div>{{ $shop->address }}</div>@endif
    @if ($shop->phone_1 || $shop->phone_2)<div>{{ collect([$shop->phone_1, $shop->phone_2])->filter()->map(fn ($p) => \App\Support\Phone::format($p))->implode(' / ') }}</div>@endif
</div>

<div class="center title">SAV {{ $afterSale->number }} · {{ $exchange ? 'Échange' : $afterSale->decisionLabel() }}</div>

<div class="meta">
    <div>{{ $afterSale->closed_at?->format('d/m/Y H:i') }}</div>
    <div>Vente {{ $sale->displayNumber() }}</div>
    @if ($afterSale->closer)<div>Traité par : {{ $afterSale->closer->name }}</div>@endif
    @if ($sale->customer)<div>Client : {{ $sale->customer->name }}@if ($sale->customer->phone) · {{ \App\Support\Phone::format($sale->customer->phone) }}@endif</div>@endif
</div>

<table class="lines">
    <tr><td colspan="2">Appareil rendu : {{ $label($afterSale->device) }}</td></tr>
    <tr><td colspan="2">IMEI {{ $afterSale->device->imei }}</td></tr>
    @if ($exchange && $afterSale->replacement)
        <tr><td colspan="2">Appareil remis : {{ $label($afterSale->replacement) }}</td></tr>
        <tr><td colspan="2">IMEI {{ $afterSale->replacement->imei }}</td></tr>
    @elseif (! $exchange && $sale->tradeIn)
        <tr><td colspan="2">Ancien téléphone remis au client : {{ $sale->tradeIn->label }}</td></tr>
    @endif
</table>

<table class="totals">
    @if ($exchange)
        <tr class="total"><td>Complément</td><td class="right">{{ fcfa($afterSale->complement) }}</td></tr>
        @foreach ($collected as $payment)
            <tr>
                <td>{{ $payment->method->label() }}@if ($payment->network) · {{ $payment->network->label() }}@endif @if ($payment->reference) · réf {{ $payment->reference }}@endif</td>
                <td class="right">{{ fcfa($payment->amount) }}</td>
            </tr>
        @endforeach
    @else
        <tr class="total"><td>Remboursé</td><td class="right">{{ fcfa($afterSale->refund_amount) }}</td></tr>
        @if ($refund)
            <tr>
                <td colspan="2">{{ $refund->method->label() }}@if ($refund->network) · {{ $refund->network->label() }}@endif @if ($refund->reference) · réf {{ $refund->reference }}@endif</td>
            </tr>
        @endif
    @endif
</table>

@if ($exchange && ($credit = $sale->creditPlan) && ($credit->settled_at === null || $credit->settled_at->gt($afterSale->closed_at)))
    <div class="center">Avenant au contrat de crédit {{ $credit->number }} : il continue sur l'appareil remis, IMEI {{ $afterSale->replacement?->imei }}. Les échéances ne changent pas.</div>
@endif
@if ($exchange)
    <div class="center warranty">
        @if ($warrantyEnd)
            Garantie jusqu'au {{ $warrantyEnd->format('d/m/Y') }}
        @else
            Sans garantie
        @endif
    </div>
@endif
<div class="center">Merci de votre confiance.</div>
