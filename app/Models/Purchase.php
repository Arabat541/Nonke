<?php

namespace App\Models;

use App\Enums\PurchaseState;
use App\Enums\SupplierEntryType;
use App\Models\Concerns\BelongsToShop;
use App\Support\SupplierAccount;
use Carbon\CarbonInterface;
use Database\Factories\PurchaseFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphMany;

/**
 * Facture fournisseur (« arrivage » dans le code). Le total est figé à l'enregistrement ; ce qui reste dû est la somme
 * de ses lignes dans le compte fournisseur. `supplier` garde le nom au moment de l'achat.
 */
class Purchase extends Model
{
    /** @use HasFactory<PurchaseFactory> */
    use BelongsToShop, HasFactory;

    /** Lignes qui règlent une facture, en argent ou par un avoir. */
    private const SETTLING = [SupplierEntryType::Paiement, SupplierEntryType::Annulation, SupplierEntryType::ImputationAvoir];

    protected $fillable = ['shop_id', 'user_id', 'supplier', 'supplier_id', 'invoice_number', 'purchased_on', 'due_on', 'warranty_days', 'total', 'idempotency_key'];

    protected function casts(): array
    {
        return ['purchased_on' => 'date', 'due_on' => 'date', 'warranty_days' => 'integer', 'total' => 'integer'];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** La fiche du fournisseur (`supplier` est le nom copié à l'achat). */
    public function supplierRecord(): BelongsTo
    {
        return $this->belongsTo(Supplier::class, 'supplier_id');
    }

    public function ledgerEntries(): HasMany
    {
        return $this->hasMany(SupplierLedgerEntry::class);
    }

    /** « F-001 », ou « Sans numéro (n° 12) » pour une facture saisie sans son numéro. */
    public function displayNumber(): string
    {
        return $this->invoice_number ?: "Sans numéro (n° {$this->id})";
    }

    /** Listes : charge les sommes lues par remaining() et state(), au lieu de deux requêtes par facture. */
    public function scopeWithAccount(Builder $query): void
    {
        $query->addSelect([
            'purchases.*',
            'account_due' => self::accountSum(),
            'account_settled' => self::accountSum(self::SETTLING),
        ]);
    }

    /** Les mêmes règles que state(), en SQL. */
    public function scopeInState(Builder $query, PurchaseState $state): void
    {
        if ($state === PurchaseState::Paye) {
            $query->where(self::accountSum(), '<=', 0);

            return;
        }

        $query->where(self::accountSum(), '>', 0);
        if ($state === PurchaseState::EnRetard) {
            $query->where('due_on', '<', today()->toDateString());

            return;
        }

        $query->where(fn (Builder $q) => $q->whereNull('due_on')->orWhere('due_on', '>=', today()->toDateString()))
            ->where(self::accountSum(self::SETTLING), $state === PurchaseState::Partiel ? '<' : '>=', 0);
    }

    /** Reste dû au fournisseur. */
    public function remaining(): int
    {
        return (int) ($this->getAttributes()['account_due'] ?? SupplierAccount::due($this->id));
    }

    /** Payé en argent, annulations déduites (sans les avoirs utilisés). */
    public function paid(): int
    {
        return -$this->ledgerSum(SupplierEntryType::Paiement, SupplierEntryType::Annulation);
    }

    /** Corrections du compte, en plus ou en moins du total facturé. */
    public function corrections(): int
    {
        return $this->ledgerSum(SupplierEntryType::Correction);
    }

    /** État de règlement ; une facture dont la date limite est aujourd'hui n'est pas en retard. */
    public function state(): PurchaseState
    {
        return match (true) {
            $this->remaining() <= 0 => PurchaseState::Paye,
            $this->due_on !== null && $this->due_on->lt(today()) => PurchaseState::EnRetard,
            (int) ($this->getAttributes()['account_settled'] ?? $this->ledgerSum(...self::SETTLING)) < 0 => PurchaseState::Partiel,
            default => PurchaseState::APayer,
        };
    }

    /** Fin de la garantie du fournisseur ; null sans garantie. */
    public function warrantyEndsOn(): ?CarbonInterface
    {
        return $this->warranty_days > 0 ? $this->purchased_on->copy()->addDays($this->warranty_days) : null;
    }

    /** Garantie absente ou terminée à cette date (aujourd'hui par défaut) ; null si elle court, le dernier jour compris. */
    public function warrantyWarning(?CarbonInterface $on = null): ?string
    {
        $end = $this->warrantyEndsOn();

        return match (true) {
            $end === null => 'sans garantie fournisseur',
            ($on ?? now())->copy()->startOfDay()->gt($end) => 'garantie terminée le '.$end->format('d/m/Y'),
            default => null,
        };
    }

    /** @param  list<SupplierEntryType>  $types  toutes les lignes si vide */
    private static function accountSum(array $types = []): Builder
    {
        return SupplierLedgerEntry::withoutGlobalScopes()->selectRaw('COALESCE(SUM(amount), 0)')
            ->whereColumn('supplier_ledger_entries.purchase_id', 'purchases.id')
            ->when($types !== [], fn (Builder $q) => $q->whereIn('type', $types));
    }

    private function ledgerSum(SupplierEntryType ...$types): int
    {
        return (int) $this->ledgerEntries()->withoutGlobalScopes()->whereIn('type', $types)->sum('amount');
    }

    public function movements(): MorphMany
    {
        return $this->morphMany(StockMovement::class, 'document');
    }
}
