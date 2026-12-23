<?php

namespace App\Support\Reports;

use App\Models\Shop;
use App\Models\Supplier;
use App\Models\User;
use App\Support\ShopContext;
use Illuminate\Support\Facades\DB;

/** Un rapport : ses droits, ses filtres et ses tableaux. Calculé à la demande, jamais recopié. */
abstract class Report
{
    abstract public function key(): string;

    abstract public function title(): string;

    /** La question à laquelle il répond. */
    abstract public function description(): string;

    /** @return list<Section> */
    abstract public function sections(ReportFilters $filters, User $user): array;

    public function allowed(User $user): bool
    {
        return $user->can('rapports.voir');
    }

    /** Une seule date au lieu d'une période. */
    public function usesDay(): bool
    {
        return false;
    }

    /** Faux pour une situation du moment. */
    public function usesPeriod(): bool
    {
        return true;
    }

    /**
     * Filtres propres : nom => libellé, et `options` (valeur => libellé) pour un choix ; sans options, une recherche.
     *
     * @param  list<int>  $shopIds
     * @return array<string, array{label: string, options?: array<string, string>, default?: string}>
     */
    public function filters(User $user, array $shopIds): array
    {
        return [];
    }

    /** @param list<int> $shopIds @return array<string, string> */
    protected function sellers(array $shopIds): array
    {
        return User::where(fn ($q) => $q->whereIn('shop_id', $shopIds)->orWhereNull('shop_id'))->orderBy('name')->pluck('name', 'id')
            ->mapWithKeys(fn ($name, $id) => [(string) $id => $name])->all();
    }

    /** @param list<int> $shopIds @return array<string, string> fournisseurs qui ont un compte dans ces boutiques */
    protected function suppliers(array $shopIds): array
    {
        return Supplier::whereIn('id', DB::table('purchases')->whereIn('shop_id', $shopIds)->select('supplier_id'))->orderBy('name')
            ->pluck('name', 'id')->mapWithKeys(fn ($name, $id) => [(string) $id => $name])->all();
    }

    /** @return array<int, string> */
    protected function shopNames(): array
    {
        return Shop::get()->mapWithKeys(fn (Shop $shop) => [$shop->id => $shop->displayName()])->all();
    }

    /** Lien d'une ligne, seulement si la page s'ouvrira : droit, et boutique consultée par le patron. */
    protected function link(User $user, int $shopId, string $permission, string $route, mixed $id): ?string
    {
        $viewed = app(ShopContext::class)->shopId();

        return $user->can($permission) && ($viewed === null || $viewed === $shopId) ? route($route, $id) : null;
    }

    /** Retire la colonne « Boutique » quand une seule est montrée. */
    protected function columns(ReportFilters $filters, array $columns): array
    {
        return count($filters->shopIds) > 1 ? $columns : array_diff_key($columns, ['shop' => true]);
    }

    protected function sum(array $rows, array $keys, array $labels): array
    {
        return $labels + array_combine($keys, array_map(fn ($key) => array_sum(array_column($rows, $key)), $keys));
    }
}
