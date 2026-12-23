<?php

namespace App\Exports;

use App\Support\Reports\Section;
use Carbon\CarbonImmutable;
use Generator;
use Maatwebsite\Excel\Concerns\FromGenerator;
use Maatwebsite\Excel\Concerns\WithColumnFormatting;
use Maatwebsite\Excel\Concerns\WithColumnWidths;
use Maatwebsite\Excel\Concerns\WithCustomValueBinder;
use Maatwebsite\Excel\Concerns\WithStrictNullComparison;
use Maatwebsite\Excel\Concerns\WithStyles;
use Maatwebsite\Excel\Concerns\WithTitle;
use PhpOffice\PhpSpreadsheet\Cell\Cell;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Shared\Date;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

/** Un tableau : en-tête du rapport, colonnes, lignes, total. Montants en nombres, dates en dates, textes jamais en formules. */
class ReportSheet implements FromGenerator, WithColumnFormatting, WithColumnWidths, WithCustomValueBinder, WithStrictNullComparison, WithStyles, WithTitle
{
    private const FORMATS = ['money' => '#,##0', 'int' => '#,##0', 'percent' => '0.0" %"', 'date' => 'dd/mm/yyyy', 'datetime' => 'dd/mm/yyyy hh:mm'];

    private const WIDTHS = ['text' => 26, 'money' => 16, 'int' => 12, 'percent' => 12, 'date' => 12, 'datetime' => 17];

    /** @param  list<string>  $header */
    public function __construct(private readonly string $report, private readonly array $header, private readonly Section $section, private readonly int $position) {}

    public function title(): string
    {
        return mb_substr($this->position.'. '.str_replace(['[', ']', ':', '*', '?', '/', '\\', "'"], ' ', $this->section->title), 0, 31);
    }

    public function generator(): Generator
    {
        foreach ([$this->report, $this->section->title, ...$this->header, ...array_filter([$this->section->note])] as $line) {
            yield [$line];
        }
        yield array_map(fn (array $column) => $column[0].($column[1] === 'money' ? ' (FCFA)' : ''), array_values($this->section->columns));

        foreach ($this->section->rows() as $row) {
            yield $this->cells($row);
        }
        if ($this->section->count() === 0) {
            yield [$this->section->empty];
        } elseif ($this->section->total) {
            yield $this->cells($this->section->total, true);
        }
    }

    private function cells(array $row, bool $total = false): array
    {
        $cells = [];
        foreach ($this->section->columns as $key => [, $type]) {
            $value = $row[$key] ?? null;
            $cells[] = match (true) {
                $value === null || $value === '' => null,
                $type === 'money', $type === 'int' => (int) $value,
                $type === 'percent' => round((float) $value, 1),
                $type === 'date' && ! $total => Date::PHPToExcel(CarbonImmutable::parse($value)->startOfDay()),
                $type === 'datetime' && ! $total => Date::PHPToExcel(CarbonImmutable::parse($value)),
                default => (string) $value,
            };
        }

        return $cells;
    }

    /** Un nom qui commence par « = » reste un nom. */
    public function bindValue(Cell $cell, $value): bool
    {
        $cell->setValueExplicit($value, is_string($value) ? DataType::TYPE_STRING : ($value === null ? DataType::TYPE_NULL : DataType::TYPE_NUMERIC));

        return true;
    }

    public function columnFormats(): array
    {
        return array_filter($this->byColumn(fn ($type) => self::FORMATS[$type] ?? null));
    }

    public function columnWidths(): array
    {
        return $this->byColumn(fn ($type) => self::WIDTHS[$type]);
    }

    public function styles(Worksheet $sheet): array
    {
        $head = 2 + count($this->header) + ($this->section->note ? 1 : 0) + 1;
        $bold = ['font' => ['bold' => true]];

        return [1 => ['font' => ['bold' => true, 'size' => 14]], 2 => $bold, $head => $bold]
            + ($this->section->total && $this->section->count() > 0 ? [$head + $this->section->count() + 1 => $bold] : []);
    }

    private function byColumn(callable $value): array
    {
        $result = [];
        foreach (array_values($this->section->columns) as $i => [, $type]) {
            $result[Coordinate::stringFromColumnIndex($i + 1)] = $value($type);
        }

        return $result;
    }
}
