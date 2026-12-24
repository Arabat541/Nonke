<?php

namespace Tests\Feature;

use App\Actions\Cash\ApproveRecurringExpense;
use App\Actions\Cash\SkipRecurringExpense;
use App\Enums\CashBucket;
use App\Enums\CashMovementType;
use App\Enums\CashPlace;
use App\Enums\ExpenseRhythm;
use App\Exceptions\StockRuleViolation;
use App\Models\Activity;
use App\Models\CashMovement;
use App\Models\RecurringExpense;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Concerns\BuildsCash;
use Tests\TestCase;

class RecurringExpenseTest extends TestCase
{
    use BuildsCash, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpSales();
        $this->travelTo('2027-01-31 10:00:00');
        $this->cashIn($this->a, CashPlace::Tiroir, CashBucket::Especes, 500000);
    }

    private function rent(string $due = '2027-01-31', array $attributes = []): RecurringExpense
    {
        return RecurringExpense::create($attributes + [
            'shop_id' => $this->a->id, 'label' => 'Loyer', 'planned_amount' => 50000,
            'rhythm' => ExpenseRhythm::Mensuel, 'next_due_on' => $due,
        ]);
    }

    private function approve($actor, RecurringExpense $expense, int $amount = 50000): CashMovement
    {
        $this->actAs($actor);

        return app(ApproveRecurringExpense::class)->handle($actor, $expense, CashPlace::Tiroir, CashBucket::Especes, $amount, null, $expense->next_due_on->toDateString());
    }

    public function test_a_approuver_a_l_echeance(): void
    {
        $this->rent('2027-02-01');
        $this->actAs($this->gerantA);
        $this->assertSame(0, RecurringExpense::due()->count());

        $this->travelTo('2027-02-01 08:00:00');
        $this->assertSame(1, RecurringExpense::due()->count());

        $this->rent('2027-01-01', ['label' => 'Inactive', 'active' => false]);
        $this->assertSame(1, RecurringExpense::due()->count());
    }

    public function test_gerant_approuve_au_montant_prevu(): void
    {
        $expense = $this->rent();

        $movement = $this->approve($this->gerantA, $expense);

        $this->assertSame(-50000, $movement->amount);
        $this->assertSame(CashMovementType::Depense, $movement->type);
        $this->assertSame($this->gerantA->id, $movement->user_id);
        $this->assertSame($expense->id, (int) $movement->source_id);
        $this->assertSame('Loyer – échéance du 31/01/2027', $movement->reason);
        $this->assertSame('2027-02-28', $expense->fresh()->next_due_on->toDateString());
        $this->assertTrue(Activity::where('log_name', 'caisse')->where('description', 'Dépense récurrente approuvée')->exists());
    }

    public function test_autre_montant_refuse_au_gerant_accepte_du_patron(): void
    {
        $expense = $this->rent();

        try {
            $this->approve($this->gerantA, $expense, 40000);
            $this->fail('Montant différent accepté du gérant.');
        } catch (StockRuleViolation $e) {
            $this->assertStringContainsString('Le gérant approuve au montant prévu', $e->errors['amount']);
        }
        $this->assertSame(0, CashMovement::where('type', CashMovementType::Depense)->count());

        $movement = $this->approve($this->patron, $expense, 40000);
        $this->assertSame(-40000, $movement->amount);
    }

    public function test_non_approuvable_par_le_gerant(): void
    {
        $expense = $this->rent('2027-01-31', ['approvable_by_manager' => false]);

        $this->assertFalse(ApproveRecurringExpense::allowed($this->gerantA, $expense));
        $this->expectException(AuthorizationException::class);
        try {
            $this->approve($this->gerantA, $expense);
        } finally {
            $this->assertSame(0, CashMovement::where('type', CashMovementType::Depense)->count());
            $this->assertTrue(ApproveRecurringExpense::allowed($this->patron, $expense));
        }
    }

    public function test_gerant_d_une_autre_boutique_refuse(): void
    {
        $this->assertFalse(ApproveRecurringExpense::allowed($this->gerantB, $this->rent()));
    }

    public function test_fin_de_mois(): void
    {
        $this->assertSame('2027-02-28', $this->rent()->rhythm->next($this->rent()->next_due_on)->toDateString());
        $leap = ExpenseRhythm::Mensuel->next(CarbonImmutable::parse('2028-01-31'));
        $this->assertSame('2028-02-29', $leap->toDateString());
        $this->assertSame('2027-02-07', ExpenseRhythm::Hebdomadaire->next(CarbonImmutable::parse('2027-01-31'))->toDateString());
    }

    public function test_echeances_en_retard_une_par_une(): void
    {
        $expense = $this->rent('2026-12-01');

        $first = $this->approve($this->gerantA, $expense);
        $second = $this->approve($this->gerantA, $expense->fresh());

        $this->assertSame('Loyer – échéance du 01/12/2026', $first->reason);
        $this->assertSame('Loyer – échéance du 01/01/2027', $second->reason);
        $this->assertSame('2027-02-01', $expense->fresh()->next_due_on->toDateString());

        // La troisième échéance (1er février) n'est pas encore atteinte.
        $this->expectException(StockRuleViolation::class);
        $this->approve($this->gerantA, $expense->fresh());
    }

    public function test_double_envoi_ne_paie_qu_une_echeance(): void
    {
        $expense = $this->rent('2026-12-01');
        $url = route('depenses.approve.store', $expense->id);
        $form = ['place' => 'tiroir', 'bucket' => 'especes', 'amount' => 50000, 'due_on' => '2026-12-01'];

        $this->actingAs($this->gerantA)->post($url, $form)->assertRedirect(route('caisse.index'));
        $this->actingAs($this->gerantA)->post($url, $form)->assertSessionHasErrors('expense');

        $this->assertSame(1, CashMovement::where('type', CashMovementType::Depense)->count());
        $this->assertSame('2027-01-01', $expense->fresh()->next_due_on->toDateString());
    }

    public function test_double_saut_n_avance_qu_une_fois(): void
    {
        $expense = $this->rent('2026-12-01');
        $url = route('depenses.skip', $expense->id);
        $form = ['note' => 'Payé par le patron', 'due_on' => '2026-12-01'];

        $this->actingAs($this->patron)->post($url, $form)->assertRedirect(route('caisse.index'));
        $this->actingAs($this->patron)->post($url, $form)->assertSessionHasErrors('expense');

        $this->assertSame('2027-01-01', $expense->fresh()->next_due_on->toDateString());
    }

    public function test_saut_par_le_patron_note_obligatoire(): void
    {
        $expense = $this->rent();
        $this->actAs($this->patron);

        try {
            app(SkipRecurringExpense::class)->handle($this->patron, $expense, '  ', '2027-01-31');
            $this->fail('Saut sans note accepté.');
        } catch (StockRuleViolation $e) {
            $this->assertArrayHasKey('note', $e->errors);
        }

        app(SkipRecurringExpense::class)->handle($this->patron, $expense, 'Payé par le patron', '2027-01-31');

        $this->assertSame('2027-02-28', $expense->fresh()->next_due_on->toDateString());
        $this->assertSame(0, CashMovement::where('type', CashMovementType::Depense)->count());
        $this->assertTrue(Activity::where('description', 'Échéance ignorée')->exists());

        $this->expectException(AuthorizationException::class);
        app(SkipRecurringExpense::class)->handle($this->gerantA, $expense, 'Non', '2027-01-31');
    }

    public function test_vendeur_ne_peut_pas_approuver(): void
    {
        $expense = $this->rent();
        $this->vendeurA->givePermissionTo('caisse.sortie');

        $this->assertFalse(ApproveRecurringExpense::allowed($this->vendeurA, $expense));
        $this->expectException(AuthorizationException::class);
        $this->approve($this->vendeurA, $expense);
    }

    public function test_ecrans(): void
    {
        $expense = $this->rent();

        $this->actingAs($this->gerantA)->get(route('caisse.index'))->assertOk()->assertSee('Dépenses à approuver')->assertSee('Loyer');
        $this->actingAs($this->gerantA)->get(route('depenses.approve', $expense->id))->assertOk()->assertSee('readonly', false);
        $this->assertTask($this->actingAs($this->gerantA)->get('/')->assertOk(), 1, 'Dépense à approuver');
        $this->actingAs($this->vendeurA)->get(route('depenses.approve', $expense->id))->assertForbidden();
        $this->actingAs($this->gerantA)->get(route('boutiques.depenses.create', $this->a))->assertForbidden();

        $this->actingAs($this->gerantA)->post(route('depenses.approve.store', $expense->id), [
            'place' => 'tiroir', 'bucket' => 'especes', 'amount' => 50000, 'due_on' => '2027-01-31',
        ])->assertRedirect(route('caisse.index'));
        $this->assertSame('2027-02-28', $expense->fresh()->next_due_on->toDateString());

        $this->actingAs($this->gerantA)->post(route('depenses.skip', $expense->id), ['note' => 'x', 'due_on' => '2027-01-31'])->assertForbidden();
    }

    public function test_le_patron_gere_les_depenses_d_une_boutique(): void
    {
        $this->actingAs($this->patron)->get(route('boutiques.edit', $this->a))->assertOk()->assertSee('Dépenses récurrentes');
        $this->actingAs($this->patron)->post(route('boutiques.depenses.store', $this->a), [
            'label' => 'Électricité', 'planned_amount' => 20000, 'rhythm' => 'hebdomadaire', 'next_due_on' => '2027-02-05', 'active' => 1,
        ])->assertRedirect(route('boutiques.edit', $this->a));

        $expense = RecurringExpense::withoutGlobalScopes()->where('label', 'Électricité')->firstOrFail();
        $this->assertSame($this->a->id, $expense->shop_id);
        $this->assertFalse($expense->approvable_by_manager);

        $this->actingAs($this->patron)->put(route('boutiques.depenses.update', [$this->a, $expense->id]), [
            'label' => 'Électricité', 'planned_amount' => 25000, 'rhythm' => 'mensuel', 'next_due_on' => '2027-02-05',
            'approvable_by_manager' => 1, 'active' => 1,
        ])->assertRedirect();
        $this->assertSame(25000, $expense->fresh()->planned_amount);
        $this->actingAs($this->patron)->get(route('boutiques.depenses.edit', [$this->a, $expense->id]))->assertOk();
        $this->actingAs($this->patron)->get(route('boutiques.depenses.edit', [$this->b, $expense->id]))->assertNotFound();
        $this->actingAs($this->patron)->get(route('journal.index'))->assertOk();
    }
}
