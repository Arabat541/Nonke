@props(['section', 'page' => null])
@php $rows = $page ? $section->page(50, $page) : $section->rows(); @endphp
<section {{ $attributes }}>
    <h2 class="mb-2 text-base font-semibold text-slate-900">{{ $section->title }}</h2>
    @if ($section->note)<p class="mb-2 max-w-prose text-sm text-slate-600">{{ $section->note }}</p>@endif
    @if ($section->count() === 0)
        <p class="rounded-field border border-dashed border-slate-300 bg-white px-4 py-6 text-center text-sm text-slate-600">{{ $section->empty }}</p>
    @else
        <x-reports.table :$section :$rows />
        @if ($page && $rows->hasPages())<div class="mt-3">{{ $rows->links() }}</div>@endif
    @endif
</section>
