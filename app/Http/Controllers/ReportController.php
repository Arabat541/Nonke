<?php

namespace App\Http\Controllers;

use App\Models\Shop;
use App\Support\Reports\Report;
use App\Support\Reports\ReportFilters;
use App\Support\Reports\ReportRegistry;
use App\Support\Reports\TrendReport;
use Illuminate\Contracts\View\View;
use Illuminate\Http\Request;

class ReportController extends Controller
{
    public function index(Request $request): View
    {
        return view('reports.index', ['reports' => ReportRegistry::for($request->user())]);
    }

    public function show(Request $request, string $report): View
    {
        $user = $request->user();
        $report = ReportRegistry::find($report) ?? abort(404);
        abort_unless($report->allowed($user), 403);

        $filters = ReportFilters::fromInput($report, $user, $request->query());
        $data = compact('report', 'filters') + ['shops' => Shop::findMany(ReportFilters::shopsOf($user))->mapWithKeys(fn (Shop $s) => [$s->id => $s->displayName()])->all()];

        if ($report instanceof TrendReport) {
            $trend = $report->trend($filters);

            return view('reports.trend', $data + [
                'trend' => $trend, 'tables' => $report->tables($trend),
                'readable' => array_map(fn (Report $r) => $r->key(), ReportRegistry::for($user)),
                'links' => ['boutiques' => $filters->shopIds, 'du' => $trend->period->from->toDateString(), 'au' => $trend->period->to->toDateString()],
            ]);
        }

        return view('reports.show', $data + ['sections' => $report->sections($filters, $user)]);
    }
}
