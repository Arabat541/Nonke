<?php

namespace App\Models;

use App\Enums\PaymentKind;
use App\Enums\SaleStatus;
use App\Models\Concerns\BelongsToShop;
use App\Support\Settings;
use Database\Factories\SaleFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Carbon;
use LogicException;

class Sale extends Model
{
    /** @use HasFactory<SaleFactory> */
    use BelongsToShop, HasFactory;

    protected $fillable = [
        'shop_id', 'customer_id', 'seller_id', 'status', 'number', 'subtotal', 'discount', 'total', 'discount_by',
        'warranty_days', 'validated_by', 'validated_at', 'refused_by', 'refused_at', 'refusal_note', 'paid_at',
        'abandoned_by', 'abandoned_at', 'cancelled_by', 'cancelled_at', 'cancellation_reason', 'idempotency_key',
    ];

    protected static function booted(): void
    {
        static::deleting(fn () => throw new LogicException('Une vente ne se supprime pas : on l\'abandonne ou on l\'annule.'));
    }

    protected function casts(): array
    {
        return [
            'status' => SaleStatus::class,
            'subtotal' => 'integer',
            'discount' => 'integer',
            'total' => 'integer',
            'warranty_days' => 'integer',
            'validated_at' => 'datetime',
            'refused_at' => 'datetime',
            'paid_at' => 'datetime',
            'abandoned_at' => 'datetime',
            'cancelled_at' => 'datetime',
        ];
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    public function seller(): BelongsTo
    {
        return $this->belongsTo(User::class, 'seller_id');
    }

    public function validator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'validated_by');
    }

    public function discountAuthor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'discount_by');
    }

    public function items(): HasMany
    {
        return $this->hasMany(SaleItem::class);
    }

    public function payments(): HasMany
    {
        return $this->hasMany(Payment::class);
    }

    public function afterSales(): HasMany
    {
        return $this->hasMany(AfterSale::class);
    }

    /** Ancien téléphone repris, si cette vente est un troc. Hors portée boutique : qui voit la vente voit sa reprise. */
    public function tradeIn(): HasOne
    {
        return $this->hasOne(TradeIn::class)->withoutGlobalScope('shop');
    }

    public function isTradeIn(): bool
    {
        return $this->tradeIn !== null;
    }

    /** Contrat de crédit, si cette vente est à crédit. Hors portée boutique : qui voit la vente voit son crédit. */
    public function creditPlan(): HasOne
    {
        return $this->hasOne(CreditPlan::class)->withoutGlobalScope('shop');
    }

    public function isCredit(): bool
    {
        return $this->creditPlan !== null;
    }

    /** Ce que le client paie : le total, moins le prix de reprise d'un troc. */
    public function amountDue(): int
    {
        return $this->total - ($this->tradeIn->final_price ?? 0);
    }

    /** Remise maximale sans validation : pourcentage réglé par le patron, appliqué au sous-total. */
    public function discountCap(): int
    {
        return self::capFor($this->subtotal);
    }

    /** Plafond pour un sous-total donné : une seule formule pour l'enregistrement et les changements de remise. */
    public static function capFor(int $subtotal): int
    {
        return (int) floor($subtotal * (int) app(Settings::class)->get('remise_plafond_pct') / 100);
    }

    /**
     * Encaissements moins remboursements, compléments d'échange compris : ils sont payés sur les SAV de la vente
     * (sale_id vide), et le remboursement d'un remplaçant les rend avec la ligne d'origine.
     */
    public function netPaid(): int
    {
        // Les SAV d'abord : un « ou » avec une sous-requête ferait lire toute la table des paiements.
        $afterSales = AfterSale::withoutGlobalScopes()->where('sale_id', $this->id)->pluck('id');
        $totals = Payment::withoutGlobalScopes()->toBase()
            ->where(fn ($query) => $query->where('sale_id', $this->id)
                ->when($afterSales->isNotEmpty(), fn ($q) => $q->orWhereIn('after_sale_id', $afterSales)))
            ->groupBy('kind')->selectRaw('kind, SUM(amount) AS total')->pluck('total', 'kind');

        return (int) ($totals[PaymentKind::Encaissement->value] ?? 0) - (int) ($totals[PaymentKind::Remboursement->value] ?? 0);
    }

    public function displayNumber(): string
    {
        return $this->number ?? 'Vente en attente n° '.$this->id;
    }

    /** Fin de garantie : date d'encaissement + jours ; null sans garantie ou tant que la vente n'est pas payée. */
    public function warrantyEndsAt(): ?Carbon
    {
        if ($this->warranty_days <= 0 || $this->paid_at === null) {
            return null;
        }

        return $this->paid_at->copy()->addDays($this->warranty_days);
    }
}
