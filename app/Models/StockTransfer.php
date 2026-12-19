<?php

namespace App\Models;

use App\Enums\TransferStatus;
use App\Support\Settings;
use App\Support\ShopContext;
use Carbon\CarbonInterface;
use Database\Factories\StockTransferFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Transfert de stock entre deux boutiques. Il ne porte pas BelongsToShop : il est visible de la boutique
 * d'envoi et de celle de destination (portée « shop » ci-dessous), et de tout pour le patron en vue « toutes ».
 */
class StockTransfer extends Model
{
    /** @use HasFactory<StockTransferFactory> */
    use HasFactory;

    protected $fillable = [
        'from_shop_id', 'to_shop_id', 'number', 'status', 'note', 'sent_by', 'sent_at',
        'received_by', 'received_at', 'cancelled_by', 'cancelled_at', 'cancel_reason',
        'settled_by', 'settled_at', 'settlement_note', 'idempotency_key',
    ];

    protected function casts(): array
    {
        return [
            'status' => TransferStatus::class,
            'sent_at' => 'datetime',
            'received_at' => 'datetime',
            'cancelled_at' => 'datetime',
            'settled_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::addGlobalScope('shop', function (Builder $query) {
            $shopId = app(ShopContext::class)->shopId();

            if ($shopId !== null) {
                $query->where(fn (Builder $q) => $q
                    ->where($q->getModel()->qualifyColumn('from_shop_id'), $shopId)
                    ->orWhere($q->getModel()->qualifyColumn('to_shop_id'), $shopId));
            }
        });
    }

    /** Heure à partir de laquelle un transfert encore en transit est en alerte. */
    public static function alertThreshold(): CarbonInterface
    {
        $hours = (int) app(Settings::class)->get('transfert_alerte_heures', Settings::DEFAULTS['transfert_alerte_heures']);

        return now()->subHours($hours);
    }

    public function isAlert(): bool
    {
        return $this->status === TransferStatus::EnTransit && $this->sent_at->lte(self::alertThreshold());
    }

    public function scopeAlert(Builder $query): void
    {
        $query->where('status', TransferStatus::EnTransit)->where('sent_at', '<=', self::alertThreshold());
    }

    public function fromShop(): BelongsTo
    {
        return $this->belongsTo(Shop::class, 'from_shop_id');
    }

    public function toShop(): BelongsTo
    {
        return $this->belongsTo(Shop::class, 'to_shop_id');
    }

    public function items(): HasMany
    {
        return $this->hasMany(StockTransferItem::class);
    }

    public function extras(): HasMany
    {
        return $this->hasMany(StockTransferExtra::class);
    }

    public function sender(): BelongsTo
    {
        return $this->belongsTo(User::class, 'sent_by');
    }

    public function receiver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'received_by');
    }

    public function canceller(): BelongsTo
    {
        return $this->belongsTo(User::class, 'cancelled_by');
    }

    public function settler(): BelongsTo
    {
        return $this->belongsTo(User::class, 'settled_by');
    }
}
