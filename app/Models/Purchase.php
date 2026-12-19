<?php

namespace App\Models;

use App\Models\Concerns\BelongsToShop;
use Database\Factories\PurchaseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphMany;

/**
 * Arrivage : achat fournisseur. L'étape 5 y rattachera la sortie de caisse.
 */
class Purchase extends Model
{
    /** @use HasFactory<PurchaseFactory> */
    use BelongsToShop, HasFactory;

    protected $fillable = ['shop_id', 'user_id', 'supplier', 'invoice_number', 'purchased_on', 'idempotency_key'];

    protected function casts(): array
    {
        return ['purchased_on' => 'date'];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function movements(): MorphMany
    {
        return $this->morphMany(StockMovement::class, 'document');
    }
}
