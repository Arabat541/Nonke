<?php

namespace App\Actions\Cash;

use App\Actions\Cash\Concerns\LocksShop;
use App\Enums\CashBucket;
use App\Enums\CashClosingStatus;
use App\Enums\CashPlace;
use App\Exceptions\StockRuleViolation;
use App\Models\CashClosing;
use App\Models\CashMovement;
use App\Models\User;
use App\Support\Cash;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;

/**
 * Comptage du tiroir (à l'aveugle) : fige le repère (dernière ligne de caisse de la boutique) et le calculé à ce
 * repère, enregistre le compté et les écarts. Un recomptage met à jour la clôture renvoyée (statut `a_recompter`).
 */
class CountCash
{
    use LocksShop;

    public static function allowed(User $actor, int $shopId): bool
    {
        if (! $actor->can('caisse.compter_cloturer') || (! $actor->isPatron() && $actor->shop_id !== $shopId)) {
            return false;
        }

        $open = CashClosing::open($shopId);

        return $open === null || $open->status === CashClosingStatus::ARecompter;
    }

    /** @param  array<string, mixed>  $counted  montant compté par poche (clés CashBucket ; poche absente = 0) */
    public function handle(User $actor, int $shopId, array $counted, ?string $note = null): CashClosing
    {
        if (! self::allowed($actor, $shopId)) {
            throw new AuthorizationException;
        }

        $counted = $this->cleanCounted($counted);
        $note = $note !== null && trim($note) !== '' ? trim($note) : null;

        return DB::transaction(function () use ($actor, $shopId, $counted, $note) {
            $this->lockShop($shopId);

            $closing = CashClosing::open($shopId);
            if ($closing && $closing->status !== CashClosingStatus::ARecompter) {
                throw new StockRuleViolation(['closing' => 'Un comptage de cette caisse est déjà en cours.']);
            }

            $mark = (int) CashMovement::withoutGlobalScopes()->where('shop_id', $shopId)->max('id');
            // Tout le tiroir jusqu'au repère : les lignes des clôtures passées (écart, versement au coffre)
            // ramènent leur période à 0, il ne reste que ce qui est arrivé depuis.
            $balances = Cash::balances($shopId, CashPlace::Tiroir, upToId: $mark);

            $expected = $amounts = $differences = [];
            foreach (CashBucket::cases() as $bucket) {
                $calculated = $balances[$bucket->value];
                $count = $counted[$bucket->value];
                if ($calculated === 0 && $count === 0) {
                    continue;
                }
                $expected[$bucket->value] = $calculated;
                $amounts[$bucket->value] = $count;
                $differences[$bucket->value] = $count - $calculated;
            }

            if ($note === null && array_filter($differences)) {
                throw new StockRuleViolation(['note' => "Le compté ne correspond pas au calculé : expliquez l'écart dans une note."]);
            }

            $recount = $closing !== null;
            $closing ??= new CashClosing(['shop_id' => $shopId]);
            $closing->fill([
                'status' => CashClosingStatus::Comptee,
                'movement_mark' => $mark,
                'expected' => $expected,
                'counted' => $amounts,
                'differences' => $differences,
                'note' => $note,
                'counted_by' => $actor->id,
                'counted_at' => now(),
            ])->save();

            $this->logCash($actor, $closing, $shopId, 'Caisse comptée', [
                'recount' => $recount, 'expected' => $expected, 'counted' => $amounts, 'differences' => $differences, 'note' => $note,
            ]);

            return $closing;
        });
    }

    /**
     * @param  array<string, mixed>  $counted
     * @return array<string, int> toutes les poches
     */
    private function cleanCounted(array $counted): array
    {
        $clean = array_fill_keys(array_column(CashBucket::cases(), 'value'), 0);

        foreach ($counted as $key => $value) {
            if (! array_key_exists($key, $clean)) {
                throw new StockRuleViolation(["counted.$key" => 'Moyen de paiement inconnu.']);
            }
            if ($value === null || $value === '') {
                continue;
            }
            if (! is_numeric($value) || (int) $value != $value || (int) $value < 0) {
                throw new StockRuleViolation(["counted.$key" => 'Le montant doit être un nombre entier de FCFA, 0 ou plus.']);
            }
            $clean[$key] = (int) $value;
        }

        return $clean;
    }
}
