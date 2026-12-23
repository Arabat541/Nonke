<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

/** Part d'un paiement sur une échéance, datée ; négative pour une annulation, à la date du paiement annulé. */
class CreditAllocation extends Model
{
    public $timestamps = false;

    protected $fillable = ['credit_payment_id', 'installment_id', 'paid_on', 'principal', 'penalty'];

    protected function casts(): array
    {
        return ['paid_on' => 'immutable_date', 'principal' => 'integer', 'penalty' => 'integer'];
    }

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('Une répartition ne se modifie pas.'));
        static::deleting(fn () => throw new LogicException('Une répartition ne se supprime pas.'));
    }

    public function installment(): BelongsTo
    {
        return $this->belongsTo(Installment::class);
    }
}
