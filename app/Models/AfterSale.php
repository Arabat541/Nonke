<?php

namespace App\Models;

use App\Enums\AfterSaleDecision;
use App\Enums\AfterSaleStatus;
use App\Enums\DeviceCondition;
use App\Models\Concerns\BelongsToShop;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;
use LogicException;

/** SAV d'un appareil vendu. Ne se supprime jamais. */
class AfterSale extends Model
{
    use BelongsToShop;

    protected $fillable = [
        'shop_id', 'number', 'sale_id', 'sale_item_id', 'device_id', 'previous_after_sale_id', 'reason', 'status',
        'decision', 'opened_by', 'opened_at', 'decided_by', 'decided_at', 'decision_note', 'repair_cost',
        'replacement_device_id', 'replacement_price', 'replacement_cost', 'replacement_condition', 'replacement_purchase_id', 'complement', 'refund_amount',
        'closed_by', 'closed_at', 'idempotency_key',
    ];

    protected static function booted(): void
    {
        static::deleting(fn () => throw new LogicException('Un SAV ne se supprime pas.'));
    }

    protected function casts(): array
    {
        return [
            'status' => AfterSaleStatus::class,
            'decision' => AfterSaleDecision::class,
            'opened_at' => 'datetime',
            'decided_at' => 'datetime',
            'closed_at' => 'datetime',
            'repair_cost' => 'integer',
            'replacement_price' => 'integer',
            'replacement_cost' => 'integer',
            'replacement_condition' => DeviceCondition::class,
            'complement' => 'integer',
            'refund_amount' => 'integer',
        ];
    }

    public function sale(): BelongsTo
    {
        return $this->belongsTo(Sale::class);
    }

    public function saleItem(): BelongsTo
    {
        return $this->belongsTo(SaleItem::class);
    }

    public function device(): BelongsTo
    {
        // Hors portée boutique : l'appareil rendu peut avoir été transféré depuis ; le SAV reste lisible.
        return $this->belongsTo(Device::class)->withoutGlobalScope('shop');
    }

    public function replacement(): BelongsTo
    {
        return $this->belongsTo(Device::class, 'replacement_device_id')->withoutGlobalScope('shop');
    }

    public function opener(): BelongsTo
    {
        return $this->belongsTo(User::class, 'opened_by');
    }

    public function decider(): BelongsTo
    {
        return $this->belongsTo(User::class, 'decided_by');
    }

    public function closer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'closed_by');
    }

    /** Complément d'un échange, remboursement. */
    public function payments(): HasMany
    {
        return $this->hasMany(Payment::class);
    }

    /** SAV ouvert ensuite sur le remplaçant de cet échange. */
    public function next(): HasMany
    {
        return $this->hasMany(self::class, 'previous_after_sale_id');
    }

    /** Un reçu existe pour un échange ou un remboursement terminé. */
    public function hasReceipt(): bool
    {
        return $this->status === AfterSaleStatus::Termine
            && in_array($this->decision, [AfterSaleDecision::Echange, AfterSaleDecision::Remboursement], true);
    }

    /** SAV d'origine quand cet appareil est le remplaçant d'un échange. */
    public function previous(): BelongsTo
    {
        return $this->belongsTo(self::class, 'previous_after_sale_id');
    }

    /** Fin de garantie de la vente d'origine (la même pour un remplaçant). */
    public function warrantyEndsAt(): ?Carbon
    {
        return $this->sale->warrantyEndsAt();
    }

    /**
     * Ce que le client a payé pour l'appareil d'origine (remise déduite ; pour un troc, le complément seul), plus les
     * compléments des échanges précédents. À crédit : ce qui a été versé sur le prix (sans les pénalités) et les compléments,
     * moins les accessoires que le client garde.
     */
    public function refundableAmount(): int
    {
        if ($plan = $this->sale->creditPlan) {
            $kept = (int) $this->sale->items()->whereKeyNot($this->sale_item_id)->whereNull('returned_at')->sum('line_total');

            return max(0, $plan->principalPaid() + $this->previousComplements() - $kept);
        }

        return ($this->sale->isTradeIn() ? $this->sale->amountDue() : $this->saleItem->line_total) + $this->previousComplements();
    }

    /**
     * Prix minimum d'un remplaçant : le prix catalogue de l'appareil rendu, soit le prix de la ligne d'origine
     * (sans sa remise) plus les compléments des échanges précédents.
     */
    public function exchangeFloor(): int
    {
        return $this->saleItem->unit_price + $this->previousComplements();
    }

    /** Même modèle, même capacité et même état que l'appareil de ce SAV : dans un troc, il se donne sans complément. */
    public function isIdentical(Device $device): bool
    {
        $storage = fn (Device $d) => mb_strtolower(preg_replace('/\s+/u', '', (string) $d->storage));

        return $device->phone_model_id === $this->device->phone_model_id
            && $device->condition === $this->device->condition
            && $storage($device) === $storage($this->device);
    }

    /** Pour un troc, « rembourser » veut dire rendre l'ancien téléphone avec le complément. */
    public function decisionLabel(): ?string
    {
        return $this->decision === AfterSaleDecision::Remboursement && $this->sale->isTradeIn()
            ? 'Ancien téléphone rendu' : $this->decision?->label();
    }

    /** Compléments payés lors des échanges précédents de la chaîne (0 hors remplaçant). */
    private function previousComplements(): int
    {
        $amount = 0;

        $previousId = $this->previous_after_sale_id;
        while ($previousId !== null) {
            $previous = self::withoutGlobalScope('shop')->findOrFail($previousId);
            $amount += (int) $previous->complement;
            $previousId = $previous->previous_after_sale_id;
        }

        return $amount;
    }
}
