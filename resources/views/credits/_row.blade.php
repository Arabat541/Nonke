{{-- Une ligne de crédit : liste des crédits et fiche client. --}}
@php $next = $plan->nextInstallment(); @endphp
<li>
    <a href="{{ route('credits.show', $plan) }}" class="flex items-center gap-3 px-4 py-3 hover:bg-slate-50">
        <div class="min-w-0 flex-1">
            <p class="truncate text-sm font-medium text-slate-900">{{ $showCustomer ? $plan->customer->name : $plan->displayNumber() }}</p>
            <p class="mt-0.5 truncate text-xs text-slate-500">
                @if ($showCustomer){{ $plan->displayNumber() }} · @endif{{ trim($plan->device->phoneModel->label().' '.$plan->device->storage) }}@if ($showShop) · {{ $plan->shop->displayName() }}@endif
            </p>
            @if ($plan->isLate())
                <p class="mt-0.5 text-xs font-medium text-red-700 tabular">{{ $plan->daysLate() }} jour{{ $plan->daysLate() > 1 ? 's' : '' }} de retard · {{ fcfa($plan->overdueAmount()) }} dus</p>
            @elseif ($next)
                <p class="mt-0.5 text-xs text-slate-600 tabular">{{ fcfa($next->remaining()) }} le {{ $next->due_on->format('d/m/Y') }}</p>
            @endif
        </div>
        <div class="text-right">
            <p class="text-sm font-medium tabular text-slate-900">{{ fcfa($plan->isRunning() ? $plan->owed() : $plan->sale->total) }}</p>
            <x-credits.status :plan="$plan" />
        </div>
        <x-icon name="chevron-right" class="size-4 text-slate-400" />
    </a>
    @if (($remind ?? false) && $plan->isRunning() && $next)
        <div class="px-4 pb-3">
            <a href="{{ \App\Support\CreditMessages::link($plan->customer->phone, \App\Support\CreditMessages::reminder($plan)) }}" target="_blank" rel="noopener"
               class="btn-secondary w-full sm:w-auto" aria-label="WhatsApp à {{ $plan->customer->name }}">WhatsApp</a>
        </div>
    @endif
</li>
