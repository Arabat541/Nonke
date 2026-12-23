<?php

namespace App\Support\Reports;

use App\Enums\CreditState;
use App\Enums\SaleStatus;
use App\Models\CreditPlan;
use App\Models\Customer;
use App\Models\Sale;
use App\Models\User;
use App\Support\Phone;

/** Trocs de la période, et ce que les clients doivent aujourd'hui. */
class DebtReport extends Report
{
    public function key(): string
    {
        return 'trocs-dettes';
    }

    public function title(): string
    {
        return 'Trocs et dettes';
    }

    public function description(): string
    {
        return 'Trocs de la période, dettes des clients, retards et pénalités.';
    }

    public function filters(User $user, array $shopIds): array
    {
        return [
            'client' => ['label' => 'Client (nom ou numéro)'],
            'statut' => ['label' => 'Statut du troc', 'options' => array_combine(array_column(SaleStatus::cases(), 'value'), array_map(fn ($s) => $s->label(), SaleStatus::cases()))],
            'dette' => ['label' => 'Dettes', 'options' => ['retard' => 'En retard seulement', 'defaut' => 'En défaut seulement']],
        ];
    }

    public function sections(ReportFilters $filters, User $user): array
    {
        $names = $this->shopNames();
        $customers = $filters->value('client') === null ? null : $this->matching($filters->value('client'));
        $within = [$filters->from->startOfDay(), $filters->to->endOfDay()];

        $trades = fn () => Sale::withoutGlobalScopes()->join('trade_ins', 'trade_ins.sale_id', '=', 'sales.id')->whereIn('sales.shop_id', $filters->shopIds)
            ->whereBetween('trade_ins.created_at', $within)
            ->when($customers !== null, fn ($q) => $q->whereIn('sales.customer_id', $customers))
            ->when($filters->value('statut'), fn ($q, $status) => $q->where('sales.status', $status));
        $totals = $trades()->toBase()->selectRaw('COALESCE(SUM(sales.total), 0) AS total, COALESCE(SUM(trade_ins.final_price), 0) AS final')->first();

        $debts = $this->debts($filters, $user, $customers, $names);

        return [
            new Section('Trocs de la période', $this->columns($filters, [
                'at' => ['Date', 'date'], 'shop' => ['Boutique', 'text'], 'number' => ['Reçu', 'text'], 'customer' => ['Client', 'text'], 'sold' => ['Téléphone cédé', 'text'],
                'traded' => ['Téléphone repris', 'text'], 'price' => ['Prix du cédé', 'money'], 'final' => ['Prix de reprise', 'money'], 'topup' => ['Complément', 'money'], 'status' => ['Statut', 'text'],
            ]), $trades()->with(['customer', 'items', 'tradeIn' => fn ($q) => $q->withoutGlobalScope('shop')])->select('sales.*')->orderByDesc('trade_ins.created_at')->orderByDesc('sales.id'),
                fn ($page) => $page->map(fn (Sale $s) => [
                    'at' => $s->tradeIn->created_at, 'shop' => $names[$s->shop_id], 'number' => $s->displayNumber(), 'customer' => $s->customer?->name, 'sold' => $s->items->first()?->label,
                    'traded' => $s->tradeIn->label, 'price' => $s->total, 'final' => $s->tradeIn->final_price, 'topup' => $s->amountDue(), 'status' => $s->status->label(),
                    '_url' => $this->link($user, $s->shop_id, 'ventes.vendre', 'ventes.show', $s->id),
                ]),
                total: ['at' => null, 'number' => 'Total', 'price' => (int) $totals->total, 'final' => (int) $totals->final, 'topup' => (int) $totals->total - (int) $totals->final],
                empty: 'Aucun troc dans cette période.'),
            new Section('Dettes des clients', $this->columns($filters, [
                'customer' => ['Client', 'text'], 'phone' => ['Numéro', 'text'], 'shop' => ['Boutique', 'text'], 'balance' => ['Reste sur le prix', 'money'], 'penalty' => ['Pénalités', 'money'],
                'owed' => ['Total dû', 'money'], 'overdue' => ['Dont en retard', 'money'], 'count' => ['Échéances en retard', 'int'], 'days' => ['Jours de retard', 'int'], 'notice' => ['Mise en demeure', 'date'],
            ]), $debts, total: $this->sum($debts, ['balance', 'penalty', 'owed', 'overdue', 'count'], ['customer' => 'Total']),
                note: 'Situation d\'aujourd\'hui : la période choisie ne s\'applique qu\'aux trocs.', empty: 'Aucune dette.'),
        ];
    }

    /** @return list<int> */
    private function matching(string $search): array
    {
        $digits = preg_replace('/\D/', '', $search);

        return Customer::where(fn ($q) => $q->where('name', 'like', '%'.addcslashes($search, '%_\\').'%')
            ->when(strlen($digits) >= 4, fn ($w) => $w->orWhere('phone', 'like', "%{$digits}%")))->pluck('id')->all();
    }

    /** Une ligne par client et par boutique : la dette appartient à la boutique de la vente. */
    private function debts(ReportFilters $filters, User $user, ?array $customers, array $names): array
    {
        return CreditPlan::withoutGlobalScopes()->whereIn('shop_id', $filters->shopIds)->where('state', CreditState::EnCours)
            ->when($customers !== null, fn ($q) => $q->whereIn('customer_id', $customers))
            ->with(['customer', 'installments' => fn ($q) => $q->withoutGlobalScope('shop')->with('allocations')])->get()
            ->filter(fn (CreditPlan $p) => match ($filters->value('dette')) {
                'retard' => $p->isLate(), 'defaut' => $p->isInDefault(), default => true,
            })
            ->groupBy(fn (CreditPlan $p) => $p->customer_id.'-'.$p->shop_id)
            ->map(fn ($plans) => [
                'customer' => $plans[0]->customer->name, 'phone' => Phone::format($plans[0]->customer->phone), 'shop' => $names[$plans[0]->shop_id],
                'balance' => $plans->sum(fn ($p) => $p->balance()), 'penalty' => $plans->sum(fn ($p) => $p->penaltiesDue()), 'owed' => $plans->sum(fn ($p) => $p->owed()),
                'overdue' => $plans->sum(fn ($p) => $p->overdueAmount()), 'count' => $plans->sum(fn ($p) => $p->overdue()->count()), 'days' => $plans->max(fn ($p) => $p->daysLate()),
                'notice' => $plans->filter->isInDefault()->max('formal_notice_at'),
                '_url' => $this->link($user, $plans[0]->shop_id, 'ventes.vendre', 'credits.show', $plans->sortByDesc(fn ($p) => $p->daysLate())->first()->id),
            ])->sortBy([['days', 'desc'], ['owed', 'desc'], ['customer', 'asc']])->values()->all();
    }
}
