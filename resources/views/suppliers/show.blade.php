<x-layouts.app :title="$supplier->name">
    <x-page-header :title="$supplier->name" :back="route('fournisseurs.index')" :subtitle="$supplier->isArchived() ? 'Fiche archivée' : null">
        @can('fournisseurs.gerer')
            <x-slot:actions>
                <a href="{{ route('fournisseurs.edit', $supplier) }}" class="btn-secondary">Modifier</a>
            </x-slot:actions>
        @endcan
    </x-page-header>

    @if ($supplier->phone)
        <div class="mb-4 flex gap-3">
            <a href="tel:{{ $supplier->phone }}" class="btn-secondary flex-1 sm:flex-none"><x-icon name="phone" />Appeler</a>
            <a href="https://wa.me/225{{ $supplier->phone }}" target="_blank" rel="noopener" class="btn-secondary flex-1 sm:flex-none">WhatsApp</a>
        </div>
    @endif

    <dl class="divide-y divide-slate-100 rounded-field border border-slate-200 bg-white text-sm">
        @foreach ([
            'Personne à contacter' => $supplier->contact_name,
            'Téléphone' => \App\Support\Phone::format($supplier->phone),
            'Second téléphone' => \App\Support\Phone::format($supplier->phone2),
            'Ville' => $supplier->city,
            'Adresse' => $supplier->address,
            'Délai de paiement' => $supplier->payment_terms_days ? $supplier->payment_terms_days.' jours' : 'Comptant',
            'Garantie' => $supplier->warranty_days ? $supplier->warranty_days.' jours' : 'Sans garantie',
        ] as $label => $value)
            <div class="flex justify-between gap-4 px-4 py-3"><dt class="text-slate-500">{{ $label }}</dt><dd class="tabular text-right text-slate-900">{{ $value ?: '—' }}</dd></div>
        @endforeach
        @if ($supplier->note)
            <div class="px-4 py-3"><dt class="text-slate-500">Note</dt><dd class="mt-1 whitespace-pre-line text-slate-900">{{ $supplier->note }}</dd></div>
        @endif
    </dl>

    @if (auth()->user()->isPatron())
        <form method="POST" action="{{ $supplier->isArchived() ? route('fournisseurs.restore', $supplier) : route('fournisseurs.archive', $supplier) }}" class="mt-6">
            @csrf @method('PATCH')
            <button type="submit" class="btn-secondary">{{ $supplier->isArchived() ? 'Réactiver la fiche' : 'Archiver la fiche' }}</button>
        </form>
    @endif
</x-layouts.app>
