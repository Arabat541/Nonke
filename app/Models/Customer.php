<?php

namespace App\Models;

use App\Enums\CreditState;
use App\Enums\CustomerLevel;
use Database\Factories\CustomerFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Spatie\Activitylog\Contracts\Activity as ActivityContract;
use Spatie\Activitylog\LogOptions;
use Spatie\Activitylog\Traits\LogsActivity;

/**
 * Client commun à toutes les boutiques (pas de shop_id : seule la boutique d'origine est gardée).
 * Jamais supprimé, seulement archivé.
 */
class Customer extends Model
{
    /** @use HasFactory<CustomerFactory> */
    use HasFactory, LogsActivity;

    protected $fillable = ['name', 'phone', 'address', 'level', 'origin_shop_id', 'archived_at'];

    protected function casts(): array
    {
        return ['level' => CustomerLevel::class, 'archived_at' => 'datetime'];
    }

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()
            ->useLogName('client')
            ->logOnly(['name', 'phone', 'address', 'archived_at'])
            ->logOnlyDirty()
            ->dontSubmitEmptyLogs();
    }

    public function tapActivity(ActivityContract $activity, string $eventName): void
    {
        $activity->shop_id = null;
    }

    public function originShop(): BelongsTo
    {
        return $this->belongsTo(Shop::class, 'origin_shop_id');
    }

    public function sales(): HasMany
    {
        return $this->hasMany(Sale::class);
    }

    public function creditPlans(): HasMany
    {
        return $this->hasMany(CreditPlan::class);
    }

    public function identities(): HasMany
    {
        return $this->hasMany(CustomerIdentity::class);
    }

    /** Crédit en préparation ou en cours, dans n'importe quelle boutique. */
    public function hasOpenCredit(): bool
    {
        return CreditPlan::withoutGlobalScope('shop')->where('customer_id', $this->id)
            ->whereIn('state', [CreditState::EnPreparation, CreditState::EnCours])->exists();
    }

    /** Une échéance en retard, dans n'importe quelle boutique. */
    public function isLateAnywhere(): bool
    {
        return CreditPlan::withoutGlobalScope('shop')->where('customer_id', $this->id)->late()->exists();
    }

    /**
     * Retards vus de la boutique donnée (null : le patron, toutes boutiques). « elsewhere » ne dit jamais où ni combien.
     *
     * @return array{here: bool, elsewhere: bool}
     */
    public function lateFlags(?int $shopId): array
    {
        $late = fn () => CreditPlan::withoutGlobalScope('shop')->where('customer_id', $this->id)->late();

        return [
            'here' => $late()->when($shopId !== null, fn ($q) => $q->where('shop_id', $shopId))->exists(),
            'elsewhere' => $shopId !== null && $late()->where('shop_id', '!=', $shopId)->exists(),
        ];
    }

    /** Message de refus quand le numéro appartient déjà à une fiche. */
    public function phoneTakenMessage(): string
    {
        return "Ce numéro est déjà celui de {$this->name}".($this->isArchived() ? ' (fiche archivée).' : '.');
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
