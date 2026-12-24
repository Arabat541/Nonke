<?php

namespace App\Models;

use App\Models\Concerns\BelongsToShop;
use App\Support\CreditPenalty;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Échéance d'un crédit. Remplacée tant que le contrat n'est pas signé, jamais supprimée ensuite. */
class Installment extends Model
{
    use BelongsToShop;

    protected $fillable = ['shop_id', 'credit_plan_id', 'position', 'due_on', 'amount'];

    protected $attributes = ['paid_amount' => 0, 'penalty_paid' => 0, 'penalty_waived' => 0];

    protected function casts(): array
    {
        return [
            'position' => 'integer', 'due_on' => 'immutable_date', 'amount' => 'integer',
            'paid_amount' => 'integer', 'penalty_paid' => 'integer', 'penalty_waived' => 'integer',
        ];
    }

    public function plan(): BelongsTo
    {
        // Hors portée boutique : la portée est celle de l'échéance elle-même.
        return $this->belongsTo(CreditPlan::class, 'credit_plan_id')->withoutGlobalScope('shop');
    }

    public function allocations(): HasMany
    {
        return $this->hasMany(CreditAllocation::class);
    }

    public function remaining(): int
    {
        return $this->amount - $this->paid_amount;
    }

    /** Date passée et montant non payé en entier ; due aujourd'hui, elle n'est pas en retard. */
    public function isOverdue(): bool
    {
        return $this->remaining() > 0 && $this->isPast();
    }

    /** Compare les dates en texte : une liste de crédits pose cette question des milliers de fois. */
    private function isPast(): bool
    {
        return substr((string) $this->attributes['due_on'], 0, 10) < today()->toDateString();
    }

    public function daysLate(): int
    {
        return $this->isOverdue() ? (int) $this->due_on->diffInDays(today()) : 0;
    }

    /** Pénalité due à ce jour : ajoutée, moins payée, moins réduite par le patron. */
    public function penaltyDue(): int
    {
        // Rien n'a pu s'ajouter avant l'échéance : inutile de lire les paiements.
        if (! $this->isPast()) {
            return 0;
        }

        $accrued = CreditPenalty::accrued(
            $this->amount, $this->due_on,
            $this->allocations->map(fn (CreditAllocation $a) => ['on' => $a->paid_on->toDateString(), 'principal' => $a->principal])->all(),
            $this->plan->penaltyTerms(), today()->toImmutable(),
        );

        return max(0, $accrued - $this->penalty_paid - $this->penalty_waived);
    }

    public function statusLabel(): string
    {
        return match (true) {
            $this->remaining() === 0 => 'Payée',
            $this->isOverdue() => 'En retard',
            $this->paid_amount > 0 => 'Payée en partie',
            default => 'À venir',
        };
    }
}
