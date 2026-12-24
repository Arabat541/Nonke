@props(['title', 'hint' => null])
{{-- Le patron voit « toutes les boutiques » : il en choisit une ici, et la page se rouvre dans cette boutique. --}}
<section class="rounded-field border border-slate-200 bg-white">
    <div class="border-b border-slate-100 px-4 py-3">
        <h2 class="text-base font-semibold text-slate-900">{{ $title }}</h2>
        @if ($hint)<p class="mt-0.5 text-sm text-slate-600">{{ $hint }}</p>@endif
    </div>
    <ul class="divide-y divide-slate-100">
        @foreach (\App\Models\Shop::active()->orderBy('city')->get() as $shop)
            <li>
                <form method="POST" action="{{ route('shop-context.update') }}">
                    @csrf
                    <button name="shop_id" value="{{ $shop->id }}" class="flex min-h-14 w-full cursor-pointer items-center gap-3 px-4 py-2 text-left text-sm font-medium text-slate-900 hover:bg-slate-50 active:bg-slate-100">
                        <x-icon name="store" class="text-slate-500" /><span class="flex-1">{{ $shop->displayName() }}</span><x-icon name="chevron-right" class="size-4 text-slate-400" />
                    </button>
                </form>
            </li>
        @endforeach
    </ul>
</section>
