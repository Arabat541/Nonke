<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\AnnouncesReplay;
use App\Jobs\GenerateReportExport;
use App\Models\ReportExport;
use App\Support\Reports\ReportFilters;
use App\Support\Reports\ReportRegistry;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** Fichiers PDF et Excel des rapports : demandés ici, préparés par GenerateReportExport. */
class ReportExportController extends Controller
{
    use AnnouncesReplay;

    public function index(Request $request): View
    {
        return view('reports.exports', ['exports' => ReportExport::where('user_id', $request->user()->id)->where('expires_at', '>', now())->latest('id')->paginate(20)]);
    }

    public function store(Request $request): RedirectResponse
    {
        $user = $request->user();
        $data = $request->validate([
            'rapport' => ['required', 'string'],
            'format' => ['required', Rule::in(array_keys(ReportExport::FORMATS))],
            'idempotency_key' => ['required', 'string', 'max:64'],
        ]);
        $report = ReportRegistry::find($data['rapport']) ?? abort(404);
        abort_unless($report->allowed($user), 403);

        $export = ReportExport::firstWhere('idempotency_key', $data['idempotency_key']);
        if (! $export) {
            $filters = ReportFilters::fromInput($report, $user, $request->post());
            $lines = array_sum(array_map(fn ($section) => $section->count(), $report->sections($filters, $user)));
            $limit = ReportExport::LIMITS[$data['format']];
            if ($lines > $limit) {
                throw ValidationException::withMessages(['format' => 'Ce rapport fait '.number_format($lines, 0, '', "\u{00A0}").' lignes : un fichier '.ReportExport::FORMATS[$data['format']]
                    .' en contient '.number_format($limit, 0, '', "\u{00A0}").' au plus. Réduisez la période ou choisissez une seule boutique'.($data['format'] === 'pdf' ? ', ou prenez Excel.' : '.')]);
            }

            // Deux envois au même instant : l'index unique garde le premier, le second le relit.
            $export = ReportExport::createOrFirst(['idempotency_key' => $data['idempotency_key']], [
                'user_id' => $user->id, 'report' => $report->key(), 'format' => $data['format'], 'filters' => $filters->toInput($report),
                'status' => ReportExport::PENDING, 'expires_at' => now()->addDays(ReportExport::DAYS_KEPT),
            ]);
        }
        abort_unless($export->user_id === $user->id, 403);

        if (! $export->wasRecentlyCreated) {
            return to_route('rapports.exports.index')->with('replayed', $this->alreadyUsed("{$export->title()} ({$export->formatLabel()}) demandé", $export->created_at));
        }
        GenerateReportExport::dispatch($export->id);

        return to_route('rapports.exports.index')->with('status', "{$export->title()} ({$export->formatLabel()}) : fichier demandé.");
    }

    public function retry(Request $request, ReportExport $export): RedirectResponse
    {
        abort_unless($export->user_id === $request->user()->id, 404);
        // La condition sur l'état évite deux tâches pour un double appui.
        if ($export->canRetry() && ReportExport::whereKey($export->id)->where('status', $export->status)->where('updated_at', $export->updated_at)
            ->update(['status' => ReportExport::PENDING, 'error' => null, 'updated_at' => now()])) {
            GenerateReportExport::dispatch($export->id);
        }

        return to_route('rapports.exports.index');
    }

    public function download(Request $request, ReportExport $export): StreamedResponse
    {
        abort_unless($export->user_id === $request->user()->id, 404);
        abort_unless($export->readableBy($request->user()), 403);
        abort_unless($export->status === ReportExport::READY && $export->expires_at->isFuture() && Storage::disk('local')->exists($export->path), 404);

        return Storage::disk('local')->download($export->path, 'nonke-'.Str::slug($export->title()).'-'.$export->created_at->format('Y-m-d').'.'.$export->format);
    }
}
