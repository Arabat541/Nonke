<?php

namespace App\Models;

use App\Enums\InventoryStatus;
use App\Models\Concerns\BelongsToShop;
use Database\Factories\InventoryFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Inventaire d'une boutique : comptage (scans d'IMEI, quantités d'accessoires), revue, puis validation
 * qui règle chaque écart par un mouvement de stock. Un seul inventaire ouvert par boutique.
 */
class Inventory extends Model
{
    /** @use HasFactory<InventoryFactory> */
    use BelongsToShop, HasFactory;

    protected $fillable = ['shop_id', 'status', 'opened_by', 'opened_movement_id', 'validated_by', 'validated_at', 'note', 'below_threshold'];

    protected function casts(): array
    {
        return [
            'status' => InventoryStatus::class,
            'validated_at' => 'datetime',
            'opened_movement_id' => 'integer',
            'below_threshold' => 'array',
        ];
    }

    public function isOpen(): bool
    {
        return $this->status === InventoryStatus::Ouvert;
    }

    public function scans(): HasMany
    {
        return $this->hasMany(InventoryScan::class);
    }

    public function counts(): HasMany
    {
        return $this->hasMany(InventoryCount::class);
    }

    public function lines(): HasMany
    {
        return $this->hasMany(InventoryLine::class);
    }

    public function opener(): BelongsTo
    {
        return $this->belongsTo(User::class, 'opened_by');
    }

    public function validator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'validated_by');
    }
}
