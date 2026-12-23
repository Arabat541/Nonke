<?php

namespace App\Support\Reports;

use App\Models\Supplier;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/** Ce que valent les achats de la période, fournisseur par fournisseur. */
class PurchaseReport extends Report
{
    public function key(): string
    {
        return 'achats-qualite';
    }

    public function title(): string
    {
        return 'Achats et qualité par fournisseur';
    }

    public function description(): string
    {
        return 'Montant acheté, appareils renvoyés, avoirs et bénéfice par fournisseur.';
    }

    public function allowed(User $user): bool
    {
        return parent::allowed($user) && $user->can('marges.voir');
    }

    public function filters(User $user, array $shopIds): array
    {
        return [
            'fournisseur' => ['label' => 'Fournisseur', 'options' => $this->suppliers($shopIds)],
            'etat' => ['label' => 'État', 'options' => ['neuf' => 'Neuf', 'occasion' => 'Occasion']],
        ];
    }

    public function sections(ReportFilters $filters, User $user): array
    {
        $condition = $filters->value('etat');
        $purchases = fn () => DB::table('purchases as p')->whereIn('p.shop_id', $filters->shopIds)
            ->whereBetween('p.purchased_on', [$filters->from->toDateString(), $filters->to->toDateString()])
            ->when($filters->value('fournisseur'), fn ($q, $id) => $q->where('p.supplier_id', $id));

        // État à l'achat : celui copié à la première vente, car un appareil rendu par un client devient « occasion ».
        $bought = "COALESCE((SELECT i.condition FROM sale_items i WHERE i.item_type = 'device' AND i.item_id = d.id AND i.purchase_id = p.id ORDER BY i.id LIMIT 1), d.condition)";
        $lines = $purchases()->join('stock_movements as m', fn ($j) => $j->on('m.document_id', '=', 'p.id')->where('m.document_type', 'purchase')->where('m.type', 'achat'))
            ->leftJoin('devices as d', fn ($j) => $j->on('d.id', '=', 'm.item_id')->where('m.item_type', 'device'))
            ->when($condition, fn ($q) => $q->where('m.item_type', 'device')->whereRaw("{$bought} = ?", [$condition]))
            ->groupBy('p.supplier_id')->selectRaw("p.supplier_id, COUNT(DISTINCT p.id) AS invoices, SUM(m.quantity * CAST(m.unit_cost AS SIGNED)) AS amount,
                SUM(m.item_type = 'device') AS phones, SUM(CASE WHEN m.item_type = 'product' THEN m.quantity ELSE 0 END) AS parts")->get()->keyBy('supplier_id');

        $returns = $purchases()->join('supplier_return_lines as l', 'l.purchase_id', '=', 'p.id')->join('supplier_returns as r', 'r.id', '=', 'l.supplier_return_id')
            ->leftJoin('devices as d', fn ($j) => $j->on('d.id', '=', 'l.item_id')->where('l.item_type', 'device'))
            ->where('r.status', '<>', 'annule')->when($condition, fn ($q) => $q->where('l.item_type', 'device')->whereRaw("{$bought} = ?", [$condition]))
            ->groupBy('p.supplier_id')->selectRaw("p.supplier_id, COUNT(DISTINCT CASE WHEN l.item_type = 'device' THEN l.item_id END) AS phones, SUM(COALESCE(l.credit_amount, 0)) AS credit")
            ->get()->keyBy('supplier_id');

        // Vendus dans n'importe quelle boutique visible : un appareil acheté ici a pu être transféré.
        $profits = ProfitEvents::query(ReportFilters::shopsOf($user))->joinSub($purchases()->select('p.id', 'p.supplier_id'), 'b', 'b.id', '=', 'e.purchase_id')
            ->when($condition, fn ($q) => $q->where('e.condition', $condition))
            ->groupBy('b.supplier_id')->selectRaw('b.supplier_id, SUM(e.units) AS units, SUM(e.revenue - e.cost) AS profit')->get()->keyBy('supplier_id');

        $names = Supplier::pluck('name', 'id');
        $rows = $lines->map(fn ($line, $id) => [
            'supplier' => $names[$id] ?? 'Sans fournisseur', 'invoices' => (int) $line->invoices, 'amount' => (int) $line->amount, 'phones' => (int) $line->phones, 'parts' => (int) $line->parts,
            'returned' => (int) ($returns[$id]->phones ?? 0), 'rate' => $line->phones > 0 ? ($returns[$id]->phones ?? 0) / $line->phones * 100 : null, 'credit' => (int) ($returns[$id]->credit ?? 0),
            'sold' => (int) ($profits[$id]->units ?? 0), 'profit' => (int) ($profits[$id]->profit ?? 0),
        ])->sortByDesc('amount')->values()->all();

        $total = $this->sum($rows, ['invoices', 'amount', 'phones', 'parts', 'returned', 'credit', 'sold', 'profit'], ['supplier' => 'Total']);
        $total['rate'] = $total['phones'] > 0 ? $total['returned'] / $total['phones'] * 100 : null;

        return [new Section('Achats de la période', [
            'supplier' => ['Fournisseur', 'text'], 'invoices' => ['Factures', 'int'], 'amount' => ['Montant acheté', 'money'], 'phones' => ['Appareils', 'int'], 'parts' => ['Accessoires', 'int'],
            'returned' => ['Renvoyés', 'int'], 'rate' => ['Taux de retour', 'percent'], 'credit' => ['Avoirs obtenus', 'money'], 'sold' => ['Déjà vendus', 'int'], 'profit' => ['Bénéfice de ces ventes', 'money'],
        ], $rows, total: $total, note: 'Les renvois, les avoirs et le bénéfice concernent les appareils achetés dans la période, même s\'ils arrivent plus tard. Le bénéfice des accessoires n\'est pas suivi par fournisseur.',
            empty: 'Aucun achat dans cette période.')];
    }
}
