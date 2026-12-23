<?php

namespace App\Models;

use App\Enums\MobileNetwork;
use App\Enums\PaymentKind;
use App\Enums\PaymentMethod;
use App\Models\Concerns\BelongsToShop;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

/** Encaissement ou remboursement. On en ajoute, on n'en modifie ni n'en supprime jamais. */
class Payment extends Model
{
    use BelongsToShop;

    public const UPDATED_AT = null;

    protected $fillable = ['shop_id', 'sale_id', 'after_sale_id', 'credit_payment_id', 'kind', 'method', 'network', 'reference', 'amount', 'user_id'];

    protected function casts(): array
    {
        return [
            'kind' => PaymentKind::class,
            'method' => PaymentMethod::class,
            'network' => MobileNetwork::class,
            'amount' => 'integer',
        ];
    }

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('Un paiement ne se modifie pas.'));
        static::deleting(fn () => throw new LogicException('Un paiement ne se supprime pas.'));
    }

    public function sale(): BelongsTo
    {
        return $this->belongsTo(Sale::class);
    }

    public function afterSale(): BelongsTo
    {
        return $this->belongsTo(AfterSale::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
