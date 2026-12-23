<?php

namespace App\Support;

use App\Enums\AfterSaleStatus;
use App\Enums\CashBucket;
use App\Enums\CashPlace;
use App\Enums\DeviceCondition;
use App\Enums\DeviceStatus;
use App\Enums\ExpenseRhythm;
use App\Enums\SupplierPaymentSource;
use App\Models\PhoneModel;
use App\Models\Shop;
use Illuminate\Support\Carbon;

/**
 * Rend lisibles les lignes du journal : libellés français des champs et des valeurs.
 */
class ActivityPresenter
{
    public const LOG_NAMES = [
        'boutiques' => 'Boutiques',
        'comptes' => 'Comptes',
        'droits' => 'Droits',
        'reglages' => 'Réglages',
        'connexion' => 'Connexions',
        'contexte' => 'Boutique consultée',
        'catalogue' => 'Catalogue',
        'prix' => 'Prix de vente',
        'stock' => 'Stock',
        'transfert' => 'Transferts',
        'inventaire' => 'Inventaires',
        'vente' => 'Ventes',
        'credit' => 'Crédits',
        'client' => 'Clients',
        'caisse' => 'Caisse',
        'sav' => 'SAV',
        'fournisseur' => 'Fournisseurs',
    ];

    private const FIELDS = [
        'name' => 'Nom', 'city' => 'Ville', 'address' => 'Adresse', 'phone' => 'Téléphone',
        'phone_1' => 'Numéro principal', 'phone_2' => 'Second numéro', 'email' => 'E-mail',
        'receipt_prefix' => 'Préfixe des reçus', 'thermal_printer' => 'Imprimante de tickets',
        'a5_printer' => 'Imprimante A5', 'logo_path' => 'Logo', 'is_active' => 'Actif',
        'shop_id' => 'Boutique', 'brand' => 'Marque', 'category' => 'Catégorie',
        'remise_plafond_pct' => 'Plafond de remise (%)', 'credit_acompte_min_pct' => 'Acompte minimum (%)',
        'credit_duree_max_mois' => 'Durée maximale du crédit (mois)', 'penalite_type' => 'Type de pénalité',
        'penalite_valeur' => 'Valeur de la pénalité', 'penalite_rythme' => 'Rythme de la pénalité',
        'penalite_grace_jours' => 'Délai de grâce (jours)', 'penalite_plafond' => 'Plafond de la pénalité (FCFA)',
        'credit_retractation_jours' => 'Délai de rétractation (jours)', 'credit_defaut_jours' => 'Défaut après (jours de retard)',
        'credit_mise_en_demeure_jours' => 'Délai de mise en demeure (jours)',
        'credit_conservation_ans' => 'Conservation des données (ans)', 'credit_contact_donnees' => 'Contact données personnelles',
        'credit_artci_numero' => 'Numéro ARTCI', 'rccm' => 'Numéro RCCM', 'tax_number' => 'Compte contribuable',
        'mobile_money_phone' => 'Numéro mobile money',
        'transfert_alerte_heures' => 'Alerte des transferts (heures)', 'retour_fournisseur_alerte_jours' => 'Alerte des retours fournisseur (jours)',
        'stock_dormant_jours' => 'Stock dormant après (jours)',
        'sale_price' => 'Prix de vente', 'alert_threshold' => "Seuil d'alerte", 'imei' => 'IMEI',
        'phone_model_id' => 'Modèle', 'condition' => 'État', 'storage' => 'Capacité', 'color' => 'Couleur',
        'acquisition_cost' => "Prix d'achat", 'repair_cost' => 'Coût de réparation', 'status' => 'Statut', 'archived_at' => 'Archivé le',
        'contact_name' => 'Personne à contacter', 'phone2' => 'Second téléphone', 'note' => 'Note',
        'payment_terms_days' => 'Délai de paiement (jours)', 'warranty_days' => 'Garantie (jours)',
    ];

    /** Résultats d'inventaire : singulier, pluriel. */
    private const GAPS = [
        'perdu' => ['perdu', 'perdus'], 'retrouve' => ['retrouvé', 'retrouvés'],
        'ajuste' => ['ajusté', 'ajustés'], 'inconnu' => ['IMEI inconnu', 'IMEI inconnus'],
        'sorti' => ['sorti sans effet', 'sortis sans effet'], 'non_verifie' => ['non vérifié', 'non vérifiés'],
    ];

