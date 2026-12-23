<?php

namespace App\Models;

use App\Enums\PurchaseState;
use App\Enums\SupplierEntryType;
use App\Models\Concerns\BelongsToShop;
use App\Support\SupplierAccount;
use Carbon\CarbonInterface;
use Database\Factories\PurchaseFactory;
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

    /** Reste dû au fournisseur. */
    public function remaining(): int
    {
        return SupplierAccount::due($this->id);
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
            $this->ledgerSum(SupplierEntryType::Paiement, SupplierEntryType::Annulation, SupplierEntryType::ImputationAvoir) < 0 => PurchaseState::Partiel,
            default => PurchaseState::APayer,
        };
    }

    /** Fin de la garantie du fournisseur ; null sans garantie. */
    public function warrantyEndsOn(): ?CarbonInterface
    {
        return $this->warranty_days > 0 ? $this->purchased_on->copy()->addDays($this->warranty_days) : null;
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
