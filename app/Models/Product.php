<?php

namespace App\Models;

use App\Models\Concerns\BelongsToShop;
use Database\Factories\ProductFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Spatie\Activitylog\Contracts\Activity as ActivityContract;
use Spatie\Activitylog\LogOptions;
use Spatie\Activitylog\Traits\LogsActivity;

/**
 * Ligne de stock d'un accessoire dans une boutique. La quantité change seulement avec un mouvement de stock.
 */
class Product extends Model
{
    /** @use HasFactory<ProductFactory> */
    use BelongsToShop, HasFactory, LogsActivity;

    protected static $recordEvents = ['updated'];

    protected $fillable = ['shop_id', 'accessory_id', 'quantity', 'alert_threshold', 'average_cost', 'sale_price'];

    protected $attributes = ['quantity' => 0, 'alert_threshold' => 0, 'average_cost' => 0];

    protected function casts(): array
    {
        return [
            'quantity' => 'integer',
            'alert_threshold' => 'integer',
            'average_cost' => 'integer',
            'sale_price' => 'integer',
        ];
    }

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()
            ->useLogName('prix')
            ->logOnly(['sale_price', 'alert_threshold'])
            ->logOnlyDirty()
            ->dontSubmitEmptyLogs();
    }

    public function tapActivity(ActivityContract $activity, string $eventName): void
    {
        $activity->shop_id = $this->shop_id;
    }

    public function isBelowThreshold(): bool
    {
        return $this->alert_threshold > 0 && $this->quantity <= $this->alert_threshold;
    }

    public function accessory(): BelongsTo
    {
        return $this->belongsTo(Accessory::class);
    }

    public function movements(): MorphMany
    {
        return $this->morphMany(StockMovement::class, 'item');
    }
}
