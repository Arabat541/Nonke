@props(['title' => null])
@php
    $user = auth()->user();
    $context = app(\App\Support\ShopContext::class);
    $currentShop = $context->shop();
    $nav = \App\Support\Navigation::for($user);
    $bottomNav = \App\Support\Navigation::bottom($user);
    $roleLabel = config('nonke_permissions.roles.'.$user->roleName(), '');
@endphp
<!DOCTYPE html>
<html lang="fr">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
    <meta name="theme-color" content="#1D4ED8">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <title>{{ $title ? $title.' · ' : '' }}Nonké</title>
    @vite(['resources/css/app.css', 'resources/js/app.js'])
</head>
<body class="min-h-dvh">
    <div class="lg:flex">
        {{-- Barre latérale (ordinateur) --}}
        <aside class="hidden lg:sticky lg:top-0 lg:flex lg:h-dvh lg:w-60 lg:flex-col lg:border-r lg:border-slate-200 lg:bg-white">
            <div class="flex h-14 items-center px-5 text-lg font-bold tracking-tight text-primary">Nonké</div>
            <nav class="flex-1 space-y-0.5 px-3 py-2" aria-label="Menu principal">
                @foreach ($nav as $item)
                    @php $active = \App\Support\Navigation::isActive($item); @endphp
                    <a href="{{ route($item['route']) }}" @class([
                        'flex h-11 items-center gap-3 rounded-field px-3 text-sm font-medium',
                        'bg-primary-light text-primary-dark' => $active,
                        'text-slate-700 hover:bg-slate-100' => ! $active,
                    ]) @if ($active) aria-current="page" @endif>
                        <x-icon :name="$item['icon']" />{{ $item['label'] }}
                    </a>
                @endforeach
            </nav>
            <div class="border-t border-slate-200 p-3">
                <p class="truncate px-3 text-sm font-medium text-slate-900">{{ $user->name }}</p>
                <p class="px-3 text-xs text-slate-500">{{ $roleLabel }}</p>
                <form method="POST" action="{{ route('logout') }}" class="mt-2">
                    @csrf
                    <button class="flex h-11 w-full cursor-pointer items-center gap-3 rounded-field px-3 text-sm font-medium text-slate-700 hover:bg-slate-100">
                        <x-icon name="logout" />Se déconnecter
                    </button>
                </form>
            </div>
        </aside>

        <div class="min-w-0 flex-1">
            {{-- En-tête --}}
            <header class="sticky top-0 z-20 bg-primary text-white lg:bg-white lg:text-slate-900 lg:border-b lg:border-slate-200">
                <div class="flex h-14 items-center gap-3 px-4 lg:px-6">
                    @if ($context->canSwitch())
                        {{-- Patron : le sélecteur sert de titre. --}}
                        @php $shopsForSelect = \App\Models\Shop::active()->orderBy('city')->get(); @endphp
                        <form method="POST" action="{{ route('shop-context.update') }}" x-data class="min-w-0 flex-1 lg:flex-none">
                            @csrf
                            <label for="shop-switch" class="block text-xs font-medium text-blue-100 lg:sr-only">Boutique consultée</label>
                            <select id="shop-switch" name="shop_id" @change="$el.form.submit()"
                                    class="-ml-1 h-8 w-full max-w-full cursor-pointer truncate rounded-field border-0 bg-transparent pl-1 pr-7 text-base font-semibold text-white focus:ring-2 focus:ring-white/60 lg:ml-0 lg:h-10 lg:w-64 lg:border lg:border-slate-300 lg:bg-white lg:px-3 lg:text-sm lg:font-medium lg:text-slate-900">
                                <option value="" class="text-slate-900">Toutes les boutiques</option>
                                @foreach ($shopsForSelect as $s)
                                    <option value="{{ $s->id }}" class="text-slate-900" @selected($currentShop?->id === $s->id)>{{ $s->displayName() }}</option>
                                @endforeach
                            </select>
                            <noscript><button class="ml-1 underline">OK</button></noscript>
                        </form>
                    @else
                        <div class="min-w-0 flex-1">
                            <p class="text-xs font-medium text-blue-100 lg:hidden">{{ $roleLabel }}</p>
                            <p class="truncate text-base font-semibold leading-tight">{{ $currentShop?->displayName() }}</p>
                        </div>
                    @endif

                    <form method="POST" action="{{ route('logout') }}" class="shrink-0 lg:hidden">
                        @csrf
                        <button class="-mr-2 flex size-11 cursor-pointer items-center justify-center rounded-field hover:bg-white/10" aria-label="Se déconnecter">
                            <x-icon name="logout" />
                        </button>
                    </form>
                </div>
            </header>

            <main @class(['mx-auto max-w-5xl px-4 py-5 lg:px-6 lg:py-8', 'pb-24 lg:pb-8' => count($nav) > 1])>
                <x-flash />
                {{ $slot }}
            </main>
        </div>
    </div>

    {{-- Menu bas d'écran (téléphone), seulement s'il y a plus d'une entrée --}}
    @if (count($nav) > 1)
        <nav class="fixed inset-x-0 bottom-0 z-20 border-t border-slate-200 bg-white pb-[env(safe-area-inset-bottom)] lg:hidden" aria-label="Menu principal">
            <ul class="grid" style="grid-template-columns: repeat({{ count($bottomNav) }}, minmax(0, 1fr))">
                @foreach ($bottomNav as $item)
                    @php $active = \App\Support\Navigation::isActive($item); @endphp
                    <li>
                        <a href="{{ route($item['route']) }}" @class([
                            'flex h-16 flex-col items-center justify-center gap-1 text-xs font-medium',
                            'text-primary' => $active,
                            'text-slate-500' => ! $active,
                        ]) @if ($active) aria-current="page" @endif>
                            <x-icon :name="$item['icon']" class="size-6" />{{ $item['label'] }}
                        </a>
                    </li>
                @endforeach
            </ul>
        </nav>
    @endif
</body>
</html>
