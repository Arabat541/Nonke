<x-layouts.app title="Coffre vers tiroir">
    <x-page-header title="Coffre → tiroir" :back="route('caisse.index')" subtitle="Pour faire de la monnaie ou payer depuis le tiroir." />

    @if ($needsShop)
        @include('cash._needs-shop')
    @else
        @include('cash._errors')
        <p class="mb-4 rounded-field border border-slate-200 bg-white px-4 py-3 text-sm text-slate-700">
            Dans le coffre :
            {{ collect(\App\Enums\CashBucket::cases())->filter(fn ($b) => $b === \App\Enums\CashBucket::Especes || $safe[$b->value] !== 0)->map(fn ($b) => $b->label().' '.fcfa($safe[$b->value]))->implode(' · ') }}
        </p>
        <form method="POST" action="{{ route('caisse.safe-move.store') }}" class="space-y-4 rounded-field border border-slate-200 bg-white p-4" x-data="{ sending: false }" @submit="sending = true">
            @csrf
            @include('cash._idempotency')
            @include('cash._entry')
            <x-number-field name="amount" label="Montant" unit="FCFA" />
            <x-field name="reason" label="Motif" maxlength="255" autocomplete="off" />
            <button type="submit" class="btn-primary w-full sm:w-auto" :disabled="sending">Passer au tiroir</button>
        </form>
    @endif
</x-layouts.app>
