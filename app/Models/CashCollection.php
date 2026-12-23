<?php

namespace App\Models;

use App\Models\Concerns\BelongsToShop;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

/** Collecte du coffre d'une boutique : ce qui était attendu et ce qui a été emporté, par poche. On en ajoute, rien d'autre. */
class CashCollection extends Model
{
    use BelongsToShop;

    public const UPDATED_AT = null;

    protected $fillable = ['shop_id', 'expected', 'collected', 'note', 'user_id', 'idempotency_key'];

    protected function casts(): array
    {
        return ['expected' => 'array', 'collected' => 'array'];
    }

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('Une collecte ne se modifie pas.'));
        static::deleting(fn () => throw new LogicException('Une collecte ne se supprime pas.'));
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
