<?php

namespace App\Models;

use App\Enums\CreditRhythm;
use App\Enums\CreditState;
use App\Enums\SaleStatus;
use App\Models\Concerns\BelongsToShop;
use App\Support\Settings;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Collection;
use LogicException;

/**
 * Crédit attaché à une vente : acompte, échéancier, contrat, état. Avant la signature, les accords suivent le statut de
 * la vente. Retard, défaut et pénalités se calculent à la lecture, avec le barème copié au contrat.
 */
class CreditPlan extends Model
{
    use BelongsToShop;

    /** Échéances consécutives impayées à partir desquelles un crédit peut être en défaut avant sa dernière date (article 10 du contrat). */
    public const DEFAULT_INSTALLMENTS = 3;

    protected $fillable = [
        'shop_id', 'sale_id', 'customer_id', 'customer_identity_id', 'device_id', 'number', 'state', 'deposit', 'rhythm',
        'installment_amount', 'reference_name', 'reference_phone', 'reference_link', 'needs_patron',
        'patron_approved_by', 'patron_approved_at',
    ];

    protected function casts(): array
    {
        return [
            'state' => CreditState::class,
            'rhythm' => CreditRhythm::class,
            'deposit' => 'integer',
            'installment_amount' => 'integer',
            'needs_patron' => 'boolean',
            'patron_approved_at' => 'datetime',
            'issued_on' => 'immutable_date',
            'contract' => 'array',
            'penalty_value' => 'integer',
            'penalty_grace_days' => 'integer',
            'penalty_cap' => 'integer',
            'default_days' => 'integer',
            'notice_days' => 'integer',
            'signed_at' => 'datetime',
            'withdrawal_ends_on' => 'immutable_date',
            'signed_photos' => 'array',
            'formal_notice_at' => 'datetime',
            'settled_at' => 'datetime',
            'closed_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::deleting(fn () => throw new LogicException('Un crédit ne se supprime pas.'));
    }

    public function sale(): BelongsTo
    {
        return $this->belongsTo(Sale::class);
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    public function identity(): BelongsTo
    {
        return $this->belongsTo(CustomerIdentity::class, 'customer_identity_id');
    }

    public function device(): BelongsTo
    {
        // Hors portée boutique : la fiche peut avoir resservi ailleurs après un crédit soldé.
        return $this->belongsTo(Device::class)->withoutGlobalScope('shop');
    }

    public function installments(): HasMany
    {
        return $this->hasMany(Installment::class)->orderBy('position');
    }

    public function creditPayments(): HasMany
    {
        return $this->hasMany(CreditPayment::class)->orderBy('id');
    }

    public function patronApprover(): BelongsTo
    {
        return $this->belongsTo(User::class, 'patron_approved_by');
    }

    public function displayNumber(): string
    {
        return $this->number ?? "Crédit en préparation n° {$this->id}";
    }

    /** Acompte minimum, en FCFA, au franc supérieur. */
    public static function minimumDeposit(int $total): int
    {
        return (int) ceil($total * (int) app(Settings::class)->get('credit_acompte_min_pct') / 100);
    }

    /** @return array{type: string, value: int, rhythm: string, grace: int, cap: ?int} */
    public function penaltyTerms(): array
    {
        return [
            'type' => (string) $this->penalty_type, 'value' => (int) $this->penalty_value, 'rhythm' => (string) $this->penalty_rhythm,
            'grace' => (int) $this->penalty_grace_days, 'cap' => $this->penalty_cap,
        ];
    }

    /** Remise au-dessus du plafond, pas encore validée. */
    public function awaitsDiscount(): bool
    {
        return $this->sale->status === SaleStatus::EnAttente
            && $this->sale->validated_at === null && $this->sale->discount > $this->sale->discountCap();
    }

    /** Client en retard, accord du patron pas encore donné. */
    public function awaitsPatron(): bool
    {
        return $this->sale->status === SaleStatus::EnAttente && $this->needs_patron && $this->patron_approved_at === null;
    }

    /** Contrat imprimable, à signer ; valable le jour de son impression seulement. */
    public function awaitsSignature(): bool
    {
        return $this->state === CreditState::EnPreparation && $this->sale->status === SaleStatus::AEncaisser && $this->issued_on !== null;
    }

    public function isContractOfToday(): bool
    {
        return $this->issued_on !== null && $this->issued_on->isSameDay(today());
    }

    /** Part du prix pas encore payée, hors pénalités. */
    public function balance(): int
    {
        return (int) $this->installments->sum(fn (Installment $i) => $i->remaining());
    }

    /** Versé sur le prix : acompte et échéances, sans les pénalités. */
    public function principalPaid(): int
    {
        return $this->deposit + (int) $this->installments->sum('paid_amount');
    }

    public function penaltiesDue(): int
    {
        return $this->isRunning() ? (int) $this->installments->sum(fn (Installment $i) => $this->penaltyOf($i)) : 0;
    }

    /** Tout ce que le client doit encore à ce jour. */
    public function owed(): int
    {
        return $this->isRunning() ? $this->balance() + $this->penaltiesDue() : 0;
    }

    public function penaltyOf(Installment $installment): int
    {
        return $installment->setRelation('plan', $this)->penaltyDue();
    }

    public function isRunning(): bool
    {
        return $this->state === CreditState::EnCours;
    }

    /** @return Collection<int, Installment> échéances en retard, de la plus ancienne à la plus récente */
    public function overdue(): Collection
    {
        return $this->isRunning() ? $this->installments->filter->isOverdue()->values() : collect();
    }

    public function isLate(): bool
    {
        return $this->overdue()->isNotEmpty();
    }

    public function daysLate(): int
    {
        return $this->overdue()->first()?->daysLate() ?? 0;
    }

    /** Dû maintenant : échéances en retard et leurs pénalités. */
    public function overdueAmount(): int
    {
        return (int) $this->overdue()->sum(fn (Installment $i) => $i->remaining() + $this->penaltyOf($i));
    }

    /**
     * Trois échéances impayées de suite, ou la dernière date du contrat passée (un crédit d'une ou deux échéances n'en aura
     * jamais trois) ; dans les deux cas, le délai de retard est atteint. Un paiement règle la plus ancienne d'abord : les
     * échéances en retard se suivent toujours.
     */
    public function isInDefault(): bool
    {
        $overdue = $this->overdue();

        return $overdue->isNotEmpty() && $this->daysLate() >= (int) $this->default_days
            && ($overdue->count() >= self::DEFAULT_INSTALLMENTS || today()->gt($this->installments->max('due_on')));
    }

    /** Fin du délai laissé par la mise en demeure ; null si aucune n'a été envoyée pour le retard actuel. */
    public function noticeEndsOn(): ?CarbonInterface
    {
        $oldest = $this->overdue()->first();

        return $oldest && $this->formal_notice_at?->gt($oldest->due_on)
            ? $this->formal_notice_at->copy()->startOfDay()->addDays((int) $this->notice_days) : null;
    }

    public function nextInstallment(): ?Installment
    {
        return $this->isRunning() ? $this->installments->first(fn (Installment $i) => $i->remaining() > 0) : null;
    }

    /** Dernier jour où le client peut se rétracter ; aucun paiement avant le lendemain. */
    public function inWithdrawalPeriod(): bool
    {
        return $this->isRunning() && ! today()->gt($this->withdrawal_ends_on);
    }

    public function scopeLate(Builder $query): void
    {
        $query->where('state', CreditState::EnCours)->whereHas('installments', fn ($q) => $q->withoutGlobalScope('shop')
            ->where('due_on', '<', today()->toDateString())->whereColumn('paid_amount', '<', 'amount'));
    }

    /** Crédit non soldé de cet appareil, dans n'importe quelle boutique : il ne se rachète pas et ne s'échange pas. */
    public static function unpaidOn(Device $device): ?self
    {
        return self::withoutGlobalScope('shop')->where('device_id', $device->id)->where('state', CreditState::EnCours)->first();
    }
}
