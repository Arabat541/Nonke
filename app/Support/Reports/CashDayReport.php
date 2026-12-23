<?php

namespace App\Support\Reports;

use App\Enums\CashBucket;
use App\Enums\CashMovementType as Type;
use App\Enums\CashPlace;
use App\Models\CashClosing;
use App\Models\CashMovement;
use App\Models\User;

/** Caisse d'un jour du calendrier : soldes, entrées et sorties, lignes, clôtures terminées ce jour. */
class CashDayReport extends Report
{
    /** Argent qui change de lieu sans entrer ni sortir. */
    private const MOVES = [Type::VersCoffre, Type::DepuisTiroir, Type::VersTiroir, Type::DepuisCoffre];

    private const GAPS = [Type::EcartCloture, Type::EcartCollecte];

    public function key(): string
    {
        return 'caisse';
    }

    public function title(): string
    {
        return 'Caisse du jour';
    }

    public function description(): string
    {
        return 'Entrées, sorties et soldes par moyen de paiement, écarts à la clôture.';
    }

    public function usesDay(): bool
    {
        return true;
    }

    public function filters(User $user, array $shopIds): array
    {
        return ['utilisateur' => ['label' => 'Utilisateur', 'options' => $this->sellers($shopIds)]];
    }

    public function sections(ReportFilters $filters, User $user): array
    {
        $userId = $filters->value('utilisateur');
        $day = [$filters->from->startOfDay(), $filters->from->endOfDay()];
        $names = $this->shopNames();
        $lines = fn () => CashMovement::withoutGlobalScopes()->whereIn('shop_id', $filters->shopIds)
            ->whereBetween('created_at', $day)->when($userId, fn ($q) => $q->where('user_id', $userId));

        $sections = [];
        // Les soldes n'auraient plus de sens avec les lignes d'une seule personne.
        if ($userId === null) {
            $sections[] = $this->balances($filters, $names);
        }

        $types = $lines()->selectRaw('type, COUNT(*) AS n, SUM(GREATEST(amount, 0)) AS plus, SUM(LEAST(amount, 0)) AS minus')
            ->groupBy('type')->toBase()->get()
            ->map(fn ($row) => ['type' => Type::from($row->type)->label(), 'count' => (int) $row->n, 'in' => (int) $row->plus, 'out' => -(int) $row->minus,
                'moves' => in_array(Type::from($row->type), [...self::MOVES, ...self::GAPS], true)])
            ->sortBy([['moves', 'asc'], ['type', 'asc']])->values();
        $real = $types->where('moves', false)->values()->all();
        $sections[] = new Section('Entrées et sorties', [
            'type' => ['Motif', 'text'], 'count' => ['Lignes', 'int'], 'in' => ['Entrées', 'money'], 'out' => ['Sorties', 'money'],
        ], $real, total: $this->sum($real, ['count', 'in', 'out'], ['type' => 'Total']), empty: 'Aucune entrée ni sortie ce jour.');

        $moves = $types->where('moves', true)->values()->all();
        if ($moves !== []) {
            $sections[] = new Section('Passages entre tiroir et coffre, et écarts', [
                'type' => ['Motif', 'text'], 'count' => ['Lignes', 'int'], 'in' => ['En plus', 'money'], 'out' => ['En moins', 'money'],
            ], $moves, note: 'Un passage déplace l\'argent de la boutique : il ne compte ni comme entrée ni comme sortie.');
        }

        if ($userId === null) {
            $sections[] = $this->closings($filters, $user, $names);
        }

        $sections[] = new Section('Détail des lignes', $this->columns($filters, [
            'at' => ['Heure', 'datetime'], 'shop' => ['Boutique', 'text'], 'type' => ['Motif', 'text'], 'reason' => ['Précision', 'text'],
            'place' => ['Lieu', 'text'], 'bucket' => ['Moyen', 'text'], 'user' => ['Par', 'text'], 'amount' => ['Montant', 'money'],
        ]), $lines()->with('user')->orderBy('id'), fn ($rows) => $rows->map(fn (CashMovement $m) => [
            'at' => $m->created_at, 'shop' => $names[$m->shop_id], 'type' => $m->type->label(), 'reason' => $m->reason,
            'place' => $m->place->label(), 'bucket' => $m->bucket->label(), 'user' => $m->user?->name, 'amount' => $m->amount,
        ]), empty: 'Aucune ligne de caisse ce jour.');

        return $sections;
    }

