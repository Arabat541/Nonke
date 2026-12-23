<?php

namespace App\Support\Reports;

use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Contracts\Database\Query\Builder;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;

/**
 * Tableau d'un rapport, lu à l'identique par l'écran, le PDF et l'Excel.
 *
 * Colonnes : clé => [libellé, type], type parmi text, money, int, percent, date, datetime. Lignes : clé => valeur brute,
 * plus `_url` (lien à l'écran). Source : une liste, ou une requête triée avec $map qui transforme un paquet de lignes.
 */
class Section
{
    /** Nombre de lignes ; donné par le rapport s'il l'a déjà compté. */
    private ?int $count;

    /**
     * @param  array<string, array{0: string, 1: string}>  $columns
     * @param  list<array<string, mixed>>|Builder  $source
     * @param  ?Closure(Collection): iterable<array<string, mixed>>  $map
     * @param  ?array<string, mixed>  $total  ligne de total
     */
    public function __construct(
        public readonly string $title,
        public readonly array $columns,
        private readonly array|Builder $source,
        private readonly ?Closure $map = null,
        public readonly ?array $total = null,
        public readonly ?string $note = null,
        public readonly string $empty = 'Rien à afficher.',
        ?int $count = null,
    ) {
        $this->count = $count;
    }

    public function count(): int
    {
        return $this->count ??= is_array($this->source) ? count($this->source) : $this->source->clone()->reorder()->count();
    }

    /** Page de l'écran ; $name distingue les tableaux d'un même rapport dans l'URL. */
    public function page(int $perPage, string $name): LengthAwarePaginator
    {
        $page = max(1, LengthAwarePaginator::resolveCurrentPage($name));

        return (new LengthAwarePaginator(iterator_to_array($this->slice(($page - 1) * $perPage, $perPage), false), $this->count(), $perPage, $page, [
            'path' => LengthAwarePaginator::resolveCurrentPath(), 'pageName' => $name,
        ]))->withQueryString();
    }

    /** Toutes les lignes, par paquets. */
    public function rows(): iterable
    {
        for ($offset = 0, $count = $this->count(); $offset < $count; $offset += 1000) {
            yield from $this->slice($offset, 1000);
        }
    }

    private function slice(int $offset, int $limit): iterable
    {
        if (is_array($this->source)) {
            yield from array_slice($this->source, $offset, $limit);

            return;
        }

        $rows = $this->source->clone()->offset($offset)->limit($limit)->get();
        yield from $this->map ? ($this->map)($rows) : $rows->map(fn ($row) => (array) $row);
    }

    /** Valeur affichée d'une cellule ; null se montre par un tiret. */
    public static function format(mixed $value, string $type): string
    {
        if ($value === null || $value === '') {
            return '–';
        }

        return match ($type) {
            'money' => fcfa((int) $value),
            'int' => number_format((int) $value, 0, '', "\u{00A0}"),
            'percent' => str_replace('.', ',', (string) round((float) $value, 1))."\u{00A0}%",
            'date' => CarbonImmutable::parse($value)->format('d/m/Y'),
            'datetime' => CarbonImmutable::parse($value)->format('d/m/Y H:i'),
            default => (string) $value,
        };
    }
}
