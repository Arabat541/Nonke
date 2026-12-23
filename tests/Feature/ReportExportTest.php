<?php

namespace Tests\Feature;

use App\Jobs\GenerateReportExport;
use App\Models\Customer;
use App\Models\ReportExport;
use App\Models\User;
use App\Support\Reports\ReportRegistry;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use PhpOffice\PhpSpreadsheet\Cell\Cell;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Cell\DefaultValueBinder;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use Tests\Feature\Concerns\BuildsCredits;
use Tests\Feature\Concerns\ReadsReports;
use Tests\TestCase;

class ReportExportTest extends TestCase
{
    use BuildsCredits, ReadsReports, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-12-10 09:00:00');
        Storage::fake('local');
        $this->setUpSales();
        $this->gerantA->givePermissionTo('rapports.voir');
    }

    /** Demande laissée en attente, comme en production avant le passage du planificateur. */
    private function request(User $user, string $report, string $format = 'xlsx', array $input = []): ReportExport
    {
        Bus::fake();
        $this->actAs($user);
        $this->post('/rapports/fichiers', $input + ['rapport' => $report, 'format' => $format, 'idempotency_key' => (string) Str::uuid()])
            ->assertSessionHasNoErrors()->assertRedirect('/rapports/fichiers');
        Bus::assertDispatchedTimes(GenerateReportExport::class, 1);

        return ReportExport::latest('id')->firstOrFail();
    }

    /** Traite la demande sans utilisateur connecté. */
    private function process(ReportExport $export): ReportExport
    {
        Auth::logout();
        app()->forgetScopedInstances();
        (new GenerateReportExport($export->id))->handle();

        return $export->refresh();
    }

    private function open(ReportExport $export): Spreadsheet
    {
        // Le lecteur garderait sinon les règles d'écriture de nos feuilles, qui changent les nombres lus en textes.
        Cell::setValueBinder(new DefaultValueBinder);

        return IOFactory::load(Storage::disk('local')->path($export->path));
    }

    public function test_excel_meme_total_que_l_ecran_et_textes_jamais_en_formules(): void
    {
        $this->sell(['imeis' => [$this->deviceIn($this->a)->imei], 'payments' => $this->cash(250000)]);
        $this->customer = Customer::factory()->create(['name' => '=HYPERLINK("http://x")']);
        $this->actAs($this->patron);
        $this->trade($this->creditDevice($this->a));

        $sheet = $this->open($this->process($this->request($this->patron, 'benefice')))->getSheet(0);
        $cells = $sheet->toArray(null, false, false);
        $this->assertSame('Bénéfice par téléphone', $cells[0][0]);
        $this->assertTrue($sheet->getStyle('A'.count($cells))->getFont()->getBold());
        $this->assertStringContainsString('Préparé le 10/12/2026', implode(' ', array_column($cells, 0)));
        $total = $this->report('benefice')['Total de la période']->total;
        $this->assertEquals(['Total', $total['units'], $total['revenue'], $total['cost'], $total['profit']], end($cells));
        $this->assertSame([DataType::TYPE_NUMERIC, '#,##0'], [$sheet->getCell('C'.count($cells))->getDataType(), $sheet->getStyle('C'.count($cells))->getNumberFormat()->getFormatCode()]);

        $trades = $this->open($this->process($this->request($this->patron, 'trocs-dettes')))->getSheet(0);
        $found = null;
        foreach ($trades->getRowIterator() as $row) {
            foreach ($row->getCellIterator() as $cell) {
                $found = str_starts_with((string) $cell->getValue(), '=') ? $cell : $found;
            }
        }
        $this->assertSame([DataType::TYPE_STRING, '=HYPERLINK("http://x")'], [$found->getDataType(), $found->getValue()]);
    }

    public function test_chaque_rapport_dans_les_deux_formats(): void
    {
        $this->sell(['imeis' => [$this->deviceIn($this->a)->imei], 'payments' => $this->cash(250000)]);
        foreach (ReportRegistry::for($this->patron) as $report) {
            foreach (['pdf' => '%PDF', 'xlsx' => 'PK'] as $format => $magic) {
                $export = $this->process($this->request($this->patron, $report->key(), $format));
                $this->assertSame(ReportExport::READY, $export->status, $report->key());
                $this->assertStringStartsWith($magic, Storage::disk('local')->get($export->path));
            }
        }
        $this->actingAs($this->patron)->get("/rapports/fichiers/{$export->id}")->assertOk()->assertDownload('nonke-achats-et-qualite-par-fournisseur-2026-12-10.xlsx');
    }

    public function test_le_gerant_recoit_sa_boutique_sans_couts(): void
    {
        $this->sell(['imeis' => [$this->deviceIn($this->b)->imei], 'payments' => $this->cash(250000)], $this->vendeurB);
        $this->actAs($this->patron);
        $own = $this->deviceIn($this->a);
        $other = $this->deviceIn($this->b);
        $export = $this->process($this->request($this->gerantA, 'stock', input: ['boutiques' => [$this->b->id]]));
        $this->assertSame([$this->a->id], $export->filters['boutiques']);
        $this->assertFalse($export->with_costs);
        $text = json_encode(array_map(fn ($s) => $s->toArray(), $this->open($export)->getAllSheets()));
        $this->assertStringContainsString($own->imei, $text);
        $this->assertStringNotContainsString($other->imei, $text);
        $this->assertStringNotContainsString('revient', $text);
    }

    public function test_droit_retire_ou_boutique_changee_avant_la_tache_ou_le_telechargement(): void
    {
        $ready = $this->process($this->request($this->gerantA, 'stock'));
        $waiting = $this->request($this->gerantA, 'stock');
        $this->gerantA->update(['shop_id' => $this->b->id]);
        $this->assertSame(ReportExport::FAILED, $this->process($waiting)->status);
        $this->assertStringContainsString('ont changé', $waiting->error);
        $this->assertNull($waiting->path);
        $this->actAs($this->gerantA->fresh());
        $this->get("/rapports/fichiers/{$ready->id}")->assertForbidden();
        $this->gerantA->update(['shop_id' => $this->a->id]);

        // Un fichier fait avec les coûts ne se lit plus sans le droit de les voir.
        $this->gerantA->givePermissionTo('marges.voir');
        $costs = $this->process($this->request($this->gerantA->fresh(), 'stock'));
        $this->actAs($this->gerantA->fresh());
        $this->get("/rapports/fichiers/{$costs->id}")->assertOk();
        $this->gerantA->revokePermissionTo('marges.voir');
        $this->actAs($this->gerantA->fresh());
        $this->get("/rapports/fichiers/{$costs->id}")->assertForbidden();

        $blocked = $this->request($this->gerantA->fresh(), 'stock');
        $this->gerantA->update(['is_active' => false]);
        $this->assertSame(ReportExport::FAILED, $this->process($blocked)->status);
    }

    public function test_fichier_lu_par_son_auteur_seul_puis_supprime_apres_7_jours(): void
    {
        $export = $this->process($this->request($this->gerantA, 'stock'));
        $this->actAs($this->patron);
        $this->get("/rapports/fichiers/{$export->id}")->assertNotFound();
        $this->post("/rapports/fichiers/{$export->id}/relancer")->assertNotFound();
        $this->get('/rapports/fichiers')->assertOk()->assertDontSee('Télécharger');
        $this->actAs($this->gerantA);
        $this->get('/rapports/fichiers')->assertSee('Télécharger');

        $this->travel(6)->days();
        $this->artisan('nonke:purge-exports');
        $this->get("/rapports/fichiers/{$export->id}")->assertOk();
        $this->travel(1)->days();
        $this->get("/rapports/fichiers/{$export->id}")->assertNotFound();
        $this->artisan('nonke:purge-exports');
        Storage::disk('local')->assertMissing($export->path);
        $this->assertDatabaseCount('report_exports', 0);
    }

    public function test_trop_de_lignes_echec_et_relance(): void
    {
        $line = ['shop_id' => $this->a->id, 'user_id' => $this->patron->id, 'place' => 'tiroir', 'method' => 'especes', 'amount' => 1, 'type' => 'ajustement', 'created_at' => now()];
        DB::table('cash_movements')->insert(array_fill(0, 1001, $line));
        $this->actAs($this->patron);
        $this->post('/rapports/fichiers', ['rapport' => 'caisse', 'format' => 'pdf', 'idempotency_key' => 'x'])->assertSessionHasErrors('format');
        $this->assertDatabaseCount('report_exports', 0);

        $export = $this->request($this->patron, 'caisse');
        $this->get('/rapports/fichiers')->assertSee('En préparation')->assertDontSee('Relancer');
        (new GenerateReportExport($export->id))->failed(null);
        $this->get('/rapports/fichiers')->assertSee('La préparation a échoué')->assertSee('Relancer');
        $this->travel(1)->minutes();
        $this->post("/rapports/fichiers/{$export->id}/relancer");
        $this->post("/rapports/fichiers/{$export->id}/relancer");
        Bus::assertDispatchedTimes(GenerateReportExport::class, 2);
        $this->assertSame(ReportExport::READY, $this->process($export)->status);

        $this->travel(16)->minutes();
        $stuck = $this->request($this->patron, 'caisse');
        $this->travel(16)->minutes();
        $this->get('/rapports/fichiers')->assertSee('Relancer');
        $this->assertTrue($stuck->fresh()->canRetry());
    }

    public function test_la_file_se_vide_sans_lancer_de_processus(): void
    {
        config(['queue.default' => 'database']);
        $this->actAs($this->patron);
        $this->post('/rapports/fichiers', ['rapport' => 'caisse', 'format' => 'pdf', 'idempotency_key' => 'x']);
        $this->assertDatabaseCount('jobs', 1);
        $this->artisan('schedule:run');
        $this->assertDatabaseCount('jobs', 0);
        $this->assertSame(ReportExport::READY, ReportExport::sole()->status);
    }
}
