<?php

namespace App\Models;

use App\Enums\DeviceStatus;
use App\Enums\MovementType;
use App\Models\Concerns\BelongsToShop;
use App\Support\Settings;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use LogicException;

/** Ancien téléphone repris dans un troc : évaluation, prix, déclaration du client. Le statut est celui de la vente. */
class TradeIn extends Model
{
    use BelongsToShop;

    protected $fillable = [
        'shop_id', 'sale_id', 'device_id', 'phone_model_id', 'imei', 'storage', 'color', 'label', 'starting_value',
        'deductions', 'suggested_price', 'final_price', 'declared_at', 'declared_to', 'previous_status', 'returned_at',
    ];

    protected static function booted(): void
    {
        static::deleting(fn () => throw new LogicException('Une reprise ne se supprime pas.'));
    }

    protected function casts(): array
    {
        return [
            'starting_value' => 'integer',
            'deductions' => 'integer',
            'suggested_price' => 'integer',
            'final_price' => 'integer',
            'declared_at' => 'datetime',
            'previous_status' => DeviceStatus::class,
            'returned_at' => 'datetime',
        ];
    }

    public function sale(): BelongsTo
    {
        return $this->belongsTo(Sale::class);
    }

    public function device(): BelongsTo
    {
        // Hors portée boutique : le téléphone repris peut avoir été transféré depuis.
        return $this->belongsTo(Device::class)->withoutGlobalScope('shop');
    }

    public function phoneModel(): BelongsTo
    {
        return $this->belongsTo(PhoneModel::class);
    }

    public function declaredTo(): BelongsTo
    {
        return $this->belongsTo(User::class, 'declared_to');
    }

    public function checks(): HasMany
    {
        return $this->hasMany(TradeInCheck::class)->orderBy('id');
    }

    /** Prix de reprise accepté sans validation : prix suggéré + plafond de remise, au franc inférieur. */
    public static function capFor(int $suggested): int
    {
        return $suggested + intdiv($suggested * (int) app(Settings::class)->get('remise_plafond_pct'), 100);
    }

    /**
     * L'ancien téléphone s'il peut encore être rendu au client : dans la boutique du troc, ni vendu ni réservé ni
     * parti, et entré en dernier par ce troc (sa fiche peut avoir resservi depuis). Null sinon.
     */
    public function returnableDevice(): ?Device
    {
        if ($this->device_id === null || $this->returned_at !== null) {
            return null;
        }

        $device = Device::withoutGlobalScope('shop')->find($this->device_id);
        $entry = StockMovement::withoutGlobalScope('shop')
            ->where('item_type', 'device')->where('item_id', $this->device_id)
            ->whereIn('type', [MovementType::Troc, MovementType::Achat, MovementType::RemplacementFournisseur])
            ->latest('id')->first();

        $here = $device->shop_id === $this->shop_id
            && in_array($device->status, [DeviceStatus::AReparer, ...DeviceStatus::sellable()], true)
            && $entry?->type === MovementType::Troc && $entry->document_type === 'sale' && $entry->document_id === $this->sale_id;

        return $here ? $device : null;
    }
}
