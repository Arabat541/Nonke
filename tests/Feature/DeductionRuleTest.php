<?php

namespace Tests\Feature;

use App\Exceptions\StockRuleViolation;
use App\Models\Activity;
use App\Models\DeductionRule;
use App\Support\TradeInForm;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Concerns\BuildsTradeIns;
use Tests\TestCase;

/** Déductions réglables et formulaire d'état du troc. */
class DeductionRuleTest extends TestCase
{
    use BuildsTradeIns, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpSales();
    }

    /** @return array<string, array{leger: int, grave: int}> */
    private function amounts(array $changes = []): array
    {
        return array_replace_recursive(DeductionRule::amounts(), $changes);
    }

    public function test_montants_a_zero_au_depart(): void
    {
        $this->assertCount(13, DeductionRule::amounts());
        $this->assertSame(0, array_sum(array_map('array_sum', DeductionRule::amounts())));
    }

    public function test_patron_change_les_montants(): void
    {
        $this->actAs($this->patron);
        $this->get(route('reglages.edit'))->assertOk()->assertSee(route('reglages.deductions.edit'));
        $this->get(route('reglages.deductions.edit'))->assertOk()->assertSee('Santé de la batterie');
        $this->put(route('reglages.deductions.update'), ['amounts' => $this->amounts(['fissures' => ['grave' => 15000]])])
            ->assertSessionHasNoErrors()->assertRedirect(route('reglages.deductions.edit'));

        $this->assertSame(15000, DeductionRule::amounts()['fissures']['grave']);
        $log = Activity::withoutGlobalScopes()->where('log_name', 'reglages')->sole();
        $this->assertNull($log->shop_id);
        $this->assertSame(['fissures.grave' => 0], $log->properties['old']);
        $this->assertSame(['fissures.grave' => 15000], $log->properties['attributes']);
        $this->get(route('journal.index'))->assertOk()->assertSee('Fissures : défaut grave')->assertSee(fcfa(15000));

        // Sans changement : aucune ligne de journal de plus.
        $this->put(route('reglages.deductions.update'), ['amounts' => $this->amounts()]);
        $this->assertSame(1, Activity::withoutGlobalScopes()->where('log_name', 'reglages')->count());
    }

    public function test_montants_invalides(): void
    {
        $this->actAs($this->patron);
        foreach ([-1, 1.5, 'beaucoup', ''] as $bad) {
            $this->put(route('reglages.deductions.update'), ['amounts' => $this->amounts(['micro' => ['leger' => $bad]])])
                ->assertSessionHasErrors('amounts.micro.leger');
        }
        $this->assertSame(0, DeductionRule::count());
    }

    public function test_reserve_a_parametres_gerer(): void
    {
        foreach ([$this->gerantA, $this->vendeurA] as $user) {
            $this->actAs($user);
            $this->get(route('reglages.deductions.edit'))->assertForbidden();
            $this->put(route('reglages.deductions.update'), ['amounts' => $this->amounts()])->assertForbidden();
        }
    }

    public function test_prix_suggere_jamais_sous_zero(): void
    {
        $this->deductions(['fissures' => ['grave' => 15000], 'micro' => ['leger' => 2000]]);
        $checks = TradeInForm::check($this->answers(['fissures' => 'grave', 'micro' => 'leger']));

        $this->assertSame(83000, TradeInForm::suggested(100000, $checks));
        $this->assertSame(0, TradeInForm::suggested(10000, $checks));
    }

    public static function blocking(): array
    {
        return array_map(fn ($point) => [$point], array_combine(array_keys(TradeInForm::BLOCKING), array_keys(TradeInForm::BLOCKING)));
    }

    #[DataProvider('blocking')]
    public function test_chaque_cas_bloquant(string $point): void
    {
        try {
            TradeInForm::check($this->answers([$point => 'non']));
            $this->fail('Refus attendu.');
        } catch (StockRuleViolation $e) {
            $this->assertStringStartsWith('Troc impossible', $e->errors["trade.answers.$point"]);
        }
    }

    public function test_reponse_manquante(): void
    {
        foreach (['tactile' => null, 'sans_credit' => null, 'boutons' => 'moyen', 'reparable' => 'peut-être'] as $point => $answer) {
            try {
                TradeInForm::check($this->answers([$point => $answer]));
                $this->fail('Refus attendu.');
            } catch (StockRuleViolation $e) {
                $this->assertArrayHasKey("trade.answers.$point", $e->errors);
            }
        }
    }
}
