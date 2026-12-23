<?php

namespace App\Support\Reports;

use App\Models\Supplier;
use App\Models\User;
use App\Support\SupplierAccess;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/** Ce que chaque boutique doit à chaque fournisseur aujourd'hui. Total = somme du grand livre. */
class SupplierDebtReport extends Report
{
    public function key(): string
    {
        return 'dettes-fournisseurs';
    }

    public function title(): string
    {
        return 'Dettes fournisseurs';
    }

    public function description(): string
    {
        return 'Soldes, échéances à 7 et 30 jours, retards et avoirs disponibles.';
    }

    public function allowed(User $user): bool
    {
        return parent::allowed($user) && SupplierAccess::seesAmounts($user);
    }

    public function usesPeriod(): bool
    {
        return false;
    }

    public function filters(User $user, array $shopIds): array
    {
        return [
            'fournisseur' => ['label' => 'Fournisseur', 'options' => $this->suppliers($shopIds)],
            'etat' => ['label' => 'État', 'options' => ['retard' => 'En retard', 'a_payer' => 'À payer', 'avoir' => 'Avoir disponible']],
        ];
    }

    public function sections(ReportFilters $filters, User $user): array
    {
        $names = $this->shopNames();
        $suppliers = Supplier::pluck('name', 'id');
        $today = today()->toDateString();
        $rows = DB::table('supplier_ledger_entries as e')->leftJoin('purchases as p', 'p.id', '=', 'e.purchase_id')->whereIn('e.shop_id', $filters->shopIds)
            ->when($filters->value('fournisseur'), fn ($q, $id) => $q->where('e.supplier_id', $id))
            // D'abord par facture : l'ancienneté du retard ne compte que les factures encore dues.
            ->groupBy('e.shop_id', 'e.supplier_id', 'e.purchase_id', 'p.due_on')->selectRaw('e.shop_id, e.supplier_id, e.purchase_id, p.due_on, SUM(e.amount) AS amount')->get()
            ->groupBy(fn ($r) => $r->supplier_id.'-'.$r->shop_id)
            ->map(function ($lines) use ($names, $suppliers, $today, $user) {
                $open = $lines->filter(fn ($l) => $l->purchase_id !== null && $l->amount > 0);
                $late = $open->filter(fn ($l) => $l->due_on !== null && $l->due_on < $today);
                $until = fn (int $days) => (int) $open->filter(fn ($l) => $l->due_on !== null && $l->due_on >= $today && $l->due_on <= today()->addDays($days)->toDateString())->sum('amount');

                return [
                    'supplier' => $suppliers[$lines[0]->supplier_id], 'shop' => $names[$lines[0]->shop_id], 'due' => (int) $open->sum('amount'), 'late' => (int) $late->sum('amount'),
                    'days' => $late->isEmpty() ? null : (int) CarbonImmutable::parse($late->min('due_on'))->diffInDays(today()),
                    'week' => $until(7), 'month' => $until(30), 'credit' => -(int) $lines->whereNull('purchase_id')->sum('amount'),
                    'balance' => (int) $lines->sum('amount'),
                    '_url' => SupplierAccess::seesSuppliers($user) ? route('fournisseurs.show', $lines[0]->supplier_id) : null,
                ];
            })
            ->filter(fn (array $r) => match ($filters->value('etat')) {
                'retard' => $r['late'] > 0, 'a_payer' => $r['due'] > 0, 'avoir' => $r['credit'] > 0, default => $r['due'] > 0 || $r['credit'] > 0,
            })
            ->sortBy([['late', 'desc'], ['due', 'desc'], ['supplier', 'asc']])->values()->all();

        return [new Section('Comptes fournisseurs', $this->columns($filters, [
            'supplier' => ['Fournisseur', 'text'], 'shop' => ['Boutique', 'text'], 'due' => ['Reste dû', 'money'], 'late' => ['En retard', 'money'], 'days' => ['Jours de retard', 'int'],
            'week' => ['Sous 7 jours', 'money'], 'month' => ['Sous 30 jours', 'money'], 'credit' => ['Avoir disponible', 'money'], 'balance' => ['Solde', 'money'],
        ]), $rows, total: $this->sum($rows, ['due', 'late', 'week', 'month', 'credit', 'balance'], ['supplier' => 'Total']),
            note: 'Situation d\'aujourd\'hui. « Sous 30 jours » comprend les 7 premiers jours. L\'avoir d\'une boutique ne paie pas la dette d\'une autre.', empty: 'Aucune dette ni aucun avoir.')];
    }
}
