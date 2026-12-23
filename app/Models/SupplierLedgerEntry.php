<?php

namespace App\Models;

use App\Enums\SupplierEntryType;
use App\Models\Concerns\BelongsToShop;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use LogicException;

/**
 * Ligne du compte d'un fournisseur dans une boutique : + la boutique doit plus, − elle doit moins.
 * On en ajoute, on n'en modifie ni n'en supprime jamais. S'écrit par App\Support\SupplierAccount.
 */
class SupplierLedgerEntry extends Model
{
    use BelongsToShop;

    public const UPDATED_AT = null;

    protected $fillable = [
        'shop_id', 'supplier_id', 'purchase_id', 'type', 'amount', 'reason',
        'document_type', 'document_id', 'user_id', 'idempotency_key', 'created_at',
    ];

    protected function casts(): array
    {
        return ['type' => SupplierEntryType::class, 'amount' => 'integer'];
    }

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('Une ligne de compte fournisseur ne se modifie pas.'));
        static::deleting(fn () => throw new LogicException('Une ligne de compte fournisseur ne se supprime pas.'));
    }

    public function supplier(): BelongsTo
    {
        return $this->belongsTo(Supplier::class);
    }

    public function purchase(): BelongsTo
    {
        return $this->belongsTo(Purchase::class);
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
