<?php

namespace App\Models;

use App\Enums\CashPlace;
use App\Enums\MobileNetwork;
use App\Enums\PaymentMethod;
use App\Models\Concerns\BelongsToShop;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

/** Fin de réparation d'un appareil du stock : coût et, s'il est > 0, sa ligne de caisse. En ajout seul. */
class DeviceRepair extends Model
{
    use BelongsToShop;

    public const UPDATED_AT = null;

    protected $fillable = [
        'shop_id', 'device_id', 'cost', 'place', 'method', 'network', 'reference', 'note', 'user_id', 'idempotency_key',
    ];

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('Une réparation ne se modifie pas.'));
        static::deleting(fn () => throw new LogicException('Une réparation ne se supprime pas.'));
    }

    protected function casts(): array
    {
        return ['cost' => 'integer', 'place' => CashPlace::class, 'method' => PaymentMethod::class, 'network' => MobileNetwork::class];
    }

    public function device(): BelongsTo
    {
        return $this->belongsTo(Device::class)->withoutGlobalScope('shop');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
