<?php

namespace App\Models;

use App\Enums\CashMovementType;
use App\Models\Concerns\BelongsToShop;
use Database\Factories\PurchaseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphMany;

/**
 * Arrivage : achat fournisseur. Le total est figé à l'enregistrement ; les paiements sont des lignes de caisse.
 */
class Purchase extends Model
{
    /** @use HasFactory<PurchaseFactory> */
    use BelongsToShop, HasFactory;

    protected $fillable = ['shop_id', 'user_id', 'supplier', 'invoice_number', 'purchased_on', 'total', 'idempotency_key'];

    protected function casts(): array
    {
        return ['purchased_on' => 'date', 'total' => 'integer'];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** Paiements au fournisseur (lignes de caisse rattachées à l'arrivage). */
    public function cashMovements(): MorphMany
    {
        return $this->morphMany(CashMovement::class, 'source');
    }

    /** Déjà payé au fournisseur (les sorties de caisse sont négatives). */
    public function paid(): int
    {
        return -(int) $this->cashMovements()->withoutGlobalScopes()->where('type', CashMovementType::Fournisseur)->sum('amount');
    }

    public function remaining(): int
    {
        return max($this->total - $this->paid(), 0);
    }

    public function movements(): MorphMany
    {
        return $this->morphMany(StockMovement::class, 'document');
    }
}
