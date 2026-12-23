<?php

namespace App\Support\Reports;

use App\Models\Shop;
use App\Models\User;
use App\Support\ShopContext;
use Carbon\CarbonImmutable;

/**
 * Filtres validés d'un rapport. Les boutiques sont toujours une liste explicite : une tâche de fond n'a pas d'utilisateur
 * connecté, et le filtre automatique par boutique y laisserait tout passer.
 */
class ReportFilters
{
    /** @param  list<int>  $shopIds @param  array<string, string>  $values  filtres propres au rapport */
    public function __construct(
        public readonly array $shopIds,
        public readonly CarbonImmutable $from,
        public readonly CarbonImmutable $to,
        public readonly array $values = [],
        public readonly bool $allShops = false,
    ) {}

    /**
     * Lit une requête. Une valeur inconnue est ignorée ; une boutique interdite n'est jamais acceptée.
     *
     * @param  array<string, mixed>  $input
     */
    public static function fromInput(Report $report, User $user, array $input): self
    {
        $allowed = self::shopsOf($user);
        $asked = array_map('intval', array_filter((array) ($input['boutiques'] ?? []), 'is_scalar'));
        $shopIds = array_values(array_intersect($allowed, $asked));
        if ($shopIds === []) {
            $viewed = app(ShopContext::class)->shopId();
            $shopIds = $viewed === null ? $allowed : array_values(array_intersect($allowed, [$viewed]));
        }

        $today = CarbonImmutable::today();
        if ($report->usesDay()) {
            $from = $to = self::date($input['date'] ?? null) ?? $today;
        } else {
            $to = self::date($input['au'] ?? null) ?? $today;
            $from = self::date($input['du'] ?? null) ?? $to->startOfMonth();
            if ($from > $to) {
                [$from, $to] = [$to, $from];
            }
        }

        $values = [];
        foreach ($report->filters($user, $shopIds) as $name => $filter) {
            $value = trim(is_scalar($input[$name] ?? null) ? (string) $input[$name] : '');
            $known = ! isset($filter['options']) || array_key_exists($value, $filter['options']);
            $values[$name] = $value !== '' && $known ? mb_substr($value, 0, 100) : ($filter['default'] ?? '');
        }

        return new self($shopIds, $from, $to, $values, count($shopIds) > 1 && count($shopIds) === count($allowed));
    }

    public function value(string $name): ?string
    {
        return ($this->values[$name] ?? '') === '' ? null : $this->values[$name];
    }

    /** @return array<string, mixed> paramètres d'URL, et forme gardée avec un export */
    public function toInput(Report $report): array
    {
        return array_filter(['boutiques' => $this->shopIds] + ($report->usesDay()
            ? ['date' => $this->from->toDateString()]
            : ($report->usesPeriod() ? ['du' => $this->from->toDateString(), 'au' => $this->to->toDateString()] : [])) + $this->values,
            fn ($value) => $value !== '' && $value !== []);
    }

    /** @return list<string> en-tête d'un fichier : boutiques, dates et filtres choisis */
    public function describe(Report $report, User $user): array
    {
        $names = Shop::findMany($this->shopIds)->map(fn (Shop $shop) => $shop->displayName())->implode(', ');
        $lines = [(count($this->shopIds) > 1 ? 'Boutiques : ' : 'Boutique : ').$names];
        if ($report->usesDay()) {
            $lines[] = 'Jour : '.$this->from->format('d/m/Y');
        } elseif ($report->usesPeriod()) {
            $lines[] = 'Période : du '.$this->from->format('d/m/Y').' au '.$this->to->format('d/m/Y');
        }
        foreach ($report->filters($user, $this->shopIds) as $name => $filter) {
            if (($value = $this->value($name)) !== null) {
                $lines[] = $filter['label'].' : '.($filter['options'][$value] ?? $value);
            }
        }

        return $lines;
    }

    /** Faux si une boutique n'est plus permise : un compte peut changer de boutique après sa demande d'export. */
    public static function mayRead(User $user, array $shopIds): bool
    {
        return $shopIds !== [] && array_diff($shopIds, self::shopsOf($user)) === [];
    }

    /** @return list<int> boutiques lisibles : toutes pour le patron, archivées comprises, la sienne pour les autres */
    public static function shopsOf(User $user): array
    {
        return $user->isPatron() ? Shop::orderBy('city')->pluck('id')->all() : array_values(array_filter([$user->shop_id]));
    }

    private static function date(mixed $value): ?CarbonImmutable
    {
        if (! is_string($value) || ! preg_match('/^(20\d\d)-(\d\d)-(\d\d)$/', $value, $m) || ! checkdate((int) $m[2], (int) $m[3], (int) $m[1])) {
            return null;
        }

        return CarbonImmutable::parse($value);
    }
}
