<x-layouts.app title="Rapports">
    <x-page-header title="Rapports">
        <x-slot:actions><a href="{{ route('rapports.exports.index') }}" class="btn-secondary h-11 text-sm">Mes fichiers</a></x-slot:actions>
    </x-page-header>
    <ul class="divide-y divide-slate-100 rounded-field border border-slate-200 bg-white">
        @foreach ($reports as $report)
            <li>
                <a href="{{ route('rapports.show', $report->key()) }}" class="flex items-center gap-3 px-4 py-3 hover:bg-slate-50">
                    <span class="min-w-0 flex-1">
                        <span class="block font-medium text-slate-900">{{ $report->title() }}</span>
                        <span class="block text-sm text-slate-600">{{ $report->description() }}</span>
                    </span>
                    <x-icon name="chevron-right" class="size-4 text-slate-400" />
                </a>
            </li>
        @endforeach
    </ul>
</x-layouts.app>