    private function balances(ReportFilters $filters, array $names): Section
    {
        $values = fn (array $types) => "'".implode("','", array_column($types, 'value'))."'";
        [$moves, $gaps] = [$values(self::MOVES), $values(self::GAPS)];
        $day = $filters->from->toDateTimeString();
        $flow = "type NOT IN ({$moves},{$gaps})";

        $rows = CashMovement::withoutGlobalScopes()->whereIn('shop_id', $filters->shopIds)->where('created_at', '<=', $filters->from->endOfDay())
            ->groupBy('shop_id', 'place', 'method', 'network')
            ->selectRaw("shop_id, place, method, network, SUM(CASE WHEN created_at < ? THEN amount ELSE 0 END) AS opening,
                SUM(CASE WHEN created_at >= ? AND {$flow} THEN GREATEST(amount, 0) ELSE 0 END) AS plus,
                SUM(CASE WHEN created_at >= ? AND {$flow} THEN LEAST(amount, 0) ELSE 0 END) AS minus,
                SUM(CASE WHEN created_at >= ? AND type IN ({$moves}) THEN amount ELSE 0 END) AS moved,
                SUM(CASE WHEN created_at >= ? AND type IN ({$gaps}) THEN amount ELSE 0 END) AS gap,
                SUM(amount) AS closing, MAX(created_at >= ?) AS active", array_fill(0, 6, $day))
            ->get()->filter(fn ($r) => $r->active || (int) $r->closing !== 0)
            ->sortBy(fn ($r) => [array_search($r->shop_id, $filters->shopIds, true), $r->place === CashPlace::Tiroir ? 0 : 1, array_search($r->bucket, CashBucket::cases(), true)])
            ->map(fn ($r) => [
                'shop' => $names[$r->shop_id], 'place' => $r->place->label(), 'bucket' => $r->bucket->label(), 'opening' => (int) $r->opening,
                'in' => (int) $r->plus, 'out' => -(int) $r->minus, 'moved' => (int) $r->moved, 'gap' => (int) $r->gap, 'closing' => (int) $r->closing,
            ])->values()->all();

        return new Section('Soldes', $this->columns($filters, [
            'shop' => ['Boutique', 'text'], 'place' => ['Lieu', 'text'], 'bucket' => ['Moyen', 'text'], 'opening' => ['Au début du jour', 'money'],
            'in' => ['Entrées', 'money'], 'out' => ['Sorties', 'money'], 'moved' => ['Passages', 'money'], 'gap' => ['Écarts', 'money'], 'closing' => ['À la fin', 'money'],
        ]), $rows, total: $this->sum($rows, ['opening', 'in', 'out', 'moved', 'gap', 'closing'], [count($filters->shopIds) > 1 ? 'shop' : 'place' => 'Total']),
            empty: 'Aucun argent en caisse à cette date.');
    }

    private function closings(ReportFilters $filters, User $user, array $names): Section
    {
        $rows = CashClosing::withoutGlobalScopes()->with(['counter', 'verifier', 'closer'])->whereIn('shop_id', $filters->shopIds)
            ->whereBetween('closed_at', [$filters->from->startOfDay(), $filters->from->endOfDay()])->orderBy('id')->get()
            ->map(fn (CashClosing $c) => [
                'shop' => $names[$c->shop_id], 'at' => $c->closed_at, 'expected' => array_sum($c->expected), 'counted' => array_sum($c->counted),
                'gap' => array_sum($c->differences), 'note' => $c->note, 'counter' => $c->counter?->name, 'verifier' => $c->verifier?->name,
                'closer' => $c->closer?->name, '_url' => $this->link($user, $c->shop_id, 'caisse.verifier', 'caisse.closings.show', $c->id),
            ])->all();

        return new Section('Clôtures terminées ce jour', $this->columns($filters, [
            'shop' => ['Boutique', 'text'], 'at' => ['Clôturée à', 'datetime'], 'expected' => ['Attendu', 'money'], 'counted' => ['Compté', 'money'],
            'gap' => ['Écart', 'money'], 'note' => ['Note', 'text'], 'counter' => ['Comptée par', 'text'], 'verifier' => ['Vérifiée par', 'text'],
            'closer' => ['Clôturée par', 'text'],
        ]), $rows, empty: 'Aucune clôture terminée ce jour.');
    }
}
