<?php

namespace App\Support\Reports;

/**
 * Géométrie d'un graphique SVG (barres empilées ou courbes), un seul axe. Calcul pur : la vue ne fait que dessiner.
 * Une valeur null laisse un trou dans une courbe.
 */
class Chart
{
    public const COLORS = ['#1D4ED8', '#eb6834', '#1baf7a'];

    public const WIDTH = 360;

    public const HEIGHT = 170;

    private const LEFT = 44;

    private const RIGHT = 8;

    private const TOP = 8;

    private const BOTTOM = 22;

    /** @var list<array{value: float, y: float, label: string}> */
    public readonly array $ticks;

    private readonly float $min;

    private readonly float $max;

    private readonly float $slot;

    /**
     * @param  list<string>  $labels
     * @param  list<array{name: string, values: list<int|float|null>}>  $series
     */
    public function __construct(public readonly array $labels, public readonly array $series, public readonly string $type, public readonly bool $bars = false)
    {
        $values = $bars
            ? array_merge(...array_map(fn ($i) => [array_sum(array_map(fn ($s) => max(0, $s['values'][$i] ?? 0), $series)), array_sum(array_map(fn ($s) => min(0, $s['values'][$i] ?? 0), $series))], array_keys($labels)))
            : array_filter(array_merge(...array_column($series, 'values')), fn ($v) => $v !== null);
        [$low, $high] = [min(0, ...$values, ...[0]), max(0, ...$values, ...[0])];
        $step = self::niceStep(($high - $low) ?: 1, in_array($type, ['money', 'int'], true));
        $this->min = floor($low / $step) * $step;
        $this->max = max(ceil($high / $step) * $step, $this->min + $step);
        $this->slot = (self::WIDTH - self::LEFT - self::RIGHT) / max(1, count($labels));

        $ticks = [];
        for ($i = 0, $n = (int) round(($this->max - $this->min) / $step); $i <= $n; $i++) {
            $value = $this->min + $i * $step;
            $ticks[] = ['value' => $value, 'y' => $this->y($value), 'label' => self::compact($value).($type === 'percent' ? ' %' : '')];
        }
        $this->ticks = $ticks;
    }

    public function x(int $i): float
    {
        return round(self::LEFT + ($i + 0.5) * $this->slot, 1);
    }

    public function y(float $value): float
    {
        return round(self::TOP + ($this->max - $value) / ($this->max - $this->min) * (self::HEIGHT - self::TOP - self::BOTTOM), 1);
    }

    public function slot(): float
    {
        return round($this->slot, 2);
    }

    /** Barres d'un pas, empilées depuis 0, avec 2 px d'air entre deux morceaux. @return list<array{path: string, color: string}> */
    public function stack(int $i): array
    {
        $width = min(24, $this->slot * 0.7);
        $left = round($this->x($i) - $width / 2, 1);
        [$up, $down, $shapes] = [0, 0, []];
        foreach ($this->series as $n => $series) {
            $value = $series['values'][$i] ?? 0;
            if (! $value) {
                continue;
            }
            $from = $value > 0 ? $up : $down;
            [$near, $far] = [$this->y($from), $this->y($from + $value)];
            $value > 0 ? $up += $value : $down += $value;
            $near += $from !== 0 ? ($value > 0 ? -2 : 2) : 0;
            if (($value > 0 && $far >= $near) || ($value < 0 && $far <= $near)) {
                $far = $near + ($value > 0 ? -1 : 1);
            }
            $shapes[] = ['near' => $near, 'far' => $far, 'color' => self::COLORS[$n], 'side' => $value > 0 ? 1 : -1];
        }

        return array_map(function (array $shape, int $k) use ($shapes, $left, $width) {
            // Bout arrondi seulement à l'extrémité de la barre, base droite.
            $last = array_filter(array_slice($shapes, $k + 1), fn ($s) => $s['side'] === $shape['side']) === [];
            $r = $last ? min(4, abs($shape['near'] - $shape['far']), $width / 2) : 0;
            $d = $shape['side'] * $r;
            $right = round($left + $width, 1);

            return ['color' => $shape['color'], 'path' => "M{$left} {$shape['near']}V".($shape['far'] + $d)."Q{$left} {$shape['far']} ".($left + $r)." {$shape['far']}H".($right - $r)
                ."Q{$right} {$shape['far']} {$right} ".($shape['far'] + $d)."V{$shape['near']}Z"];
        }, $shapes, array_keys($shapes));
    }

    /** Tracé d'une courbe ; une valeur absente la coupe. */
    public function line(int $n): string
    {
        [$path, $pen] = ['', 'M'];
        foreach ($this->series[$n]['values'] as $i => $value) {
            if ($value === null) {
                $pen = 'M';

                continue;
            }
            $path .= $pen.$this->x($i).' '.$this->y($value);
            $pen = 'L';
        }

        return $path;
    }

    /** Pas dont le nom s'écrit sous l'axe : quatre au plus, le dernier toujours. @return list<int> */
    public function labelled(): array
    {
        $last = count($this->labels) - 1;
        $every = max(1, (int) ceil(($last + 1) / 4));

        return array_values(array_filter(array_keys($this->labels), fn (int $i) => ($last - $i) % $every === 0));
    }

    /** Valeurs lisibles, pas par pas puis série par série. @return list<list<string>> */
    public function texts(): array
    {
        return array_map(fn (int $i) => array_map(fn ($s) => Section::format($s['values'][$i] ?? null, $this->type), $this->series), array_keys($this->labels));
    }

    private static function niceStep(float $range, bool $whole): float
    {
        $raw = $range / 4;
        $unit = 10 ** floor(log10($raw));
        $step = $unit * match (true) {
            $raw / $unit <= 1 => 1, $raw / $unit <= 2 => 2, $raw / $unit <= 5 => 5, default => 10
        };

        return $whole ? max(1, $step) : $step;
    }

    private static function compact(float $value): string
    {
        [$n, $unit] = match (true) {
            abs($value) >= 1e6 => [$value / 1e6, "\u{00A0}M"], abs($value) >= 10000 => [$value / 1000, "\u{00A0}k"], default => [$value, '']
        };

        return str_replace('.', ',', (string) round($n, 2)).$unit;
    }
}
