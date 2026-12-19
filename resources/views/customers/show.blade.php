<x-layouts.app :title="$customer->name">
    <x-page-header :title="$customer->name" :back="route('clients.index')" :subtitle="$customer->isArchived() ? 'Fiche archivée' : $customer->level->label()">
        <x-slot:actions>
            <a href="{{ route('clients.edit', $customer) }}" class="btn-secondary">Modifier</a>
        </x-slot:actions>
    </x-page-header>

    <dl class="divide-y divide-slate-100 rounded-field border border-slate-200 bg-white text-sm">
        <div class="flex justify-between gap-4 px-4 py-3"><dt class="text-slate-500">Téléphone</dt><dd class="tabular font-medium text-slate-900">{{ \App\Support\Phone::format($customer->phone) }}</dd></div>
        <div class="flex justify-between gap-4 px-4 py-3"><dt class="text-slate-500">Adresse</dt><dd class="text-right text-slate-900">{{ $customer->address ?: '—' }}</dd></div>
        <div class="flex justify-between gap-4 px-4 py-3"><dt class="text-slate-500">Boutique d'origine</dt><dd class="text-slate-900">{{ $customer->originShop?->displayName() ?? '—' }}</dd></div>
    </dl>

    @if (auth()->user()->isPatron())
        <form method="POST" action="{{ $customer->isArchived() ? route('clients.restore', $customer) : route('clients.archive', $customer) }}" class="mt-6">
            @csrf @method('PATCH')
            <button type="submit" class="btn-secondary">{{ $customer->isArchived() ? 'Réactiver la fiche' : 'Archiver la fiche' }}</button>
        </form>
    @endif
</x-layouts.app>
