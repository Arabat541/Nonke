@php use App\Models\ReportExport; @endphp
<x-layouts.app title="Mes fichiers">
    <x-page-header title="Mes fichiers" subtitle="Vos rapports en PDF et en Excel, gardés 7 jours. Vous seul les voyez." :back="route('rapports.index')" />
    @if ($exports->contains(fn ($e) => $e->status === ReportExport::PENDING && ! $e->canRetry()))
        <p x-data x-init="setTimeout(() => location.reload(), 5000)" role="status" class="mb-4 rounded-field border border-blue-200 bg-blue-50 px-4 py-3 text-sm text-blue-900">Préparation en cours, en général moins de deux minutes. Cette page se met à jour seule.</p>
    @endif
    @if ($exports->isEmpty())
        <p class="rounded-field border border-dashed border-slate-300 bg-white px-4 py-8 text-center text-sm text-slate-600">Aucun fichier. Ouvrez un rapport, puis choisissez « Fichier PDF » ou « Fichier Excel ».</p>
    @else
        <ul class="divide-y divide-slate-100 rounded-field border border-slate-200 bg-white">
            @foreach ($exports as $export)
                <li class="flex flex-wrap items-center justify-between gap-3 px-4 py-3">
                    <div class="min-w-0">
                        <p class="font-medium text-slate-900">{{ $export->title() }} <span class="font-normal text-slate-500">{{ $export->formatLabel() }}</span></p>
                        <p class="text-sm text-slate-600">Demandé le {{ $export->created_at->format('d/m/Y à H:i') }}</p>
                        @if ($export->error)<p class="mt-1 text-sm text-red-700">{{ $export->error }}</p>@endif
                    </div>
                    @if ($export->status === ReportExport::READY)
                        <a href="{{ route('rapports.exports.download', $export) }}" class="btn-primary h-11 text-sm">Télécharger</a>
                    @elseif ($export->canRetry())
                        <form method="POST" action="{{ route('rapports.exports.retry', $export) }}">@csrf<button class="btn-secondary h-11 text-sm">Relancer</button></form>
                    @else
                        <span class="text-sm text-slate-600">En préparation…</span>
                    @endif
                </li>
            @endforeach
        </ul>
        <div class="mt-4">{{ $exports->links() }}</div>
    @endif
</x-layouts.app>
