<x-layouts.app title="Modifier le crédit">
    <x-page-header title="Modifier le crédit" :back="route('credits.show', $plan)" :subtitle="$plan->displayNumber().' · '.$plan->customer->name" />

    @foreach (['credit', 'customer_id'] as $key)
        @error($key)<div role="alert" class="mb-4 rounded-field border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-800">{{ $message }}</div>@enderror
    @endforeach
    <div class="mb-4 rounded-field border border-blue-200 bg-blue-50 px-4 py-3 text-sm text-blue-900">
        Le contrat sera refait à la date du jour, sous le même numéro. Pour changer de téléphone, abandonnez ce crédit et recommencez.
    </div>

    <script type="application/json" id="credit-config">{!! json_encode($config, JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_UNICODE) !!}</script>
    <form method="POST" action="{{ route('credits.update', $plan) }}" novalidate class="space-y-4"
          x-data="creditTermsForm(JSON.parse(document.getElementById('credit-config').textContent))" @submit="sending = true">
        @csrf @method('PATCH')
        <ul class="divide-y divide-slate-100 rounded-field border border-slate-200 bg-white text-sm">
            @foreach ($plan->sale->items as $item)
                <li class="flex justify-between gap-3 px-4 py-3"><span class="min-w-0 truncate text-slate-900">{{ $item->label }}</span><span class="shrink-0 tabular text-slate-900">{{ $item->quantity }} × {{ fcfa($item->unit_price) }}</span></li>
            @endforeach
        </ul>
        @include('credits._terms')
        @include('credits._reference')
        <button type="submit" class="btn-primary w-full sm:w-auto" :disabled="sending || termsError !== ''">Refaire le contrat</button>
    </form>
</x-layouts.app>