    private const MONEY = ['sale_price', 'acquisition_cost', 'average_cost', 'repair_cost'];

    private const EVENTS = ['created' => 'Création', 'updated' => 'Modification', 'deleted' => 'Suppression'];

    public static function logName(?string $name): string
    {
        return self::LOG_NAMES[$name] ?? (string) $name;
    }

    /**
     * « Boutiques : Modification » pour un événement de modèle ; la phrase seule sinon (« Connexion réussie »).
     */
    public static function headline(?string $logName, string $description, ?string $event): string
    {
        $event = self::EVENTS[$description] ?? null;

        return $event ? self::logName($logName).' : '.$event : $description;
    }

    /**
     * Lignes « champ : avant → après ». Pour les droits, liste des droits ajoutés et retirés.
     * $shopId : boutique de l'entrée ; le compte fournisseur d'une autre boutique est alors nommé.
     *
     * @return list<array{label: string, old: string, new: string}>
     */
    public static function changes(?string $logName, array $properties, ?int $shopId = null): array
    {
        $old = $properties['old'] ?? [];
        $new = $properties['attributes'] ?? [];

        if ($logName === 'droits') {
            $labels = config('nonke_permissions.labels');
            $added = array_values(array_diff($new, $old));
            $removed = array_values(array_diff($old, $new));

            return array_merge(
                array_map(fn ($p) => ['label' => 'Droit ajouté', 'old' => '', 'new' => $labels[$p] ?? $p], $added),
                array_map(fn ($p) => ['label' => 'Droit retiré', 'old' => $labels[$p] ?? $p, 'new' => ''], $removed),
            );
        }

        if ($logName === 'connexion' && isset($properties['identifiant'])) {
            return [['label' => 'Numéro saisi', 'old' => '', 'new' => Phone::format($properties['identifiant'])]];
        }

        if ($logName === 'transfert' || $logName === 'inventaire') {
            return self::documentRows($properties);
        }

        if ($logName === 'vente') {
            return self::saleRows($properties);
        }

        if ($logName === 'credit') {
            return self::creditRows($properties);
        }

        if ($logName === 'caisse') {
            return self::cashRows($properties);
        }

        if ($logName === 'sav') {
            return self::afterSaleRows($properties);
        }

        // Paiements et retours ; une fiche créée ou modifiée suit la règle générale, avec les champs avant et après.
        if ($logName === 'fournisseur' && ! isset($properties['attributes'])) {
            return self::supplierRows($properties, $shopId);
        }

        $rows = [];
        foreach ($new as $key => $value) {
            $rows[] = [
                'label' => self::FIELDS[$key] ?? TradeInForm::ruleLabel($key) ?? $key,
                'old' => isset($old[$key]) && $old[$key] !== '' ? self::value($key, $old[$key]) : '',
                'new' => self::value($key, $value),
            ];
        }

        return $rows;
    }

    /**
     * Transferts et inventaires : numéro, destination, note, motif, écarts.
     *
     * @return list<array{label: string, old: string, new: string}>
     */
    private static function documentRows(array $properties): array
    {
        $rows = [];
        $add = function (string $label, ?string $value) use (&$rows): void {
            if ($value !== null && $value !== '') {
                $rows[] = ['label' => $label, 'old' => '', 'new' => $value];
            }
        };

        $add('Transfert', $properties['number'] ?? null);
        $add('Destination', isset($properties['to_shop_id']) ? self::value('shop_id', $properties['to_shop_id']) : null);
        $add('Note', $properties['note'] ?? null);
        $add('Motif', $properties['reason'] ?? null);

        if (! empty($properties['gaps'])) {
            $add('Écarts', collect($properties['gaps'])
                ->map(fn (int $n, string $outcome) => $n.' '.(self::GAPS[$outcome][$n > 1 ? 1 : 0] ?? $outcome))
                ->implode(', '));
        }

        return $rows;
    }

