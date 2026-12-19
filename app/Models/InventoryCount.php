<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Quantité comptée d'un accessoire du catalogue pendant un inventaire, avec le motif d'un éventuel écart. */
class InventoryCount extends Model
{
    protected $fillable = ['inventory_id', 'accessory_id', 'counted_quantity', 'movement_mark', 'reason'];

    protected function casts(): array
    {
        return ['counted_quantity' => 'integer', 'movement_mark' => 'integer'];
    }

    public function accessory(): BelongsTo
    {
        return $this->belongsTo(Accessory::class);
    }
}
