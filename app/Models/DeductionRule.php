<?php

namespace App\Models;

use App\Support\TradeInForm;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

/** Déduction du formulaire d'état, commune à toutes les boutiques et réglée par le patron. */
class DeductionRule extends Model
{
    public const DEFECTS = ['leger', 'grave'];

    protected $fillable = ['point', 'answer', 'amount'];

    protected function casts(): array
    {
        return ['amount' => 'integer'];
    }

    /**
     * Tous les montants, 0 pour une ligne jamais réglée.
     *
     * @return array<string, array{leger: int, grave: int}>
     */
    public static function amounts(): array
    {
        $amounts = array_fill_keys(array_keys(TradeInForm::points()), array_fill_keys(self::DEFECTS, 0));

        foreach (self::all() as $rule) {
            if (isset($amounts[$rule->point][$rule->answer])) {
                $amounts[$rule->point][$rule->answer] = $rule->amount;
            }
        }

        return $amounts;
    }

    /**
     * Enregistre les montants donnés et journalise, en une ligne, ceux qui ont changé (avant / après).
     *
     * @param  array<string, array<string, int>>  $values
     */
    public static function setMany(array $values): void
    {
        DB::transaction(function () use ($values) {
            $current = self::amounts();
            $old = [];
            $new = [];
            foreach ($current as $point => $answers) {
                foreach ($answers as $answer => $amount) {
                    $value = (int) ($values[$point][$answer] ?? $amount);
                    if ($value === $amount) {
                        continue;
                    }
                    self::updateOrCreate(['point' => $point, 'answer' => $answer], ['amount' => $value]);
                    $old["$point.$answer"] = $amount;
                    $new["$point.$answer"] = $value;
                }
            }

            if ($new !== []) {
                activity('reglages')
                    ->tap(fn ($activity) => $activity->shop_id = null) // commun à toutes les boutiques
                    ->withProperties(['old' => $old, 'attributes' => $new])
                    ->log('Déductions du troc modifiées');
            }
        });
    }
}
