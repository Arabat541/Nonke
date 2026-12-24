{{-- En-tête commun : logo de la fiche boutique s'il y en a un, sinon celui de Nonké. Image incluse, lue aussi par le PDF. --}}
<div class="center">
    <img class="logo" src="{{ $shop->receiptLogo(thermal: $thermal ?? false) }}" alt="">
    <div class="shop">{{ $shop->name }}</div>
    @if ($shop->address)<div>{{ $shop->address }}</div>@endif
    @if ($shop->phone_1 || $shop->phone_2)<div>{{ collect([$shop->phone_1, $shop->phone_2])->filter()->map(fn ($p) => \App\Support\Phone::format($p))->implode(' / ') }}</div>@endif
</div>
