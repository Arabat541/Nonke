<?php

namespace App\Models;

use App\Enums\DeviceStatus;
use App\Enums\SupplierReturnOutcome;
use App\Enums\SupplierReturnStatus;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphTo;

/**
 * Ligne d'un retour : un appareil (quantité 1) ou une quantité d'un accessoire. `unit_cost` est le prix d'achat,
 * `stock_cost` le coût à la sortie du stock (prix de revient de l'appareil, coût moyen de l'accessoire).
 */
class SupplierReturnLine extends Model
{
    protected $fillable = [
        'supplier_return_id', 'purchase_id', 'item_type', 'item_id', 'quantity', 'unit_cost', 'stock_cost', 'previous_status',
        'outcome', 'credit_amount', 'replacement_device_id', 'repair_fee', 'scrapped', 'resolved_by', 'resolved_at',
        'note', 'idempotency_key',
    ];

    protected $attributes = ['scrapped' => false];

    protected function casts(): array
    {
        return [
            'quantity' => 'integer',
            'unit_cost' => 'integer',
            'stock_cost' => 'integer',
            'previous_status' => DeviceStatus::class,
            'outcome' => SupplierReturnOutcome::class,
            'credit_amount' => 'integer',
            'repair_fee' => 'integer',
            'scrapped' => 'boolean',
            'resolved_at' => 'datetime',
        ];
    }

    /** Lu sans le filtre de boutique : l'accès se décide sur le retour. */
    public function supplierReturn(): BelongsTo
    {
        return $this->belongsTo(SupplierReturn::class)->withoutGlobalScope('shop');
    }

    /** Lu sans le filtre de boutique : un appareil rendu peut avoir été racheté par une autre. */
    public function item(): MorphTo
    {
        return $this->morphTo()->withoutGlobalScopes();
    }

    /** Facture d'achat ; null pour un non-patron si une autre boutique a acheté l'article (comme Device::purchase). */
    public function purchase(): BelongsTo
    {
        return $this->belongsTo(Purchase::class);
    }

    /** Appareil reçu à la place ; lu sans le filtre de boutique, comme `item`. */
    public function replacementDevice(): BelongsTo
    {
        return $this->belongsTo(Device::class)->withoutGlobalScope('shop');
    }

    public function resolver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'resolved_by');
    }

    public function isDevice(): bool
    {
        return $this->item_type === 'device';
    }

    /** Encore chez le fournisseur, sans réponse. */
    public function isPending(): bool
    {
        return $this->outcome === null && $this->supplierReturn->status === SupplierReturnStatus::Envoye;
    }
}
