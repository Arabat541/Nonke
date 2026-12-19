<?php

namespace App\Models;

use App\Enums\DeviceStatus;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphTo;

/**
 * Ligne d'un transfert : un appareil (quantité 1) ou une ligne d'accessoire de la boutique d'envoi.
 * Les articles se lisent sans le filtre de boutique : ceux d'un transfert reçu ne sont plus chez l'envoyeur.
 */
class StockTransferItem extends Model
{
    protected $fillable = [
        'stock_transfer_id', 'item_type', 'item_id', 'quantity_sent', 'quantity_received',
        'previous_status', 'unit_cost', 'resolution',
    ];

    protected function casts(): array
    {
        return [
            'quantity_sent' => 'integer',
            'quantity_received' => 'integer',
            'unit_cost' => 'integer',
            'previous_status' => DeviceStatus::class,
        ];
    }

    public function transfer(): BelongsTo
    {
        return $this->belongsTo(StockTransfer::class, 'stock_transfer_id');
    }

    public function item(): MorphTo
    {
        return $this->morphTo()->withoutGlobalScopes();
    }

    public function isDevice(): bool
    {
        return $this->item_type === 'device';
    }

    /** Écart à la réception : reçu − envoyé (null tant que la réception n'est pas faite). */
    public function difference(): ?int
    {
        return $this->quantity_received === null ? null : $this->quantity_received - $this->quantity_sent;
    }
}
