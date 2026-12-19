<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\MorphTo;

/** Ligne du résultat d'un inventaire, figée à la validation. */
class InventoryLine extends Model
{
    protected $fillable = [
        'inventory_id', 'item_type', 'item_id', 'label', 'imei', 'expected', 'counted', 'moved', 'difference',
        'outcome', 'reason', 'unit_cost',
    ];

    protected function casts(): array
    {
        return ['expected' => 'integer', 'counted' => 'integer', 'moved' => 'integer', 'difference' => 'integer', 'unit_cost' => 'integer'];
    }

    public function item(): MorphTo
    {
        return $this->morphTo()->withoutGlobalScopes();
    }
}
