<?php

namespace App\Actions\Suppliers;

use App\Actions\Cash\Concerns\LocksShop;
use App\Actions\Stock\Concerns\EntersDevice;
use App\Actions\Suppliers\Concerns\LogsSupplier;
use App\Actions\Suppliers\Concerns\WritesReturnStock;
use App\Enums\DeviceCondition;
use App\Enums\DeviceStatus;
use App\Enums\MovementType;
use App\Enums\SupplierEntryType;
use App\Enums\SupplierReturnOutcome;
use App\Enums\SupplierReturnStatus;
use App\Exceptions\StockRuleViolation;
use App\Models\Device;
use App\Models\Purchase;
use App\Models\Supplier;
use App\Models\SupplierReturn;
use App\Models\SupplierReturnLine;
use App\Models\User;
use App\Support\Imei;
use App\Support\InventoryGuard;
use App\Support\SupplierAccount;
use Illuminate\Auth\Access\AuthorizationException;

/**
 * Note la réponse du fournisseur sur une ligne de retour : avoir, remplacement, réparé ou refusé. Pour une partie d'une
 * quantité, la ligne garde le reste en attente et une nouvelle ligne porte la réponse et le jeton. Le stock bouge dans la
 * boutique qui renvoie, le compte est celui de la boutique qui a acheté. La dernière réponse clôt le retour.
 */
class AnswerSupplierReturnLine
{
    use EntersDevice, LocksShop, LogsSupplier, WritesReturnStock;

    public static function allowed(User $actor, SupplierReturnLine $line): bool
    {
        if (! $line->isPending()) {
            return false;
        }

        // Écran : la facture chargée avec la liste évite une requête par ligne. handle() relit toujours la base.
        return self::permits($actor, $line, $line->relationLoaded('purchase') ? $line->purchase?->shop_id : self::buyer($line));
    }

    /**
     * Seuls les champs de la réponse choisie sont lus. Un jeton déjà utilisé renvoie la première réponse sans rien écrire.
     *
     * @param  array{idempotency_key: string, quantity?: int, credit_amount?: ?int, imei?: string, condition?: string,
     *     repair_fee?: int, scrapped?: bool, note?: ?string}  $data  `credit_amount` null : montant entier
     */
    public function handle(User $actor, SupplierReturnLine $line, SupplierReturnOutcome $outcome, array $data): SupplierReturnLine
    {
        if (! self::permits($actor, $line, self::buyer($line))) {
            throw new AuthorizationException;
        }

        return $this->onceInShopTransaction(
            $this->shopsToLock($line->supplierReturn->shop_id, [$line->purchase_id]),
            $data['idempotency_key'],
            fn (string $key) => $this->existing($actor, $key),
            fn () => $this->write($actor, $line, $outcome, $data),
        );
    }

    /** Même droit que l'envoi ; patron seul si une autre boutique a acheté l'article. */
    private static function permits(User $actor, SupplierReturnLine $line, ?int $buyerShopId): bool
    {
        $shopId = $line->supplierReturn->shop_id;

        return SendSupplierReturn::allowed($actor, $shopId) && ($actor->isPatron() || $buyerShopId === $shopId);
    }

    /** Boutique qui a acheté l'article, lue en base. */
    private static function buyer(SupplierReturnLine $line): ?int
    {
        return $line->purchase()->withoutGlobalScope('shop')->value('shop_id');
    }

    /** Un jeton d'une autre boutique est refusé : il ne donne jamais sa réponse. */
    private function existing(User $actor, string $key): ?SupplierReturnLine
    {
        $line = SupplierReturnLine::where('idempotency_key', $key)->first();
        if ($line && ! self::permits($actor, $line, self::buyer($line))) {
            throw new AuthorizationException;
        }

        return $line;
    }

