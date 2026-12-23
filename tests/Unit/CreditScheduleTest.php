<?php

namespace Tests\Unit;

use App\Enums\CreditRhythm;
use App\Support\CreditSchedule;
use Carbon\CarbonImmutable;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class CreditScheduleTest extends TestCase
{
    /** @return array<string, array{CreditRhythm, int, string, string, int, int}> */
    public static function rhythms(): array
    {
        return [
            'journalier' => [CreditRhythm::Journalier, 87, '2026-12-27', '2027-03-23', 1035, 990],
            'hebdomadaire' => [CreditRhythm::Hebdomadaire, 12, '2026-12-30', '2027-03-17', 7500, 7500],
            'mensuel' => [CreditRhythm::Mensuel, 3, '2027-01-23', '2027-03-23', 30000, 30000],
        ];
    }

    #[DataProvider('rhythms')]
    public function test_echeancier_du_design(CreditRhythm $rhythm, int $count, string $first, string $last, int $minimum, int $lastAmount): void
    {
        $dates = CreditSchedule::dates(CarbonImmutable::parse('2026-12-23 18:40'), $rhythm, 3, 3);
        $this->assertCount($count, $dates);
        $this->assertSame($minimum, CreditSchedule::minimum(90000, $count));

        $lines = CreditSchedule::build(90000, $minimum, $dates);
        $this->assertCount($count, $lines);
        $this->assertSame($first, $lines[0]['due_on']->toDateString());
        $this->assertSame($last, end($lines)['due_on']->toDateString());
        $this->assertSame($lastAmount, end($lines)['amount']);
        $this->assertSame(90000, array_sum(array_column($lines, 'amount')));
    }

    public function test_treize_semaines_quand_le_calendrier_le_permet(): void
    {
        $this->assertCount(13, CreditSchedule::dates(CarbonImmutable::parse('2026-07-01'), CreditRhythm::Hebdomadaire, 3, 3));
    }

    public function test_fin_de_mois_sans_debordement(): void
    {
        $dates = CreditSchedule::dates(CarbonImmutable::parse('2026-12-31'), CreditRhythm::Mensuel, 3, 3);

        $this->assertSame(['2027-01-31', '2027-02-28', '2027-03-31'], array_map(fn ($d) => $d->toDateString(), $dates));
    }

    public function test_delai_plus_long_que_le_rythme(): void
    {
        $dates = CreditSchedule::dates(CarbonImmutable::parse('2026-12-23'), CreditRhythm::Hebdomadaire, 3, 7);

        $this->assertSame('2027-01-06', $dates[0]->toDateString());
    }

    public function test_petit_solde(): void
    {
        $dates = CreditSchedule::dates(CarbonImmutable::parse('2026-12-23'), CreditRhythm::Journalier, 3, 3);
        $lines = CreditSchedule::build(100, CreditSchedule::minimum(100, count($dates)), $dates);

        $this->assertCount(50, $lines);
        $this->assertSame([2], array_values(array_unique(array_column($lines, 'amount'))));
    }

    public function test_montant_plus_grand_que_le_minimum(): void
    {
        $dates = CreditSchedule::dates(CarbonImmutable::parse('2026-12-23'), CreditRhythm::Mensuel, 3, 3);

        $this->assertSame([50000, 40000], array_column(CreditSchedule::build(90000, 50000, $dates), 'amount'));
    }
}
