<?php

namespace App\Support\Reports;

use Carbon\CarbonImmutable;

/** Période de la page Évolution : dates étudiées, dates comparées (même nombre de jours) et pas des courbes. */
class TrendPeriod
{
    public const OPTIONS = ['mois' => 'Ce mois-ci', 'mois_dernier' => 'Mois dernier', 'semaine' => 'Cette semaine', 'jours' => '30 derniers jours'];

    /** @param  list<array{label: string, from: CarbonImmutable, to: CarbonImmutable}>  $steps  du plus ancien au plus récent */
    private function __construct(
        public readonly CarbonImmutable $from,
        public readonly CarbonImmutable $to,
        public readonly CarbonImmutable $previousFrom,
        public readonly CarbonImmutable $previousTo,
        public readonly array $steps,
        public readonly string $stepName,
    ) {}

    public static function of(string $key, CarbonImmutable $today): self
    {
        $today = $today->startOfDay();

        if ($key === 'jours') {
            $from = $today->subDays(29);

            return new self($from, $today, $from->subDays(30), $from->subDay(), self::steps(30, fn (int $n) => $today->subDays($n), fn ($d) => $d, 'd/m', $today), 'Jour');
        }
        if ($key === 'semaine') {
            $from = $today->startOfWeek(CarbonImmutable::MONDAY);

            return new self($from, $today, $from->subWeek(), $today->subWeek(),
                self::steps(12, fn (int $n) => $from->subWeeks($n), fn ($d) => $d->addDays(6), 'd/m', $today), 'Semaine du');
        }

        $to = $key === 'mois_dernier' ? $today->startOfMonth()->subDay() : $today;
        $from = $to->startOfMonth();
        $previous = $from->subMonth();
        // Mois en cours : même nombre de jours, sans déborder d'un mois plus court. Mois entier : mois entier.
        $previousTo = $key === 'mois_dernier' ? $previous->endOfMonth()->startOfDay() : $previous->addDays($to->day - 1)->min($previous->endOfMonth()->startOfDay());

        return new self($from, $to, $previous, $previousTo, self::steps(12, fn (int $n) => $from->subMonths($n), fn ($d) => $d->endOfMonth()->startOfDay(), 'm/Y', $to), 'Mois');
    }

    /** @return list<array{label: string, from: CarbonImmutable, to: CarbonImmutable}> */
    private static function steps(int $count, callable $start, callable $end, string $format, CarbonImmutable $last): array
    {
        return array_map(fn (int $n) => ['label' => $start($n)->format($format), 'from' => $start($n), 'to' => $end($start($n))->min($last)], range($count - 1, 0));
    }

    public function text(): string
    {
        $span = fn (CarbonImmutable $a, CarbonImmutable $b) => 'du '.$a->format('d/m/Y').' au '.$b->format('d/m/Y');

        return ucfirst($span($this->from, $this->to)).', comparé au '.substr($span($this->previousFrom, $this->previousTo), 3);
    }
}
