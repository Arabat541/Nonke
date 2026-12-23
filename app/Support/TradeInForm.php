<?php

namespace App\Support;

use App\Exceptions\StockRuleViolation;
use App\Models\DeductionRule;

/**
 * Formulaire d'état d'un téléphone repris en troc : points notés (correct, défaut léger, défaut grave), chacun avec sa
 * déduction réglable, et quatre points bloquants. La liste des points est ici, les montants dans `deduction_rules`.
 */
class TradeInForm
{
    public const GROUPS = [
        'Écran' => [
            'fissures' => 'Fissures',
            'taches' => 'Taches ou pixels morts',
            'tactile' => 'Réponse du tactile',
            'luminosite' => 'Luminosité',
        ],
        'Batterie et charge' => [
            'sante_batterie' => 'Santé de la batterie',
            'port_charge' => 'Port de charge',
            'tenue_charge' => 'Charge qui tient',
        ],
        'Boîtier, boutons, caméras' => [
            'dos_bords' => 'Dos et bords',
            'boutons' => 'Boutons',
            'cameras' => 'Caméras',
            'haut_parleur' => 'Haut-parleur',
            'micro' => 'Micro',
        ],
        'Accessoires' => [
            'chargeur' => 'Chargeur',
        ],
    ];

    /** Point => [question, refus si la réponse est « non »]. */
    public const BLOCKING = [
        'compte_libere' => ['Compte iCloud ou Google libéré', 'Troc impossible : le compte iCloud ou Google doit être libéré.'],
        'reparable' => ['Téléphone réparable', 'Troc impossible : le téléphone est trop abîmé pour être réparé.'],
        'boite_conforme' => ["Boîte d'origine présente, avec le même IMEI", "Troc impossible : il faut la boîte d'origine, avec le même IMEI que le téléphone."],
        'sans_credit' => ['Aucun crédit ni verrou chez un tiers (Easybuy…)', 'Troc impossible : le téléphone est encore à crédit chez un tiers.'],
    ];

    private const ANSWERS = ['correct' => 'Correct', 'leger' => 'Défaut léger', 'grave' => 'Défaut grave'];

    private const CHARGER = ['correct' => 'Fourni', 'leger' => "Abîmé ou pas d'origine", 'grave' => 'Absent'];

    /** @return array<string, string> point noté => libellé */
    public static function points(): array
    {
        return array_merge(...array_values(self::GROUPS));
    }

    /** @return array<string, string> réponse => libellé */
    public static function answers(string $point): array
    {
        return $point === 'chargeur' ? self::CHARGER : self::ANSWERS;
    }

    /**
     * Vérifie que tout est répondu et que rien ne bloque, puis copie la déduction du jour sur chaque réponse.
     *
     * @param  array<string, mixed>  $answers
     * @return list<array{point: string, answer: string, deduction: int}>
     */
    public static function check(array $answers): array
    {
        $amounts = DeductionRule::amounts();
        $checks = [];

        foreach (self::points() as $point => $label) {
            $answer = $answers[$point] ?? null;
            if (! is_string($answer) || ! array_key_exists($answer, self::ANSWERS)) {
                throw new StockRuleViolation(["trade.answers.$point" => "Répondez au point « {$label} »."]);
            }
            $checks[] = ['point' => $point, 'answer' => $answer, 'deduction' => $answer === 'correct' ? 0 : $amounts[$point][$answer]];
        }

        foreach (self::BLOCKING as $point => [$question, $refusal]) {
            $answer = $answers[$point] ?? null;
            if (! in_array($answer, ['oui', 'non'], true)) {
                throw new StockRuleViolation(["trade.answers.$point" => "Répondez au point « {$question} »."]);
            }
            if ($answer === 'non') {
                throw new StockRuleViolation(["trade.answers.$point" => $refusal]);
            }
            $checks[] = ['point' => $point, 'answer' => $answer, 'deduction' => 0];
        }

        return $checks;
    }

    /** @param  list<array{point: string, answer: string, deduction: int}>  $checks */
    public static function suggested(int $startingValue, array $checks): int
    {
        return max(0, $startingValue - array_sum(array_column($checks, 'deduction')));
    }

    public static function pointLabel(string $point): string
    {
        return self::points()[$point] ?? self::BLOCKING[$point][0] ?? $point;
    }

    /** « Fissures : défaut grave » pour la clé de journal « fissures.grave » ; null si ce n'est pas une déduction. */
    public static function ruleLabel(string $key): ?string
    {
        [$point, $answer] = explode('.', $key, 2) + [1 => ''];

        return isset(self::points()[$point], self::ANSWERS[$answer])
            ? self::points()[$point].' : '.mb_strtolower(self::answers($point)[$answer])
            : null;
    }
}
