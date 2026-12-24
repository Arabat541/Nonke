@props(['title', 'back' => null, 'subtitle' => null])
<div class="mb-5 flex flex-wrap items-start justify-between gap-3">
    <div class="min-w-0 flex-1 basis-48">
        @if ($back)
            <a href="{{ $back }}" class="-mt-3 mb-0.5 -ml-1 inline-flex h-11 items-center gap-1.5 rounded-field px-1 text-sm font-medium link"><x-icon name="arrow-left" class="size-4" />Retour</a>
        @endif
        <h1 class="text-xl leading-7 font-semibold text-slate-900">{{ $title }}</h1>
        @if ($subtitle)
            <p class="mt-1 text-sm text-slate-600">{{ $subtitle }}</p>
        @endif
    </div>
    @isset($actions)
        <div class="shrink-0">{{ $actions }}</div>
    @endisset
</div>
