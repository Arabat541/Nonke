<x-layouts.app title="Comptes">
    <x-page-header title="Comptes">
        <x-slot:actions>
            <a href="{{ route('utilisateurs.create') }}" class="btn-primary"><x-icon name="plus" /><span class="hidden sm:inline">Nouveau compte</span><span class="sm:hidden">Ajouter</span></a>
        </x-slot:actions>
    </x-page-header>

    @forelse ($groups as $label => $users)
        <h2 class="mt-6 mb-2 text-sm font-semibold uppercase tracking-wide text-slate-500 first-of-type:mt-0">{{ $label }}</h2>
        <ul class="divide-y divide-slate-100 rounded-field border border-slate-200 bg-white">
            @foreach ($users as $u)
                <li>
                    <a href="{{ route('utilisateurs.edit', $u) }}" class="flex items-center gap-3 px-4 py-3 hover:bg-slate-50">
                        <div class="min-w-0 flex-1">
                            <p @class(['truncate text-sm font-medium', 'text-slate-900' => $u->is_active, 'text-slate-500 line-through' => ! $u->is_active])>{{ $u->name }}</p>
                            <p class="mt-0.5 text-xs text-slate-500">
                                <span class="tabular">{{ \App\Support\Phone::format($u->phone) }}</span>
                                @unless ($u->is_active) · désactivé @endunless
                            </p>
                        </div>
                        <span class="shrink-0 rounded px-2 py-0.5 text-xs font-medium ring-1 ring-inset {{ match ($u->roleName()) { 'patron' => 'bg-primary-light text-primary-dark ring-blue-200', 'gerant' => 'bg-slate-100 text-slate-800 ring-slate-300', default => 'bg-white text-slate-600 ring-slate-200' } }}">
                            {{ config('nonke_permissions.roles.'.$u->roleName()) }}
                        </span>
                        <x-icon name="chevron-right" class="size-4 text-slate-400" />
                    </a>
                </li>
            @endforeach
        </ul>
    @empty
        <div class="rounded-field border border-dashed border-slate-300 bg-white px-4 py-8 text-center text-sm text-slate-600">Aucun compte dans cette boutique.</div>
    @endforelse
</x-layouts.app>
