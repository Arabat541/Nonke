<?php

namespace App\Models;

use App\Models\Concerns\BelongsToShop;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use LogicException;

/** Paiement d'échéance et son reçu ; une annulation est une ligne de plus, en négatif. Jamais modifié. */
class CreditPayment extends Model
{
    use BelongsToShop;

    public const UPDATED_AT = null;

    protected $fillable = [
        'shop_id', 'credit_plan_id', 'number', 'amount', 'principal', 'penalty', 'balance_after', 'cancels_id',
        'reason', 'user_id', 'idempotency_key',
    ];

    protected function casts(): array
    {
        return ['amount' => 'integer', 'principal' => 'integer', 'penalty' => 'integer', 'balance_after' => 'integer'];
    }

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException("Un paiement d'échéance ne se modifie pas."));
        static::deleting(fn () => throw new LogicException("Un paiement d'échéance ne se supprime pas."));
    }

    public function plan(): BelongsTo
    {
        return $this->belongsTo(CreditPlan::class, 'credit_plan_id')->withoutGlobalScope('shop');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function allocations(): HasMany
    {
        return $this->hasMany(CreditAllocation::class);
    }

    /** Parts par moyen de paiement. */
    public function payments(): HasMany
    {
        return $this->hasMany(Payment::class);
    }

    public function cancellation(): HasOne
    {
        return $this->hasOne(self::class, 'cancels_id');
    }

    public function isCancellation(): bool
    {
        return $this->cancels_id !== null;
    }
}
