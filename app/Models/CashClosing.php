<?php

namespace App\Models;

use App\Enums\CashClosingStatus;
use App\Models\Concerns\BelongsToShop;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

/**
 * Clôture du tiroir d'une boutique : comptage (repère et montants figés), vérification par un autre que le compteur,
 * puis clôture qui verse le compté au coffre. Une seule clôture non terminée par boutique ; une clôture terminée
 * ne change plus. Montants en JSON, par poche (clés CashBucket).
 */
class CashClosing extends Model
{
    use BelongsToShop;

    protected $fillable = [
        'shop_id', 'status', 'movement_mark', 'expected', 'counted', 'differences', 'note',
        'counted_by', 'counted_at', 'verified_by', 'verified_at', 'recount_note', 'closed_by', 'closed_at',
    ];

    protected function casts(): array
    {
        return [
            'status' => CashClosingStatus::class,
            'movement_mark' => 'integer',
            'expected' => 'array',
            'counted' => 'array',
            'differences' => 'array',
            'counted_at' => 'datetime',
            'verified_at' => 'datetime',
            'closed_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::updating(function (self $closing) {
            if ($closing->getOriginal('status') === CashClosingStatus::Cloturee) {
                throw new LogicException('Une clôture terminée ne se modifie pas.');
            }
        });
        static::deleting(fn () => throw new LogicException('Une clôture ne se supprime pas.'));
    }

    /** La clôture non terminée de la boutique, s'il y en a une. */
    public static function open(int $shopId): ?self
    {
        return self::withoutGlobalScopes()->where('shop_id', $shopId)
            ->whereIn('status', CashClosingStatus::open())->latest('id')->first();
    }

    /** Repère de la dernière clôture terminée de la boutique (0 s'il n'y en a pas). */
    public static function lastClosedMark(int $shopId): int
    {
        return (int) self::withoutGlobalScopes()->where('shop_id', $shopId)
            ->where('status', CashClosingStatus::Cloturee)->latest('id')->value('movement_mark');
    }

    public function counter(): BelongsTo
    {
        return $this->belongsTo(User::class, 'counted_by');
    }

    public function verifier(): BelongsTo
    {
        return $this->belongsTo(User::class, 'verified_by');
    }

    public function closer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'closed_by');
    }
}
