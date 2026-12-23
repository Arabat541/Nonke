<?php

namespace Tests\Unit;

use App\Support\CreditPenalty;
use Carbon\CarbonImmutable;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class CreditPenaltyTest extends TestCase
{
    private function accrued(string $today, array $parts = [], array $terms = [], int $amount = 30000): int
    {
        return CreditPenalty::accrued($amount, CarbonImmutable::parse('2027-01-23'), $parts,
            $terms + ['type' => 'pourcentage', 'value' => 1, 'rhythm' => 'mois', 'grace' => 2, 'cap' => null], CarbonImmutable::parse($today));
    }

    /** @return array<string, array{string, int}> */
    public static function days(): array
    {
        return [
            'avant' => ['2027-01-10', 0], 'le jour même' => ['2027-01-23', 0], 'grâce' => ['2027-01-25', 0], 'après la grâce' => ['2027-01-26', 300],
            'un mois' => ['2027-02-23', 300], 'deuxième mois commencé' => ['2027-02-24', 600], 'troisième' => ['2027-03-24', 900],
        ];
    }

    #[DataProvider('days')]
    public function test_un_pour_cent_par_mois_commence(string $today, int $expected): void
    {
        $this->assertSame($expected, $this->accrued($today));
    }

    public function test_paiement_partiel_ne_baisse_que_la_suite(): void
    {
        $part = [['on' => '2027-02-01', 'principal' => 10000]];

        $this->assertSame(300, $this->accrued('2027-02-23', $part));
        $this->assertSame(500, $this->accrued('2027-02-24', $part)); // 300 + 1 % de 20 000
    }

    public function test_paye_pendant_la_grace_ou_en_entier(): void
    {
        $this->assertSame(0, $this->accrued('2027-06-01', [['on' => '2027-01-25', 'principal' => 30000]]));
        $this->assertSame(200, $this->accrued('2027-01-26', [['on' => '2027-01-25', 'principal' => 10000]]));
        $this->assertSame(300, $this->accrued('2027-06-01', [['on' => '2027-01-26', 'principal' => 30000]])); // le jour où elle s'ajoute
    }

    public function test_paiement_annule_ne_compte_plus(): void
    {
        $this->assertSame(600, $this->accrued('2027-02-24', [['on' => '2027-01-24', 'principal' => 30000], ['on' => '2027-01-24', 'principal' => -30000]]));
    }

    public function test_montant_fixe_plafond_et_autres_rythmes(): void
    {
        $this->assertSame(1000, $this->accrued('2027-02-24', [], ['type' => 'montant', 'value' => 500]));
        $this->assertSame(450, $this->accrued('2027-02-24', [], ['cap' => 450]));
        $this->assertSame(900, $this->accrued('2027-01-26', [], ['rhythm' => 'jour'])); // 3 jours commencés, comptés depuis l'échéance
        $this->assertSame(300, $this->accrued('2027-01-30', [], ['rhythm' => 'semaine']));
        $this->assertSame(600, $this->accrued('2027-01-31', [], ['rhythm' => 'semaine']));
        $this->assertSame(0, $this->accrued('2027-06-01', [], ['value' => 0]));
    }

    public function test_arrondi_au_franc_inferieur(): void
    {
        $this->assertSame(69, $this->accrued('2027-01-26', [], [], 6924));
    }
}
