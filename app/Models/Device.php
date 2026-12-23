<?php

namespace App\Models;

use App\Enums\AfterSaleStatus;
use App\Enums\DeviceCondition;
use App\Enums\DeviceOrigin;
use App\Enums\DeviceStatus;
use App\Enums\SaleStatus;
use App\Models\Concerns\BelongsToShop;
use Database\Factories\DeviceFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Spatie\Activitylog\Contracts\Activity as ActivityContract;
use Spatie\Activitylog\LogOptions;
use Spatie\Activitylog\Traits\LogsActivity;

/**
 * Un téléphone ou une tablette, suivi par son IMEI. Ne se supprime jamais.
 */
class Device extends Model
{
    /** @use HasFactory<DeviceFactory> */
    use BelongsToShop, HasFactory, LogsActivity;

    /** Le journal « prix » ne trace que les changements, pas la création (elle figure dans l'historique de l'arrivage). */
    protected static $recordEvents = ['updated'];

    protected $fillable = [
        'shop_id', 'phone_model_id', 'imei', 'condition', 'status', 'origin',
        'acquisition_cost', 'repair_cost', 'sale_price', 'storage', 'color', 'purchase_id',
    ];

    protected $attributes = ['repair_cost' => 0, 'lock_status' => 'aucun'];

    protected function casts(): array
    {
        return [
            'condition' => DeviceCondition::class,
            'status' => DeviceStatus::class,
            'origin' => DeviceOrigin::class,
            'acquisition_cost' => 'integer',
            'repair_cost' => 'integer',
            'sale_price' => 'integer',
        ];
    }

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()
            ->useLogName('prix')
            ->logOnly(['sale_price'])
            ->logOnlyDirty()
            ->dontSubmitEmptyLogs();
    }

    public function tapActivity(ActivityContract $activity, string $eventName): void
    {
        $activity->shop_id = $this->shop_id;
    }

    /** Prix de revient : prix d'achat (ou de reprise) + coût de réparation. */
    public function costPrice(): int
    {
        return (int) $this->acquisition_cost + (int) $this->repair_cost;
    }

    /** Vendable : en stock ou prêt à vendre, avec un prix de vente enregistré. */
    public function isSellable(): bool
    {
        return in_array($this->status, DeviceStatus::sellable(), true) && $this->sale_price !== null;
    }

    public function isNew(): bool
    {
        return $this->condition === DeviceCondition::Neuf;
    }

    public function phoneModel(): BelongsTo
    {
        return $this->belongsTo(PhoneModel::class);
    }

    /** Facture du dernier achat ; null pour un troc, et pour un non-patron si une autre boutique l'a acheté. */
    public function purchase(): BelongsTo
    {
        return $this->belongsTo(Purchase::class);
    }

    public function movements(): MorphMany
    {
        return $this->morphMany(StockMovement::class, 'item');
    }

    /** Vente non encaissée (en attente, refusée, à encaisser) qui réserve cet appareil. */
    public function pendingSale(): ?Sale
    {
        $saleId = SaleItem::where('item_type', $this->getMorphClass())->where('item_id', $this->id)
            ->whereHas('sale', fn ($q) => $q->whereIn('status', [SaleStatus::EnAttente, SaleStatus::Refusee, SaleStatus::AEncaisser]))
            ->latest('id')->value('sale_id');

        return $saleId ? Sale::find($saleId) : null;
    }

    /** SAV en cours (à décider ou en réparation) sur cet appareil. */
    public function openAfterSale(): ?AfterSale
    {
        return AfterSale::withoutGlobalScope('shop')->where('device_id', $this->id)
            ->whereIn('status', [AfterSaleStatus::Ouvert, AfterSaleStatus::EnReparation])
            ->latest('id')->first();
    }
}
