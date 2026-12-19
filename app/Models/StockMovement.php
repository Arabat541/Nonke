<?php

namespace App\Models;

use App\Enums\MovementType;
use App\Models\Concerns\BelongsToShop;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use LogicException;

/**
 * Entrée ou sortie de stock. On en ajoute, on n'en modifie ni n'en supprime jamais : une erreur se corrige
 * par un nouveau mouvement (ajustement).
 */
class StockMovement extends Model
{
    use BelongsToShop;

    public const UPDATED_AT = null;

    protected $fillable = [
        'shop_id', 'item_type', 'item_id', 'type', 'quantity', 'unit_cost', 'reason',
        'document_type', 'document_id', 'user_id',
    ];

    protected function casts(): array
    {
        return ['type' => MovementType::class, 'quantity' => 'integer', 'unit_cost' => 'integer'];
    }

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('Un mouvement de stock ne se modifie pas.'));
        static::deleting(fn () => throw new LogicException('Un mouvement de stock ne se supprime pas.'));
    }

    public function item(): MorphTo
    {
        return $this->morphTo();
    }

    public function document(): MorphTo
    {
        return $this->morphTo();
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
