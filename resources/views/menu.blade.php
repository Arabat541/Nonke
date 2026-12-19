<x-layouts.app title="Menu">
    <x-page-header title="Menu" />
    <ul class="divide-y divide-slate-100 rounded-field border border-slate-200 bg-white">
        @foreach (\App\Support\Navigation::for(auth()->user()) as $item)
            <li>
                <a href="{{ route($item['route']) }}" class="flex h-14 items-center gap-3 px-4 text-sm font-medium text-slate-900 hover:bg-slate-50">
                    <x-icon :name="$item['icon']" class="text-slate-500" />
                    <span class="flex-1">{{ $item['label'] }}</span>
                    <x-icon name="chevron-right" class="size-4 text-slate-400" />
                </a>
            </li>
        @endforeach
    </ul>
    <form method="POST" action="{{ route('logout') }}" class="mt-6">
        @csrf
        <button class="btn-secondary w-full"><x-icon name="logout" /> Se déconnecter</button>
    </form>
</x-layouts.app>