    /** Boutiques verrouillées ; puis fournisseur, retour, facture, article. */
    private function write(User $actor, SupplierReturnLine $line, SupplierReturnOutcome $outcome, array $data): SupplierReturnLine
    {
        $supplier = Supplier::whereKey($line->supplierReturn->supplier_id)->sharedLock()->firstOrFail();
        $return = SupplierReturn::withoutGlobalScope('shop')->lockForUpdate()->findOrFail($line->supplier_return_id);
        $line = $return->lines()->lockForUpdate()->findOrFail($line->id);
        if ($return->status !== SupplierReturnStatus::Envoye || $line->outcome !== null) {
            throw new StockRuleViolation(['line' => "Cet article n'attend plus de réponse : elle a déjà été notée, ou le retour est annulé."]);
        }
        if ($outcome === SupplierReturnOutcome::Repare && ! $line->isDevice()) {
            throw new StockRuleViolation(['outcome' => '« Réparé » ne concerne que les appareils.']);
        }
        // Un avoir ne bouge aucun stock : il reste possible pendant le comptage.
        if ($outcome !== SupplierReturnOutcome::Avoir) {
            InventoryGuard::ensureNoOpenInventory($return->shop_id);
        }

        $quantity = $this->quantity($line, $data['quantity'] ?? null);
        $note = $this->note($data['note'] ?? null);
        $purchase = Purchase::withoutGlobalScope('shop')->lockForUpdate()->findOrFail($line->purchase_id);
        $balance = SupplierAccount::balance($purchase->supplier_id, $purchase->shop_id);
        $before = $this->itemState($line);

        $answer = $this->split($line, $quantity);
        $answer->fill(match ($outcome) {
            SupplierReturnOutcome::Avoir => $this->credit($actor, $return, $answer, $purchase, $data['credit_amount'] ?? null),
            SupplierReturnOutcome::Remplacement => $this->replace($actor, $return, $answer, $data),
            SupplierReturnOutcome::Repare => $this->repaired($actor, $return, $answer, $purchase, $data['repair_fee'] ?? 0),
            SupplierReturnOutcome::Refuse => $this->refused($actor, $return, $answer, (bool) ($data['scrapped'] ?? false), $note),
        });
        $answer->fill([
            'outcome' => $outcome, 'note' => $note, 'resolved_by' => $actor->id, 'resolved_at' => now(),
            'idempotency_key' => $data['idempotency_key'],
        ])->save();

        if (! $return->lines()->whereNull('outcome')->exists()) {
            $return->update(['status' => SupplierReturnStatus::Clos, 'closed_by' => $actor->id, 'closed_at' => now()]);
        }

        $this->logAnswer($actor, $return, $supplier, $answer, $before, $purchase->shop_id, $balance, SupplierAccount::balance($purchase->supplier_id, $purchase->shop_id));

        return $answer;
    }

    private function quantity(SupplierReturnLine $line, mixed $input): int
    {
        $quantity = $input === null ? $line->quantity : $this->whole($input);
        if ($quantity === null || $quantity < 1) {
            throw new StockRuleViolation(['quantity' => 'La quantité doit être un nombre entier, 1 ou plus.']);
        }
        if ($quantity > $line->quantity) {
            throw new StockRuleViolation(['quantity' => "Il n'en reste que {$line->quantity} en attente de réponse."]);
        }

        return $quantity;
    }

    /** La ligne qui portera la réponse : la ligne entière, ou une nouvelle quand il reste des pièces en attente. */
    private function split(SupplierReturnLine $line, int $quantity): SupplierReturnLine
    {
        if ($quantity === $line->quantity) {
            return $line;
        }

        $line->update(['quantity' => $line->quantity - $quantity]);

        return $line->replicate()->fill(['quantity' => $quantity]);
    }

    /** @return array<string, mixed> */
    private function credit(User $actor, SupplierReturn $return, SupplierReturnLine $line, Purchase $purchase, mixed $input): array
    {
        $full = $line->quantity * $line->unit_cost;
        if ($full === 0) {
            throw new StockRuleViolation(['credit_amount' => "Aucun avoir n'est possible pour cet article."]);
        }

        $amount = $input === null ? $full : $this->whole($input);
        if ($amount === null || $amount < 1) {
            throw new StockRuleViolation(['credit_amount' => 'Le montant doit être un nombre entier de FCFA, supérieur à 0.']);
        }
        // Sans le chiffre : celui qui répond n'a pas toujours le droit de voir le prix d'achat.
        if ($amount > $full) {
            throw new StockRuleViolation(['credit_amount' => "Montant supérieur au prix d'achat."]);
        }

        if ($line->isDevice()) {
            $this->giveUp($line);
        }
        SupplierAccount::creditEntry($purchase->shop_id, $purchase->supplier_id, SupplierEntryType::Avoir, -$amount, $return, $actor);

        return ['credit_amount' => $amount];
    }

    /** @return array<string, mixed> */
    private function replace(User $actor, SupplierReturn $return, SupplierReturnLine $line, array $data): array
    {
        if (! $line->isDevice()) {
            $this->backInStock($actor, $return, $line, null, null, MovementType::RemplacementFournisseur);

            return [];
        }

        $condition = DeviceCondition::tryFrom((string) ($data['condition'] ?? ''))
            ?? throw new StockRuleViolation(['condition' => 'Choisissez neuf ou occasion.']);
        $imei = Imei::normalize((string) ($data['imei'] ?? ''));
        if (! Imei::isWellFormed($imei)) {
            throw new StockRuleViolation(['imei' => "L'IMEI doit compter 15 chiffres."]);
        }

        $old = $this->giveUp($line);
        if ($imei === $old->imei) {
            throw new StockRuleViolation(['imei' => "C'est le même appareil : choisissez Réparé."]);
        }

        $new = $this->enterDevice($actor, $return->shop_id, $line->purchase_id, $imei, [
            'phone_model_id' => $old->phone_model_id,
            'condition' => $condition,
            'acquisition_cost' => $old->acquisition_cost,
            // Le prix vaut pour un état : un remplaçant d'un autre état attend le sien.
            'sale_price' => $condition === $old->condition ? $old->sale_price : null,
            'storage' => $old->storage,
            'color' => $old->color,
        ], 'imei');
        $this->returnMovement($actor, $return, $line, MovementType::RemplacementFournisseur, 1, "Remplace l'IMEI {$old->imei}", $new);

        return ['replacement_device_id' => $new->id];
    }

