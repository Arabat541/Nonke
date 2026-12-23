<?php

namespace App\Models;

use App\Support\Reports\ReportFilters;
use App\Support\Reports\ReportRegistry;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Fichier d'un rapport demandé par un utilisateur, préparé en tâche de fond et gardé 7 jours. Lisible de son auteur seul :
 * il n'appartient à aucune boutique, les boutiques lues sont dans `filters`.
 */
#[Fillable(['user_id', 'report', 'format', 'filters', 'status', 'path', 'error', 'with_costs', 'expires_at', 'idempotency_key'])]
class ReportExport extends Model
{
    public const PENDING = 'en_attente';

    public const READY = 'pret';

    public const FAILED = 'echec';

    public const FORMATS = ['pdf' => 'PDF', 'xlsx' => 'Excel'];

    /** Lignes au-delà desquelles la mémoire du serveur ne suffit plus. */
    public const LIMITS = ['pdf' => 1000, 'xlsx' => 20000];

    public const DAYS_KEPT = 7;

    /** Après ce délai sans résultat, la demande peut être relancée. */
    public const STUCK_MINUTES = 15;

    protected function casts(): array
    {
        return ['filters' => 'array', 'with_costs' => 'boolean', 'expires_at' => 'datetime'];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function title(): string
    {
        return ReportRegistry::find($this->report)?->title() ?? $this->report;
    }

    public function formatLabel(): string
    {
        return self::FORMATS[$this->format];
    }

    public function canRetry(): bool
    {
        return $this->status === self::FAILED || ($this->status === self::PENDING && $this->updated_at->lte(now()->subMinutes(self::STUCK_MINUTES)));
    }

    /** L'auteur garde-t-il, maintenant, le droit de lire ce contenu ? */
    public function readableBy(User $user): bool
    {
        return $this->user_id === $user->id && $user->is_active
            && (ReportRegistry::find($this->report)?->allowed($user) ?? false)
            && ReportFilters::mayRead($user, $this->filters['boutiques'] ?? [])
            && (! $this->with_costs || $user->can('marges.voir'));
    }
}
