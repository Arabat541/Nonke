@php
    $shop = $plan->shop;
    $phones = collect([$shop->phone_1, $shop->phone_2])->filter()->map(fn ($p) => \App\Support\Phone::format($p))->implode(' / ');
@endphp
<!DOCTYPE html>
<html lang="fr">
<head>
    <meta charset="utf-8">
    <title>Attestation de fin de paiement {{ $plan->number }}</title>
    <style>
        @page { margin: 14mm; }
        body { color: #111; font-family: DejaVu Sans, sans-serif; font-size: 11px; line-height: 1.5; }
        .center { text-align: center; }
        .shop { font-size: 20px; font-weight: bold; color: #1D4ED8; }
        h1 { margin: 24px 0; font-size: 15px; text-align: center; color: #1D4ED8; }
        .sign { margin-top: 30px; text-align: right; }
    </style>
</head>
<body>
    <div class="center">
        <div class="shop">{{ $shop->name }}</div>
        @if ($shop->address)<div>{{ $shop->address }}</div>@endif
        @if ($phones !== '')<div>{{ $phones }}</div>@endif
    </div>

    <h1>Attestation de fin de paiement</h1>

    <p>La boutique {{ $shop->displayName() }} atteste que <strong>{{ $plan->contract['customer']['name'] }}</strong> a payé en totalité le contrat de vente à crédit n° <strong>{{ $plan->number }}</strong> du {{ $plan->issued_on->format('d/m/Y') }}, d'un montant de {{ fcfa($plan->sale->total) }}. Le dernier paiement a été reçu le {{ $plan->settled_at->format('d/m/Y') }}.</p>
    <p>Le téléphone {{ trim($plan->device->phoneModel->label().' '.$plan->device->storage) }}, IMEI <strong>{{ $plan->device->imei }}</strong>, lui appartient désormais entièrement. La réserve de propriété prévue au contrat prend fin.</p>

    <div class="sign">
        <p>Fait à {{ $shop->city }}, le {{ $plan->settled_at->format('d/m/Y') }}</p>
        <p>Signature et cachet :</p>
    </div>
</body>
</html>
