<?php

namespace App\Support\Reports;

use App\Models\User;
use Carbon\CarbonImmutable;

/** Évolution de l'activité. L'écran a sa propre page (graphiques) ; ces tableaux servent aux fichiers et sous les graphiques. */
class TrendReport extends Report
{
    public function key(): string
    {
        return 'evolution';
    }

    public function title(): string
    {
        return "Évolution de l'activité";
    }

    public function description(): string
    {
        return 'Ventes, bénéfice, dettes et stock dans le temps, et ce qu\'il faut surveiller.';
    }

    public function allowed(User $user): bool
    {
        return parent::allowed($user) && $user->can('marges.voir');
    }

    public function usesPeriod(): bool
    {
        return false;
    }

    public function filters(User $user, array $shopIds): array
    {
        return ['periode' => ['label' => 'Période', 'options' => TrendPeriod::OPTIONS, 'default' => 'mois']];
    }

    public function trend(ReportFilters $filters): Trend
    {
        return new Trend($filters->shopIds, TrendPeriod::of($filters->value('periode') ?? 'mois', CarbonImmutable::today()));
    }

    public function sections(ReportFilters $filters, User $user): array
    {
        $trend = $this->trend($filters);

        return [
            new Section('À surveiller', ['text' => ['Constat', 'text']], $trend->signals, note: $trend->period->text().'.', empty: 'Rien de particulier à signaler.'),
            new Section("L'essentiel", [
                'label' => ['Chiffre', 'text'], 'value' => ['Période', 'money'], 'before' => ['Période comparée', 'money'], 'change' => ['Évolution', 'percent'], 'detail' => ['Détail', 'text'],
            ], $trend->kpis, note: 'Résultat estimé = bénéfice + pénalités encaissées − dépenses payées par la caisse, corrigé des écarts de caisse. Une dépense payée hors caisse n\'y est pas.'),
            ...array_values($this->tables($trend)),
        ];
    }

    /** @return array<string, Section> */
    public function tables(Trend $trend): array
    {
        $step = ['label' => [$trend->period->stepName, 'text']];

        return [
            'sales' => new Section('Ventes', $step + ['sales' => ['Ventes', 'money'], 'cashSales' => ['Au comptant', 'int'], 'trades' => ['Trocs', 'int'], 'credits' => ['À crédit', 'int']], $trend->steps,
                note: 'Téléphones remis dans la période, retours non retirés. Le montant des ventes, lui, les retire.'),
            'profit' => new Section('Bénéfice et dépenses', $step + ['profit' => ['Bénéfice', 'money'], 'margin' => ['Marge', 'percent'], 'expenses' => ['Dépenses', 'money'],
                'penalties' => ['Pénalités', 'money'], 'gaps' => ['Écarts de caisse', 'money'], 'result' => ['Résultat estimé', 'money']], $trend->steps),
            'income' => new Section('Argent encaissé auprès des clients', $step + ['income' => ['Encaissé, net des remboursements', 'money']], $trend->steps),
            'debts' => new Section('Dettes en fin de période', $step + ['customerDebt' => ['Clients, hors pénalités', 'money'], 'supplierDebt' => ['Fournisseurs', 'money']], $trend->steps),
            'stock' => new Section('Stock en fin de période', $step + ['stockValue' => ['Valeur du stock', 'money'], 'stockDevices' => ['Appareils', 'int'], 'stockParts' => ['Accessoires', 'int']], $trend->steps,
                note: 'Appareils présents en boutique : ni réservés, ni en transit, ni chez un fournisseur. Valeur au prix de revient, accessoires compris.'),
            'flows' => new Section('Entrées et sorties d\'appareils', $step + ['flow_entrees' => ['Achats et trocs', 'int'], 'flow_ventes' => ['Ventes, retours déduits', 'int'], 'flow_transferts' => ['Transferts', 'int'],
                'flow_fournisseurs' => ['Retours fournisseur', 'int'], 'flow_ecarts' => ['Pertes et retrouvés', 'int'], 'stockDevices' => ['Stock final', 'int']], $trend->steps),
            'models' => new Section('Les modèles qui rapportent le plus', ['model' => ['Modèle', 'text'], 'units' => ['Vendus', 'int'], 'revenue' => ['Ventes', 'money'], 'profit' => ['Bénéfice', 'money'], 'stock' => ['En stock', 'int']],
                $trend->topModels, empty: 'Aucun téléphone vendu dans la période.'),
            'dormant' => new Section('Les modèles qui dorment', ['model' => ['Modèle', 'text'], 'units' => ['Appareils', 'int'], 'value' => ['Valeur', 'money'], 'days' => ['Le plus ancien (jours)', 'int']],
                $trend->dormant, note: "En vente depuis plus de {$trend->dormantDays} jours, aujourd'hui.", empty: 'Aucun appareil ne dort.'),
            'shops' => new Section('Boutiques', $this->rankColumns('Boutique'), $trend->shops),
            'sellers' => new Section('Vendeurs', $this->rankColumns('Vendeur'), $trend->sellers, empty: 'Aucune vente.'),
            'losses' => new Section('Pertes de stock de la période', ['label' => ['Articles', 'text'], 'units' => ['Nombre', 'int'], 'value' => ['Valeur', 'money']], $trend->losses,
                note: 'Hors du résultat estimé.'),
        ];
    }

    private function rankColumns(string $name): array
    {
        return ['name' => [$name, 'text'], 'phones' => ['Téléphones', 'int'], 'revenue' => ['Ventes', 'money'], 'profit' => ['Bénéfice', 'money'], 'profitBefore' => ['Bénéfice avant', 'money'], 'change' => ['Évolution', 'percent']];
    }
}
