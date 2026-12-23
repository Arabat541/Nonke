<?php

namespace App\Support;

use App\Models\Setting;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Réglages communs à toutes les boutiques, modifiés par le patron.
 */
class Settings
{
    private const CACHE_KEY = 'nonke.settings';

    /**
     * Valeurs de départ (SPEC.md).
     */
    public const DEFAULTS = [
        'remise_plafond_pct' => 5,
        'credit_acompte_min_pct' => 40,
        'credit_duree_max_mois' => 3,
        'penalite_type' => 'pourcentage',
        'penalite_valeur' => 1,
        'penalite_rythme' => 'mois',
        'penalite_grace_jours' => 2,
        'penalite_plafond' => null,
        'credit_retractation_jours' => 3,
        'credit_defaut_jours' => 15,
        'credit_mise_en_demeure_jours' => 7,
        'credit_restitution_jours' => 7,
        'credit_conservation_ans' => 5,
        'credit_contact_donnees' => null,
        'credit_artci_numero' => null,
        'transfert_alerte_heures' => 24,
        'retour_fournisseur_alerte_jours' => 14,
    ];

    public function get(string $key, mixed $default = null): mixed
    {
        $all = $this->all();

        // Un réglage ajouté par une mise à jour vaut sa valeur de départ tant qu'il n'est pas enregistré.
        return array_key_exists($key, $all) ? $all[$key] : $default ?? self::DEFAULTS[$key] ?? null;
    }

    /**
     * @return array<string, mixed>
     */
    public function all(): array
    {
        return Cache::rememberForever(self::CACHE_KEY, fn () => Setting::pluck('value', 'key')->all());
    }

    public function set(string $key, mixed $value): void
    {
        $this->setMany([$key => $value]);
    }

    /**
     * Enregistre plusieurs réglages et journalise, en une ligne, ceux qui ont changé (avant / après).
     *
     * @param  array<string, mixed>  $values
     */
    public function setMany(array $values): void
    {
        $current = $this->all();
        $changed = array_filter(
            $values,
            fn ($value, $key) => ! array_key_exists($key, $current) || $current[$key] !== $value,
            ARRAY_FILTER_USE_BOTH,
        );

        if ($changed === []) {
            return;
        }

        DB::transaction(function () use ($changed, $current) {
            foreach ($changed as $key => $value) {
                Setting::updateOrCreate(['key' => $key], ['value' => $value]);
            }

            activity('reglages')
                ->tap(fn ($activity) => $activity->shop_id = null) // commun à toutes les boutiques
                ->withProperties([
                    'old' => array_map(fn ($key) => $current[$key] ?? null, array_combine(array_keys($changed), array_keys($changed))),
                    'attributes' => $changed,
                ])
                ->log('Réglages modifiés');
        });

        Cache::forget(self::CACHE_KEY);
    }
}
