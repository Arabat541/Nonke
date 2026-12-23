<?php

namespace App\Models;

use App\Enums\CashBucket;
use App\Enums\CashMovementType;
use App\Enums\CashPlace;
use App\Enums\MobileNetwork;
use App\Enums\PaymentMethod;
use App\Models\Concerns\BelongsToShop;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use LogicException;

/**
 * Ligne du registre de caisse : entrée (+) ou sortie (−) d'argent dans le tiroir ou le coffre d'une boutique.
 * On en ajoute, on n'en modifie ni n'en supprime jamais. S'écrit par App\Support\Cash.
 */
class CashMovement extends Model
{
    use BelongsToShop;

    public const UPDATED_AT = null;

    protected $fillable = [
        'shop_id', 'place', 'method', 'network', 'reference', 'amount', 'type', 'reason',
        'source_type', 'source_id', 'user_id', 'idempotency_key', 'created_at',
    ];

    protected function casts(): array
    {
        return [
            'place' => CashPlace::class,
            'method' => PaymentMethod::class,
            'network' => MobileNetwork::class,
            'type' => CashMovementType::class,
            'amount' => 'integer',
        ];
    }

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('Une ligne de caisse ne se modifie pas.'));
        static::deleting(fn () => throw new LogicException('Une ligne de caisse ne se supprime pas.'));
    }

    protected function bucket(): Attribute
    {
        return Attribute::get(fn () => CashBucket::of($this->method, $this->network));
    }

    public function source(): MorphTo
    {
        return $this->morphTo();
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