    /**
     * Ventes : numéro, montants de remise (avant → après si modifiée), motif, remboursement, note.
     *
     * @return list<array{label: string, old: string, new: string}>
     */
    private static function saleRows(array $properties): array
    {
        $rows = [];
        $add = function (string $label, ?string $value, string $old = '') use (&$rows): void {
            if ($value !== null && $value !== '') {
                $rows[] = ['label' => $label, 'old' => $old, 'new' => $value];
            }
        };

        $add('Vente', $properties['number'] ?? null);
        if (isset($properties['before'], $properties['after'])) {
            $add('Remise', fcfa((int) $properties['after']), fcfa((int) $properties['before']));
        } elseif (isset($properties['amount'])) {
            $add('Remise', fcfa((int) $properties['amount']).(isset($properties['percentage']) ? ' ('.$properties['percentage'].' %)' : ''));
        }
        if (isset($properties['trade_in_price'])) {
            $add('Prix de reprise', fcfa((int) $properties['trade_in_price']), isset($properties['trade_in_before']) ? fcfa((int) $properties['trade_in_before']) : '');
            $add('Prix suggéré', isset($properties['suggested_price']) ? fcfa((int) $properties['suggested_price']) : null);
        }
        $add('Ancien téléphone rendu', isset($properties['traded_imei']) ? 'IMEI '.$properties['traded_imei'] : null);
        $add('Motif', $properties['reason'] ?? null);
        $add('Note', $properties['note'] ?? null);
        $add('Remboursé', isset($properties['refunded']) ? fcfa((int) $properties['refunded']) : null);

        return $rows;
    }

    /**
     * Crédits : contrat, prix et acompte (avant → après si le contrat est refait), paiement, pénalité réduite, motif.
     *
     * @return list<array{label: string, old: string, new: string}>
     */
    private static function creditRows(array $properties): array
    {
        $rows = [];
        $add = function (string $label, ?string $value, string $old = '') use (&$rows): void {
            if ($value !== null && $value !== '') {
                $rows[] = ['label' => $label, 'old' => $old === $value ? '' : $old, 'new' => $value];
            }
        };
        $money = fn (string $key) => isset($properties[$key]) ? fcfa((int) $properties[$key]) : null;

        $add('Client', $properties['customer'] ?? null);
        $add('Contrat', $properties['number'] ?? null);
        $add('Prix total', $money('total'), $money('total_before') ?? '');
        $add('Acompte', $money('deposit'), $money('deposit_before') ?? '');
        $add('Reçu', $properties['receipt'] ?? null);
        $add('Montant', $money('amount'));
        $add('Dont pénalité', ! empty($properties['penalty']) ? $money('penalty') : null);
        $add('Reste à payer', $money('balance'));
        if (isset($properties['position'])) {
            $add("Pénalité de l'échéance {$properties['position']}", $money('after'), $money('before') ?? '');
        }
        $add('Lieu', isset($properties['place']) ? CashPlace::tryFrom($properties['place'])?->label() : null);
        $add('Motif', $properties['reason'] ?? null);
        $add('Note', $properties['note'] ?? null);

        return $rows;
    }

