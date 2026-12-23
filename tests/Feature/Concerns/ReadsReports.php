<?php

namespace Tests\Feature\Concerns;

use App\Models\User;
use App\Support\Reports\ReportFilters;
use App\Support\Reports\ReportRegistry;
use App\Support\Reports\Section;

/** Lit un rapport comme l'écran et les fichiers : par le registre, avec les filtres de l'URL. */
trait ReadsReports
{
    /** @return array<string, Section> tableaux par titre */
    protected function report(string $key, ?User $user = null, array $input = []): array
    {
        $user ??= $this->patron;
        $this->actAs($user);
        $report = ReportRegistry::find($key);
        $this->assertTrue($report->allowed($user));

        return collect($report->sections(ReportFilters::fromInput($report, $user, $input), $user))->keyBy('title')->all();
    }

    /** @return list<array<string, mixed>> */
    protected function rows(Section $section): array
    {
        return iterator_to_array($section->rows(), false);
    }
}
