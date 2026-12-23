<?php

namespace App\Models;

use Database\Factories\ShopFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Spatie\Activitylog\Contracts\Activity as ActivityContract;
use Spatie\Activitylog\LogOptions;
use Spatie\Activitylog\Traits\LogsActivity;

class Shop extends Model
{
    /** @use HasFactory<ShopFactory> */
    use HasFactory, LogsActivity;

    protected $fillable = [
        'name', 'logo_path', 'city', 'address', 'phone_1', 'phone_2', 'rccm', 'tax_number', 'mobile_money_phone',
        'receipt_prefix', 'thermal_printer', 'a5_printer', 'is_active',
    ];

    protected function casts(): array
    {
        return ['is_active' => 'boolean'];
    }

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()
            ->useLogName('boutiques')
            ->logOnly($this->fillable)
            ->logOnlyDirty()
            ->dontSubmitEmptyLogs();
    }

    /**
     * Une modification de boutique est rangée au journal de cette boutique.
     */
    public function tapActivity(ActivityContract $activity, string $eventName): void
    {
        $activity->shop_id = $this->id;
    }

    /**
     * Nom affiché : « Nonké Abengourou ». Le nom commercial vient de la fiche, jamais du code.
     */
    public function displayName(): string
    {
        return trim($this->name.' '.$this->city);
    }

    public function users(): HasMany
    {
        return $this->hasMany(User::class);
    }

    public function scopeActive(Builder $query): void
    {
        $query->where('is_active', true);
    }
}