    /**
     * Caisse : lieu, moyen, montant, montants par poche (calculé, compté, collecté, écarts), motif, note.
     *
     * @return list<array{label: string, old: string, new: string}>
     */
    private static function cashRows(array $properties): array
    {
        $rows = [];
        $add = function (string $label, ?string $value) use (&$rows): void {
            if ($value !== null && $value !== '') {
                $rows[] = ['label' => $label, 'old' => '', 'new' => $value];
            }
        };
        $pockets = fn (?array $amounts, bool $skipZero = false) => collect($amounts ?? [])
            ->reject(fn ($amount) => $skipZero && (int) $amount === 0)
            ->map(fn ($amount, string $key) => (CashBucket::tryFrom($key)?->label() ?? $key).' '.fcfa((int) $amount))
            ->implode(', ');

        $add('Recomptage', ! empty($properties['recount']) ? 'Oui' : null);
        $add('Lieu', isset($properties['place']) ? (CashPlace::tryFrom($properties['place'])?->label() ?? $properties['place']) : null);
        $add('Moyen', isset($properties['bucket']) ? (CashBucket::tryFrom($properties['bucket'])?->label() ?? $properties['bucket']) : null);
        $add('Montant', isset($properties['amount']) ? fcfa((int) $properties['amount']) : null);
        $add('Calculé', $pockets($properties['expected'] ?? null));
        $add('Compté', $pockets($properties['counted'] ?? null));
        $add('Collecté', $pockets($properties['collected'] ?? null));
        $add('Écarts', $pockets($properties['differences'] ?? null, true));
        $add('Échéance', isset($properties['due_on']) ? date('d/m/Y', strtotime($properties['due_on'])) : null);
        $add('Motif', $properties['reason'] ?? null);
        $add('Note', $properties['note'] ?? null);

        // Création ou modification d'une dépense récurrente : valeurs avant/après.
        $labels = ['label' => 'Libellé', 'planned_amount' => 'Montant prévu', 'rhythm' => 'Rythme', 'next_due_on' => 'Prochaine échéance',
            'approvable_by_manager' => 'Approuvable par le gérant', 'active' => 'Active'];
        foreach ($properties['attributes'] ?? [] as $key => $value) {
            if (! isset($labels[$key])) {
                continue;
            }
            $format = fn ($v) => match (true) {
                $v === null || $v === '' => '',
                is_bool($v) => $v ? 'Oui' : 'Non',
                $key === 'planned_amount' => fcfa((int) $v),
                $key === 'rhythm' => ExpenseRhythm::tryFrom((string) $v)?->label() ?? (string) $v,
                $key === 'next_due_on' => date('d/m/Y', strtotime((string) $v)),
                default => (string) $v,
            };
            $rows[] = ['label' => $labels[$key], 'old' => $format($properties['old'][$key] ?? null), 'new' => $format($value)];
        }

        return $rows;
    }

    /**
     * SAV : numéro, motif, statuts avant/après, appareil rendu, remplaçant, montants, lieu et moyen.
     * Le prix de revient du remplaçant n'apparaît qu'à qui peut voir les marges.
     *
     * @return list<array{label: string, old: string, new: string}>
     */
    private static function afterSaleRows(array $properties): array
    {
        $rows = [];
        $add = function (string $label, ?string $value, string $old = '') use (&$rows): void {
            if ($value !== null && $value !== '') {
                $rows[] = ['label' => $label, 'old' => $old, 'new' => $value];
            }
        };
        $money = fn ($amount) => $amount === null ? null : fcfa((int) $amount);
        $status = fn ($value) => AfterSaleStatus::tryFrom((string) $value)?->label() ?? (string) $value;

        $add('SAV', $properties['number'] ?? null);
        $add('Vente', $properties['sale_number'] ?? null);
        $add('IMEI', $properties['imei'] ?? null);
        $add('Motif', $properties['reason'] ?? null);
        if (isset($properties['status_after'])) {
            $add('Statut', $status($properties['status_after']), isset($properties['status_before']) ? $status($properties['status_before']) : '');
        }
        $add('Note', $properties['note'] ?? null);
        $add('Coût de la réparation', $money($properties['repair_cost'] ?? null));

        if ($returned = $properties['returned'] ?? null) {
            $add('Appareil rendu', 'IMEI '.$returned['imei']);
            $add("Statut de l'appareil rendu", self::value('status', $returned['status_after'] ?? null), self::value('status', $returned['status_before'] ?? null));
            $add("État de l'appareil rendu", self::value('condition', $returned['condition_after'] ?? null), self::value('condition', $returned['condition_before'] ?? null));
            $add("Prix de l'appareil rendu", self::value('sale_price', $returned['sale_price_after'] ?? null), self::value('sale_price', $returned['sale_price_before'] ?? null));
        }
        $add('Ancien téléphone rendu', isset($properties['traded_imei']) ? 'IMEI '.$properties['traded_imei'] : null);
        if ($replacement = $properties['replacement'] ?? null) {
            $add('Remplaçant', 'IMEI '.$replacement['imei'].' · '.fcfa((int) $replacement['price']));
            if (auth()->user()?->can('marges.voir')) {
                $add('Coût du remplaçant', $money($replacement['cost'] ?? null));
            }
        }

        $add('Complément', $money($properties['complement'] ?? null));
        $add('Montant remboursé', $money($properties['amount'] ?? null));
        $add('Lieu', isset($properties['place']) ? (CashPlace::tryFrom($properties['place'])?->label() ?? $properties['place']) : null);
        $add('Moyen', isset($properties['bucket']) ? (CashBucket::tryFrom($properties['bucket'])?->label() ?? $properties['bucket']) : null);

        return $rows;
    }

