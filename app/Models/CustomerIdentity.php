<?php

namespace App\Models;

use App\Enums\IdentityType;
use App\Models\Concerns\BelongsToShop;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

/** Pièce d'identité prise par une boutique ; une correction ajoute une ligne, la dernière sert. */
class CustomerIdentity extends Model
{
    use BelongsToShop;

    protected $fillable = ['shop_id', 'customer_id', 'type', 'number', 'issued_on', 'expires_on', 'photo_path', 'user_id'];

    protected $hidden = ['photo_path'];

    protected function casts(): array
    {
        return ['type' => IdentityType::class, 'issued_on' => 'immutable_date', 'expires_on' => 'immutable_date'];
    }

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException("Une pièce d'identité ne se modifie pas : on en ajoute une."));
        static::deleting(fn () => throw new LogicException("Une pièce d'identité ne se supprime pas."));
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function isExpired(): bool
    {
        return $this->expires_on->isBefore(today());
    }
}
