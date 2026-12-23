<?php

namespace App\Jobs;

use App\Exports\ReportWorkbook;
use App\Models\ReportExport;
use App\Support\Reports\ReportFilters;
use App\Support\Reports\ReportRegistry;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Maatwebsite\Excel\Excel as Format;
use Maatwebsite\Excel\Facades\Excel;
use Throwable;

/** Prépare un fichier avec les droits de son auteur au moment du calcul, pas au moment de la demande. */
class GenerateReportExport implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 85;

    public function __construct(public readonly int $exportId) {}

    public function handle(): void
    {
        $export = ReportExport::find($this->exportId);
        if ($export?->status !== ReportExport::PENDING) {
            return;
        }

        $user = $export->user()->first();
        if (! $export->readableBy($user)) {
            $export->update(['status' => ReportExport::FAILED, 'error' => 'Vos droits ou votre boutique ont changé : ce fichier ne peut plus être préparé.']);

            return;
        }

        // Un PDF de 1 000 lignes prend environ 260 Mo.
        ini_set('memory_limit', '768M');
        $report = ReportRegistry::find($export->report);
        $filters = ReportFilters::fromInput($report, $user, $export->filters);
        $sections = $report->sections($filters, $user);
        if (array_sum(array_map(fn ($s) => $s->count(), $sections)) > ReportExport::LIMITS[$export->format]) {
            $export->update(['status' => ReportExport::FAILED, 'error' => 'Trop de lignes pour ce fichier. Réduisez la période ou choisissez une seule boutique.']);

            return;
        }

        $header = [...$filters->describe($report, $user), 'Préparé le '.now()->format('d/m/Y à H:i').' par '.$user->name];
        $content = $export->format === 'pdf'
            ? Pdf::loadView('reports.pdf', ['title' => $report->title(), 'header' => $header, 'sections' => $sections])->setPaper('a4', 'landscape')->output()
            : Excel::raw(new ReportWorkbook($report->title(), $header, $sections), Format::XLSX);

        $path = "exports/{$user->id}/".Str::uuid().'.'.$export->format;
        Storage::disk('local')->put($path, $content) ?: throw new \RuntimeException("Écriture impossible : {$path}");
        $export->update(['status' => ReportExport::READY, 'path' => $path, 'error' => null, 'with_costs' => $user->can('marges.voir')]);
    }

    public function failed(?Throwable $e): void
    {
        ReportExport::whereKey($this->exportId)->where('status', ReportExport::PENDING)
            ->update(['status' => ReportExport::FAILED, 'error' => 'La préparation a échoué. Relancez-la ; si cela recommence, réduisez la période.']);
    }
}
