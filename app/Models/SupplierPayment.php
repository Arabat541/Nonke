<?php

namespace App\Models;

use App\Enums\CashBucket;
use App\Enums\MobileNetwork;
use App\Enums\PaymentMethod;
use App\Enums\SupplierPaymentKind;
use App\Enums\SupplierPaymentSource;
use App\Models\Concerns\BelongsToShop;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Database\Eloquent\Relations\MorphOne;
use LogicException;

/**
 * Paiement à un fournisseur, annulation d'un paiement ou avoir remboursé (`kind`) ; montant toujours positif.
 * Venu de la caisse : une seule ligne de caisse, qui porte le lieu. On en ajoute, on n'en modifie jamais.
 */
class SupplierPayment extends Model
{
    use BelongsToShop;

    public const UPDATED_AT = null;

    protected $fillable = [
        'shop_id', 'supplier_id', 'kind', 'source', 'method', 'network', 'reference', 'amount', 'paid_on',
        'note', 'cancels_id', 'user_id', 'idempotency_key', 'created_at',
    ];

    protected function casts(): array
    {
        return [
            'kind' => SupplierPaymentKind::class,
            'source' => SupplierPaymentSource::class,
            'method' => PaymentMethod::class,
            'network' => MobileNetwork::class,
            'amount' => 'integer',
            'paid_on' => 'date',
        ];
    }

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('Un paiement fournisseur ne se modifie pas.'));
        static::deleting(fn () => throw new LogicException('Un paiement fournisseur ne se supprime pas.'));
    }

    /** Null pour un paiement par banque. */
    protected function bucket(): Attribute
    {
        return Attribute::get(fn () => $this->method ? CashBucket::of($this->method, $this->network) : null);
    }

    public function supplier(): BelongsTo
    {
        return $this->belongsTo(Supplier::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** Annulation de ce paiement, dans la même boutique ; une seule possible (index unique). */
    public function cancellation(): HasOne
    {
        return $this->hasOne(self::class, 'cancels_id')->withoutGlobalScope('shop');
    }

    /** Le paiement que cette annulation annule. */
    public function cancelled(): BelongsTo
    {
        return $this->belongsTo(self::class, 'cancels_id')->withoutGlobalScope('shop');
    }

    /** « Tiroir », « Coffre », « Banque » ou « Hors caisse ». Lit la ligne de caisse : la charger avec les listes. */
    public function placeLabel(): string
    {
        return $this->cashMovement?->place->label() ?? $this->source->label();
    }

    /** « Tiroir, Espèces » ; « Banque » seul. */
    public function meansLabel(): string
    {
        return implode(', ', array_filter([$this->placeLabel(), $this->bucket?->label()]));
    }

    /** Lignes du compte écrites par ce paiement : une par facture réglée. */
    public function ledgerEntries(): MorphMany
    {
        return $this->morphMany(SupplierLedgerEntry::class, 'document');
    }

    /** Toujours dans la boutique du paiement, déjà filtré : lue même si le patron consulte une autre boutique. */
    public function cashMovement(): MorphOne
    {
        return $this->morphOne(CashMovement::class, 'source')->withoutGlobalScope('shop');
    }
}
