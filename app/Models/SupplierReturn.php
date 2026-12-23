<?php

namespace App\Models;

use App\Enums\SupplierReturnStatus;
use App\Models\Concerns\BelongsToShop;
use App\Support\Settings;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Articles renvoyés à un fournisseur. `shop_id` est la boutique qui renvoie ; chaque ligne garde sa facture, qui peut
 * être d'une autre boutique (appareil transféré).
 */
class SupplierReturn extends Model
{
    use BelongsToShop;

    protected $fillable = [
        'shop_id', 'supplier_id', 'number', 'status', 'reason', 'sent_by', 'sent_at',
        'closed_by', 'closed_at', 'cancelled_by', 'cancelled_at', 'idempotency_key',
    ];

    protected function casts(): array
    {
        return [
            'status' => SupplierReturnStatus::class,
            'sent_at' => 'datetime',
            'closed_at' => 'datetime',
            'cancelled_at' => 'datetime',
        ];
    }

    /** Date à partir de laquelle un retour encore sans réponse complète est en alerte. */
    public static function alertThreshold(): CarbonInterface
    {
        $days = (int) app(Settings::class)->get('retour_fournisseur_alerte_jours', Settings::DEFAULTS['retour_fournisseur_alerte_jours']);

        return now()->subDays($days);
    }

    public function isAlert(): bool
    {
        return $this->status === SupplierReturnStatus::Envoye && $this->sent_at->lte(self::alertThreshold());
    }

    public function scopeAlert(Builder $query): void
    {
        $query->where('status', SupplierReturnStatus::Envoye)->where('sent_at', '<=', self::alertThreshold());
    }

    public function supplier(): BelongsTo
    {
        return $this->belongsTo(Supplier::class);
    }

    public function lines(): HasMany
    {
        return $this->hasMany(SupplierReturnLine::class);
    }

    public function sender(): BelongsTo
    {
        return $this->belongsTo(User::class, 'sent_by');
    }

    public function closer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'closed_by');
    }

    public function canceller(): BelongsTo
    {
        return $this->belongsTo(User::class, 'cancelled_by');
    }
}
