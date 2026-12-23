{{-- Reçu d'un paiement d'échéance ou de son annulation, commun au ticket et au PDF. --}}
<div class="center">
    <div class="shop">{{ $shop->name }}</div>
    @if ($shop->address)<div>{{ $shop->address }}</div>@endif
    @if ($shop->phone_1 || $shop->phone_2)<div>{{ collect([$shop->phone_1, $shop->phone_2])->filter()->map(fn ($p) => \App\Support\Phone::format($p))->implode(' / ') }}</div>@endif
</div>

<div class="center title">Reçu {{ $payment->number }} · {{ $payment->isCancellation() ? 'Paiement annulé' : 'Échéance' }}</div>
@if ($payment->cancellation)
    <div class="center cancelled">ANNULÉ</div>
    <div class="center">Motif : {{ $payment->cancellation->reason }}</div>
@endif

<div class="meta">
    <div>{{ $payment->created_at->format('d/m/Y H:i') }}</div>
    <div>Contrat {{ $plan->number }}</div>
    <div>{{ $payment->isCancellation() ? 'Annulé par' : 'Encaissé par' }} : {{ $payment->user?->name }}</div>
    <div>Client : {{ $plan->customer->name }} · {{ \App\Support\Phone::format($plan->customer->phone) }}</div>
</div>

<table class="lines">
    <tr><td colspan="2">{{ trim($plan->device->phoneModel->label().' '.$plan->device->storage) }}</td></tr>
    <tr><td colspan="2">IMEI {{ $plan->device->imei }}</td></tr>
    @if ($payment->isCancellation())<tr><td colspan="2">Motif : {{ $payment->reason }}</td></tr>@endif
</table>

<table class="totals">
    <tr class="total"><td>{{ $payment->isCancellation() ? 'Rendu' : 'Payé' }}</td><td class="right">{{ fcfa(abs($payment->amount)) }}</td></tr>
    @if ($payment->penalty !== 0)<tr><td>dont pénalité</td><td class="right">{{ fcfa(abs($payment->penalty)) }}</td></tr>@endif
    @foreach ($payment->payments as $part)
        <tr>
            <td>{{ $part->method->label() }}@if ($part->network) · {{ $part->network->label() }}@endif @if ($part->reference) · réf {{ $part->reference }}@endif</td>
            <td class="right">{{ fcfa($part->amount) }}</td>
        </tr>
    @endforeach
</table>

<table class="totals">
    <tr class="total"><td>Reste à payer</td><td class="right">{{ fcfa($payment->balance_after) }}</td></tr>
    @if ($next)<tr><td>Prochaine échéance</td><td class="right">{{ $next->due_on->format('d/m/Y') }}</td></tr>@endif
</table>

<div class="center warranty">{{ $payment->balance_after === 0 && ! $payment->isCancellation() && ! $payment->cancellation ? 'Crédit entièrement payé.' : '' }}</div>
<div class="center">Merci de votre confiance.</div>
