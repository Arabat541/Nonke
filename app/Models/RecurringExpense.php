<?php

namespace App\Models;

use App\Enums\ExpenseRhythm;
use App\Models\Concerns\BelongsToShop;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Spatie\Activitylog\Contracts\Activity as ActivityContract;
use Spatie\Activitylog\LogOptions;
use Spatie\Activitylog\Traits\LogsActivity;

/** Dépense prévue par le patron pour une boutique. L'échéance avance quand elle est approuvée ou ignorée. */
class RecurringExpense extends Model
{
    use BelongsToShop, LogsActivity;

    protected $fillable = ['shop_id', 'label', 'planned_amount', 'rhythm', 'next_due_on', 'approvable_by_manager', 'active'];

    protected $attributes = ['approvable_by_manager' => true, 'active' => true];

    protected function casts(): array
    {
        return [
            'planned_amount' => 'integer',
            'rhythm' => ExpenseRhythm::class,
            'next_due_on' => 'immutable_date',
            'approvable_by_manager' => 'boolean',
            'active' => 'boolean',
        ];
    }

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()
            ->useLogName('caisse')
            ->logOnly(['label', 'planned_amount', 'rhythm', 'next_due_on', 'approvable_by_manager', 'active'])
            ->logOnlyDirty()
            ->dontSubmitEmptyLogs();
    }

    public function tapActivity(ActivityContract $activity, string $eventName): void
    {
        $activity->shop_id = $this->shop_id;
    }

    /** Actives et dont l'échéance est atteinte (calculé à l'affichage, aucune tâche planifiée). */
    public function scopeDue(Builder $query): void
    {
        $query->where('active', true)->whereDate('next_due_on', '<=', today());
    }

    public function shop(): BelongsTo
    {
        return $this->belongsTo(Shop::class);
    }

    public function isDue(): bool
    {
        return $this->active && $this->next_due_on->lte(today());
    }
}
