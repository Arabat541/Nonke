<?php

namespace App\Models;

use App\Enums\DeviceCondition;
use App\Enums\DeviceStatus;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use LogicException;

/** Ligne de vente : prix et coût copiés à la création, jamais recalculés. */
class SaleItem extends Model
{
    protected $fillable = [
        'sale_id', 'item_type', 'item_id', 'quantity', 'unit_price', 'discount_share', 'line_total',
        'unit_cost', 'condition', 'purchase_id', 'previous_status', 'label', 'after_sale_id', 'returned_at',
    ];

    protected static function booted(): void
    {
        static::deleting(fn () => throw new LogicException('Une ligne de vente ne se supprime pas.'));
    }

    protected function casts(): array
    {
        return [
            'quantity' => 'integer',
            'unit_price' => 'integer',
            'discount_share' => 'integer',
            'line_total' => 'integer',
            'unit_cost' => 'integer',
            'condition' => DeviceCondition::class,
            'previous_status' => DeviceStatus::class,
            'returned_at' => 'datetime',
        ];
    }

    public function sale(): BelongsTo
    {
        return $this->belongsTo(Sale::class);
    }

    /** SAV qui a remboursé ou échangé cette ligne. */
    public function afterSale(): BelongsTo
    {
        return $this->belongsTo(AfterSale::class);
    }

    public function item(): MorphTo
    {
        return $this->morphTo();
    }

    public function isDevice(): bool
    {
        return $this->item_type === 'device';
    }

    /** Bénéfice de la ligne : total après remise moins le prix de revient. */
    public function margin(): int
    {
        return $this->line_total - $this->unit_cost * $this->quantity;
    }
}
