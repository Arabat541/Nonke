<?php

namespace App\Models;

use Database\Factories\ShopFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\Storage;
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

    /** Logo des reçus, dans la page elle-même (data:) : le ticket et le PDF ne chargent aucun fichier. */
    public function receiptLogo(bool $thermal = false): string
    {
        $disk = Storage::disk('public');
        [$type, $bytes] = $this->logo_path && $disk->exists($this->logo_path)
            ? [$disk->mimeType($this->logo_path), $disk->get($this->logo_path)]
            : ($thermal ? ['image/png', file_get_contents(public_path('img/logo-ticket.png'))]
                // JPEG : le même logo en PNG transparent alourdit chaque PDF.
                : ['image/jpeg', file_get_contents(public_path('img/logo-recu.jpg'))]);

        return "data:$type;base64,".base64_encode($bytes);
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
