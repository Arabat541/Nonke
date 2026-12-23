<?php

namespace App\Models;

use Database\Factories\SupplierFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Spatie\Activitylog\Contracts\Activity as ActivityContract;
use Spatie\Activitylog\LogOptions;
use Spatie\Activitylog\Traits\LogsActivity;

/**
 * Fournisseur commun à toutes les boutiques (pas de shop_id). Jamais supprimé, seulement archivé.
 */
class Supplier extends Model
{
    /** @use HasFactory<SupplierFactory> */
    use HasFactory, LogsActivity;

    protected $fillable = [
        'name', 'contact_name', 'phone', 'phone2', 'city', 'address',
        'payment_terms_days', 'warranty_days', 'note', 'archived_at',
    ];

    protected function casts(): array
    {
        return ['payment_terms_days' => 'integer', 'warranty_days' => 'integer', 'archived_at' => 'datetime'];
    }

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()
            ->useLogName('fournisseur')
            ->logFillable()
            ->logOnlyDirty()
            ->dontSubmitEmptyLogs();
    }

    public function tapActivity(ActivityContract $activity, string $eventName): void
    {
        /** @var Activity $activity */
        $activity->sharedRecord = true;
    }

    /** Arrivages de la boutique consultée (portée de Purchase). */
    public function purchases(): HasMany
    {
        return $this->hasMany(Purchase::class);
    }

    /** Message de refus quand le nom est déjà celui d'une fiche. */
    public function nameTakenMessage(): string
    {
        return "Ce fournisseur existe déjà : {$this->name}".($this->isArchived() ? ' (fiche archivée).' : '.');
    }

    public function scopeActive(Builder $query): void
    {
        $query->whereNull('archived_at');
    }

    public function isArchived(): bool
    {
        return $this->archived_at !== null;
    }
}