    /** @return array<string, mixed> */
    private function repaired(User $actor, SupplierReturn $return, SupplierReturnLine $line, Purchase $purchase, mixed $input): array
    {
        $fee = $this->whole($input);
        if ($fee === null || $fee < 0) {
            throw new StockRuleViolation(['repair_fee' => 'Les frais doivent être un nombre entier de FCFA, 0 ou plus.']);
        }

        $status = $line->previous_status === DeviceStatus::AReparer ? DeviceStatus::PretAVendre : $line->previous_status;
        $this->backInStock($actor, $return, $line, $status, 'Réparé par le fournisseur');

        if ($fee > 0) {
            $device = $this->lockDevice($line);
            $device->repair_cost += $fee;
            $device->save();
            SupplierAccount::charge($purchase, SupplierEntryType::FraisReparation, $fee, $return, $actor);
        }

        return ['repair_fee' => $fee];
    }

    /** @return array<string, mixed> */
    private function refused(User $actor, SupplierReturn $return, SupplierReturnLine $line, bool $scrapped, ?string $note): array
    {
        if ($line->isDevice() || ! $scrapped) {
            $this->backInStock($actor, $return, $line, $line->isDevice() ? DeviceStatus::AReparer : null, 'Refusé par le fournisseur');

            return [];
        }

        // La quantité est déjà sortie à l'envoi : un mouvement de quantité 0, pour la trace.
        $plural = $line->quantity > 1 ? 's' : '';
        $reason = "{$line->quantity} pièce{$plural} jetée{$plural}".($note !== null ? " : {$note}" : '');
        $this->returnMovement($actor, $return, $line, MovementType::Perte, 0, mb_substr($reason, 0, 255));

        return ['scrapped' => true];
    }

    /** L'appareil reste chez le fournisseur pour de bon. */
    private function giveUp(SupplierReturnLine $line): Device
    {
        $device = $this->lockDevice($line);
        $device->update(['status' => DeviceStatus::Rendu]);

        return $device;
    }

    private function lockDevice(SupplierReturnLine $line): Device
    {
        return Device::withoutGlobalScope('shop')->lockForUpdate()->findOrFail($line->item_id);
    }

    private function note(?string $note): ?string
    {
        $note = trim((string) $note);
        if (mb_strlen($note) > 255) {
            throw new StockRuleViolation(['note' => 'La note ne doit pas dépasser 255 caractères.']);
        }

        return $note === '' ? null : $note;
    }

    /** Nombre entier, ou null si la saisie n'en est pas un. */
    private function whole(mixed $value): ?int
    {
        return is_numeric($value) && (int) $value == $value ? (int) $value : null;
    }

    /** Ce que la réponse peut changer sur l'article : statut et coût de réparation, ou quantité en stock. */
    private function itemState(SupplierReturnLine $line): array
    {
        $item = $line->item()->first();

        return $line->isDevice()
            ? ['status' => $item->status->value, 'repair_cost' => $item->repair_cost]
            : ['quantity' => $item->quantity];
    }

    private function logAnswer(User $actor, SupplierReturn $return, Supplier $supplier, SupplierReturnLine $answer, array $before, int $accountShopId, int $balanceBefore, int $balanceAfter): void
    {
        $item = $answer->item()->first();
        $after = $this->itemState($answer);
        $properties = [
            'supplier' => $supplier->name, 'number' => $return->number, 'outcome' => $answer->outcome->value,
            'devices' => [], 'accessories' => [],
        ];

        if ($answer->isDevice()) {
            $properties['devices'][] = ['imei' => $item->imei, 'status_before' => $before['status'], 'status_after' => $after['status']];
        } else {
            $properties['accessories'][] = [
                'accessory' => $item->accessory->name, 'quantity' => $answer->quantity,
                'stock_before' => $before['quantity'], 'stock_after' => $after['quantity'],
            ];
        }
        if ($new = $answer->replacementDevice) {
            $properties['replacement'] = ['imei' => $new->imei, 'condition' => $new->condition->value];
        }
        if ($answer->repair_fee > 0) {
            $properties += ['repair_cost_before' => $before['repair_cost'], 'repair_cost_after' => $after['repair_cost']];
        }
        if ($balanceBefore !== $balanceAfter) {
            $properties += [
                'amount' => $answer->credit_amount ?? $answer->repair_fee,
                // Boutique qui a acheté : pas toujours celle de l'entrée du journal, qui renvoie.
                'account_shop_id' => $accountShopId,
                'balance_before' => $balanceBefore, 'balance_after' => $balanceAfter,
            ];
        }
        if ($answer->scrapped) {
            $properties['scrapped'] = true;
        }

        $this->logSupplier($actor, $return, 'Réponse du fournisseur : '.$answer->outcome->label(), $properties + ['note' => $answer->note]);
    }
}
