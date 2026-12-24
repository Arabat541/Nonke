<x-layouts.app title="Menu">
    <x-page-header title="Menu" />
    @php
        $user = auth()->user();
        // Les entrées de la barre du bas ne sont pas répétées ici.
        $bottom = array_column(\App\Support\Navigation::bottom($user), 'route');
        $groups = collect(\App\Support\Navigation::for($user))->reject(fn ($item) => in_array($item['route'], $bottom, true))->groupBy('group');
    @endphp
    @foreach ($groups as $group => $items)
        <section class="mb-6">
            <h2 class="mb-2 text-sm font-semibold text-slate-600">{{ $group }}</h2>
            <ul class="divide-y divide-slate-100 rounded-field border border-slate-200 bg-white">
                @foreach ($items as $item)
                    <li>
                        <a href="{{ route($item['route']) }}" class="flex h-14 items-center gap-3 px-4 text-base font-medium text-slate-900 hover:bg-slate-50 active:bg-slate-100">
                            <x-icon :name="$item['icon']" class="text-slate-500" />
                            <span class="flex-1">{{ $item['label'] }}</span>
                            <x-icon name="chevron-right" class="size-4 text-slate-400" />
                        </a>
                    </li>
                @endforeach
            </ul>
        </section>
    @endforeach
    <form method="POST" action="{{ route('logout') }}">
        @csrf
        <button class="btn-secondary w-full"><x-icon name="logout" /> Se déconnecter</button>
    </form>
</x-layouts.app>