    /**
     * Compte et retours fournisseur : document, articles et leur stock avant et après, paiement, motif, solde du compte.
     * La réponse du fournisseur (`outcome`) est déjà dans la phrase du journal.
     *
     * @return list<array{label: string, old: string, new: string}>
     */
    private static function supplierRows(array $properties, ?int $shopId): array
    {
        $rows = [];
        $add = function (string $label, ?string $value, string $old = '') use (&$rows): void {
            if ($value !== null && $value !== '') {
                $rows[] = ['label' => $label, 'old' => $old, 'new' => $value];
            }
        };

        $add('Fournisseur', $properties['supplier'] ?? null);
        $add('Retour', $properties['number'] ?? null);
        $add('Facture', $properties['invoice_number'] ?? null);
        // Avant → après seulement si la valeur change : un avoir ou une pièce jetée ne touche pas au stock.
        $change = fn (string $label, string $before, string $after) => $add($label, $after, $before === $after ? '' : $before);
        foreach ($properties['devices'] ?? [] as $device) {
            $change('IMEI '.$device['imei'], self::value('status', $device['status_before']), self::value('status', $device['status_after']));
        }
        foreach ($properties['accessories'] ?? [] as $line) {
            $change("{$line['accessory']} × {$line['quantity']}", $line['stock_before'].' en stock', $line['stock_after'].' en stock');
        }
        $add('Pièces jetées', ! empty($properties['scrapped']) ? 'Oui' : null);
        if ($replacement = $properties['replacement'] ?? null) {
            $add('Remplaçant', 'IMEI '.$replacement['imei'].' · '.self::value('condition', $replacement['condition']));
        }
        if (isset($properties['repair_cost_before'], $properties['repair_cost_after'])) {
            $change('Coût de réparation', fcfa((int) $properties['repair_cost_before']), fcfa((int) $properties['repair_cost_after']));
        }
        $add('Source', isset($properties['source']) ? SupplierPaymentSource::tryFrom($properties['source'])?->label() : null);
        $add('Lieu', isset($properties['place']) ? CashPlace::tryFrom($properties['place'])?->label() : null);
        $add('Moyen', isset($properties['bucket']) ? CashBucket::tryFrom($properties['bucket'])?->label() : null);
        $add('Référence', $properties['reference'] ?? null);
        $add('Montant', isset($properties['amount']) ? fcfa((int) $properties['amount']) : null);
        $add('Date du paiement', isset($properties['paid_on']) ? date('d/m/Y', strtotime($properties['paid_on'])) : null);
        $add('Motif', $properties['reason'] ?? null);
        $add('Note', $properties['note'] ?? null);
        if (isset($properties['balance_before'], $properties['balance_after'])) {
            // Les entrées d'avant cette clé n'ont pas la boutique du compte.
            $account = $properties['account_shop_id'] ?? $shopId;
            $add('Solde du compte'.($account !== $shopId ? ' de '.self::value('shop_id', $account) : ''), fcfa((int) $properties['balance_after']), fcfa((int) $properties['balance_before']));
        }

        return $rows;
    }

    private static function value(string $key, mixed $value): string
    {
        return match (true) {
            $value === null || $value === '' => '—',
            is_bool($value) => $value ? 'Oui' : 'Non',
            $key === 'shop_id' => Shop::find($value)?->displayName() ?? "#$value",
            in_array($key, self::MONEY, true) || TradeInForm::ruleLabel($key) !== null => fcfa((int) $value),
            $key === 'phone_model_id' => PhoneModel::find($value)?->label() ?? "#$value",
            $key === 'condition' => DeviceCondition::tryFrom((string) $value)?->label() ?? (string) $value,
            $key === 'status' => DeviceStatus::tryFrom((string) $value)?->label() ?? (string) $value,
            in_array($key, ['phone', 'phone2', 'phone_1', 'phone_2', 'mobile_money_phone'], true) => Phone::format((string) $value),
            $key === 'archived_at' => Carbon::parse($value)->timezone(config('app.timezone'))->format('d/m/Y H:i'),
            is_array($value) => implode(', ', $value),
            default => (string) $value,
        };
    }
}
