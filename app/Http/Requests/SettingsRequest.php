<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class SettingsRequest extends FormRequest
{
    public function rules(): array
    {
        return [
            'remise_plafond_pct' => ['required', 'integer', 'between:0,100'],
            'credit_acompte_min_pct' => ['required', 'integer', 'between:0,100'],
            'credit_duree_max_mois' => ['required', 'integer', 'between:1,12'],
            'penalite_type' => ['required', Rule::in(['pourcentage', 'montant'])],
            'penalite_valeur' => ['required', 'integer', 'min:0', Rule::when($this->input('penalite_type') === 'pourcentage', 'max:100')],
            'penalite_rythme' => ['required', Rule::in(['jour', 'semaine', 'mois'])],
            'penalite_grace_jours' => ['required', 'integer', 'min:0', 'max:365'],
            'penalite_plafond' => ['nullable', 'integer', 'min:0'],
            // La loi fixe 3 à 7 jours après une remise immédiate.
            'credit_retractation_jours' => ['required', 'integer', 'between:3,7'],
            'credit_defaut_jours' => ['required', 'integer', 'between:1,90'],
            'credit_mise_en_demeure_jours' => ['required', 'integer', 'between:1,90'],
            'credit_restitution_jours' => ['required', 'integer', 'between:1,90'],
            'credit_conservation_ans' => ['required', 'integer', 'between:1,30'],
            'credit_contact_donnees' => ['nullable', 'string', 'max:150'],
            'credit_artci_numero' => ['nullable', 'string', 'max:60'],
            'transfert_alerte_heures' => ['required', 'integer', 'min:1', 'max:720'],
            'retour_fournisseur_alerte_jours' => ['required', 'integer', 'between:1,365'],
        ];
    }

    /**
     * Valeurs typées (entiers, null pour un plafond vide), prêtes pour Settings::setMany().
     *
     * @return array<string, mixed>
     */
    public function typed(): array
    {
        return collect($this->validated())->map(function ($value, $key) {
            if (in_array($key, ['penalite_type', 'penalite_rythme', 'credit_contact_donnees', 'credit_artci_numero'], true)) {
                return $value;
            }

            return $value === null ? null : (int) $value;
        })->all();
    }

    public function attributes(): array
    {
        return [
            'remise_plafond_pct' => 'plafond de remise',
            'credit_acompte_min_pct' => 'acompte minimum',
            'credit_duree_max_mois' => 'durée maximale du crédit',
            'penalite_type' => 'type de pénalité',
            'penalite_valeur' => 'valeur de la pénalité',
            'penalite_rythme' => 'rythme de la pénalité',
            'penalite_grace_jours' => 'délai de grâce',
            'penalite_plafond' => 'plafond de la pénalité',
            'credit_retractation_jours' => 'délai de rétractation',
            'credit_defaut_jours' => 'retard avant défaut',
            'credit_mise_en_demeure_jours' => 'délai de mise en demeure',
            'credit_restitution_jours' => 'délai de restitution',
            'credit_conservation_ans' => 'durée de conservation',
            'credit_contact_donnees' => 'contact pour les données',
            'credit_artci_numero' => 'numéro ARTCI',
            'transfert_alerte_heures' => "délai d'alerte des transferts",
            'retour_fournisseur_alerte_jours' => "délai d'alerte des retours fournisseur",
        ];
    }
}
