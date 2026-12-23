<?php

namespace App\Actions\Cash;

use App\Actions\Cash\Concerns\ChecksCashEntry;
use App\Actions\Cash\Concerns\LocksShop;
use App\Enums\CashBucket;
use App\Enums\CashMovementType;
use App\Enums\CashPlace;
use App\Exceptions\StockRuleViolation;
use App\Models\CashCollection;
use App\Models\User;
use App\Support\Cash;
use Illuminate\Auth\Access\AuthorizationException;

/**
 * Collecte du coffre par le patron : il emporte l'argent, la caisse enregistre l'écart entre l'attendu (solde du
 * coffre) et le collecté, par poche, puis vide le coffre. Un écart exige une note ; un coffre vide ne se collecte pas.
 */
class CollectSafe
{
    use ChecksCashEntry, LocksShop;

    public static function allowed(User $actor, int $shopId): bool
    {
        return $actor->can('caisse.collecter') && self::reachesShop($actor, $shopId);
    }

    /**
     * Un jeton déjà utilisé renvoie la collecte existante sans rien écrire.
     *
     * @param  array<string, mixed>  $collected  montant collecté par poche (clés CashBucket ; absent = 0)
     */
    public function handle(User $actor, int $shopId, array $collected, ?string $note, ?string $idempotencyKey = null): CashCollection
    {
        if (! self::allowed($actor, $shopId)) {
            throw new AuthorizationException;
        }

        $collected = $this->cleanCollected($collected);
        $note = $note !== null && trim($note) !== '' ? mb_substr(trim($note), 0, 255) : null;

        $existing = fn (string $key) => $this->ownDocument($actor, CashCollection::withoutGlobalScopes()->where('idempotency_key', $key)->first());

        return $this->onceInShopTransaction($shopId, $idempotencyKey, $existing, function () use ($actor, $shopId, $collected, $note, $idempotencyKey) {
            $balances = Cash::balances($shopId, CashPlace::Coffre);
            $expected = $amounts = $differences = [];
            foreach (CashBucket::cases() as $bucket) {
                $key = $bucket->value;
                if ($balances[$key] === 0 && $collected[$key] === 0) {
                    continue;
                }
                $expected[$key] = $balances[$key];
                $amounts[$key] = $collected[$key];
                $differences[$key] = $collected[$key] - $balances[$key];
            }

            if ($amounts === []) {
                throw new StockRuleViolation(['collected' => 'Le coffre est vide : il n\'y a rien à collecter.']);
            }
            if ($note === null && array_filter($differences)) {
                throw new StockRuleViolation(['note' => "Le collecté ne correspond pas à l'attendu : expliquez l'écart dans une note."]);
            }

            $collection = CashCollection::create([
                'shop_id' => $shopId, 'expected' => $expected, 'collected' => $amounts, 'note' => $note, 'user_id' => $actor->id,
                'idempotency_key' => $idempotencyKey,
            ]);

            foreach ($amounts as $key => $count) {
                $bucket = CashBucket::from($key);

                if ($differences[$key] !== 0) {
                    Cash::write($shopId, CashPlace::Coffre, $bucket, $differences[$key], CashMovementType::EcartCollecte, $actor, $collection, $note);
                }
                if ($count > 0) {
                    Cash::write($shopId, CashPlace::Coffre, $bucket, -$count, CashMovementType::Collecte, $actor, $collection);
                }
            }

            $this->logCash($actor, $collection, $shopId, 'Coffre collecté', [
                'expected' => $expected, 'collected' => $amounts, 'differences' => $differences, 'note' => $note,
            ]);

            return $collection;
        });
    }

    /**
     * @param  array<string, mixed>  $collected
     * @return array<string, int> toutes les poches
     */
    private function cleanCollected(array $collected): array
    {
        $clean = array_fill_keys(array_column(CashBucket::cases(), 'value'), 0);

        foreach ($collected as $key => $value) {
            if (! array_key_exists($key, $clean)) {
                throw new StockRuleViolation(["collected.$key" => 'Moyen de paiement inconnu.']);
            }
            if ($value === null || $value === '') {
                continue;
            }
            if (! is_numeric($value) || (int) $value != $value || (int) $value < 0) {
                throw new StockRuleViolation(["collected.$key" => 'Le montant doit être un nombre entier de FCFA, 0 ou plus.']);
            }
            $clean[$key] = (int) $value;
        }

        return $clean;
    }
}
