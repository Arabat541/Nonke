<?php

namespace App\Exports;

use App\Support\Reports\Section;
use Maatwebsite\Excel\Concerns\WithMultipleSheets;

/** Classeur d'un rapport : une feuille par tableau. */
class ReportWorkbook implements WithMultipleSheets
{
    /** @param  list<string>  $header @param  list<Section>  $sections */
    public function __construct(private readonly string $title, private readonly array $header, private readonly array $sections) {}

    public function sheets(): array
    {
        return array_map(fn (Section $section, int $n) => new ReportSheet($this->title, $this->header, $section, $n + 1), $this->sections, array_keys($this->sections));
    }
}
