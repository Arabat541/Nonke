<?php

namespace Tests\Feature;

use App\Actions\RunBackup;
use App\Models\BackupRun;
use App\Models\Customer;
use App\Models\Shop;
use App\Models\User;
use App\Support\Backup\SealedFile;
use Database\Seeders\DatabaseSeeder;
use Database\Seeders\DemoSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Tests\TestCase;

class BackupTest extends TestCase
{
    use RefreshDatabase;

    private string $secret;

    protected function setUp(): void
    {
        parent::setUp();
        foreach (['local', 'public', 'sauvegardes'] as $disk) {
            Storage::fake($disk);
        }
        $keys = SealedFile::newKeys();
        $this->secret = $keys['secret'];
        config(['backup.public_key' => $keys['public'], 'backup.bucket' => 'essai']);
    }

    private function restoreInto(string $database, string $secret): int
    {
        $default = config('database.default');
        config(['database.connections.restauration' => ['database' => $database] + config("database.connections.$default"), 'database.default' => 'restauration']);
        try {
            $path = collect(Storage::disk('sauvegardes')->files('base'))->sortDesc()->first();

            return $this->artisan('nonke:restore')->expectsQuestion('Quelle sauvegarde ?', $path)
                ->expectsQuestion('Clé secrète des sauvegardes', $secret)->run();
        } finally {
            config(['database.default' => $default]);
            DB::purge('restauration');
        }
    }

    /** @param  callable(string): void  $test */
    private function withEmptyDatabase(callable $test): void
    {
        $name = config('database.connections.mysql.database').'_restauration';
        // Autre connexion : créer une base validerait la transaction du test.
        config(['database.connections.admin' => config('database.connections.mysql')]);
        $admin = DB::connection('admin');
        $admin->statement("DROP DATABASE IF EXISTS `$name`");
        $admin->statement("CREATE DATABASE `$name` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
        try {
            $test($name);
        } finally {
            $admin->statement("DROP DATABASE IF EXISTS `$name`");
            DB::purge('admin');
        }
    }

    /** Preuve de la SPEC : tout ce qui est sauvegardé revient, ligne par ligne et photo par photo. */
    public function test_une_sauvegarde_restauree_rend_la_meme_base_et_les_memes_fichiers(): void
    {
        $this->seed([DatabaseSeeder::class, DemoSeeder::class]);
        $odd = "L'é\"toile \\ d'Aby\nligne 2; -- 🙂\tfin\r\0";
        Customer::factory()->create(['name' => $odd]);
        Storage::disk('local')->put('boutiques/1/identites/piece.jpg', $photo = random_bytes(200_000));
        Storage::disk('local')->put('exports/1/rapport.pdf', 'temporaire');
        Storage::disk('public')->put('shops/1/logo.png', 'logo');

        $run = app(RunBackup::class)->handle();
        $this->assertNull($run->error);
        $this->assertNotNull($run->finished_at);

        $files = Storage::disk('sauvegardes')->allFiles();
        $this->assertContains('fichiers/local/boutiques/1/identites/piece.jpg.enc', $files);
        $this->assertStringNotContainsString('exports', implode(' ', $files));
        foreach ($files as $file) {
            $this->assertStringStartsWith("NONKE1\n", Storage::disk('sauvegardes')->get($file));
        }
        $this->assertSame([], glob(storage_path('framework/sau*')));

        Storage::disk('local')->deleteDirectory('boutiques');
        $this->withEmptyDatabase(function (string $name) use ($odd, $photo, $run) {
            $this->assertSame(0, $this->restoreInto($name, $this->secret));
            $this->assertSame($photo, Storage::disk('local')->get('boutiques/1/identites/piece.jpg'));

            $tables = array_column(DB::getSchemaBuilder()->getTables(DB::getDatabaseName()), 'name');
            $this->assertGreaterThan(45, count($tables));
            foreach ($tables as $table) {
                if (in_array($table, [...config('backup.without_rows'), 'backup_runs'], true)) {
                    continue;
                }
                // La base restaurée se lit par l'autre connexion : la transaction du test bloquerait sa suppression.
                $this->assertEquals(DB::select("SELECT * FROM `$table`"), DB::connection('admin')->select("SELECT * FROM `$name`.`$table`"), $table);
                $keys = fn (string $source) => DB::connection('admin')->selectOne("SHOW CREATE TABLE $source")->{'Create Table'};
                $this->assertSame(
                    preg_replace('/AUTO_INCREMENT=\d+ |CHARACTER SET utf8mb4 /', '', $keys('`'.DB::getDatabaseName()."`.`$table`")),
                    preg_replace('/AUTO_INCREMENT=\d+ |CHARACTER SET utf8mb4 /', '', $keys("`$name`.`$table`")), $table);
            }
            $this->assertSame(1, DB::connection('admin')->table("$name.customers")->where('name', $odd)->count());
            $this->assertSame(1, DB::connection('admin')->table("$name.backup_runs")->where('id', $run->id)->count());

            // Une base remplie n'est jamais écrasée.
            $this->artisan('nonke:restore')->expectsOutputToContain("n'est pas vide")->assertFailed();
        });
    }

    public function test_une_mauvaise_cle_ou_un_fichier_abime_n_ouvre_rien(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'nk');
        $plain = random_bytes(65536 * 2);
        SealedFile::write($path, config('backup.public_key'), function (callable $write) use ($plain) {
            foreach (str_split($plain, 1000) as $part) {
                $write($part);
            }
        });
        $sealed = file_get_contents($path);
        unlink($path);
        $read = function (string $bytes, string $secret) {
            $in = fopen('php://memory', 'w+b');
            fwrite($in, $bytes);
            rewind($in);
            $out = '';
            SealedFile::read($in, $secret, function (string $part) use (&$out) {
                $out .= $part;
            });

            return $out;
        };

        $this->assertSame($plain, $read($sealed, $this->secret));
        $flipped = $sealed;
        $flipped[5000] = $flipped[5000] ^ "\x01";
        // Coupé à la fin d'un bloc plein : tous les blocs restants sont valables, seule la marque de fin manque.
        $cut = substr($sealed, 0, -(65536 + 17));
        foreach ([[$sealed, SealedFile::newKeys()['secret']], [$flipped, $this->secret], [$cut, $this->secret], [substr($sealed, 0, 40), $this->secret], ['autre chose', $this->secret], [$sealed, 'abc']] as $i => [$bytes, $secret]) {
            try {
                $read($bytes, $secret);
                $this->fail("Le cas $i aurait dû être refusé.");
            } catch (RuntimeException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_une_photo_deja_envoyee_ne_repart_pas_et_le_reste_attend_son_tour(): void
    {
        Storage::disk('local')->put('boutiques/1/a.jpg', 'a');
        $this->assertSame([1, 0], [($run = app(RunBackup::class)->handle())->files_sent, $run->files_waiting]);
        Storage::disk('local')->put('boutiques/1/b.jpg', 'b');
        $this->assertSame(1, app(RunBackup::class)->handle()->files_sent);

        Storage::disk('local')->put('boutiques/1/c.jpg', 'c');
        config(['backup.files_seconds' => 0]);
        $run = app(RunBackup::class)->handle();
        $this->assertSame([0, 1], [$run->files_sent, $run->files_waiting]);
        $this->assertNotNull($run->finished_at);
    }

    public function test_un_echec_est_note_et_le_patron_est_prevenu(): void
    {
        $this->seed(DatabaseSeeder::class);
        $patron = User::factory()->patron()->create();
        $gerant = User::factory()->gerant(Shop::factory()->create())->create();
        app(RunBackup::class)->handle();
        $this->actingAs($patron)->get('/')->assertDontSee('Sauvegarde en retard');

        $this->travel(37)->hours();
        config(['backup.public_key' => 'illisible']);
        $this->artisan('nonke:backup')->assertFailed();
        $this->assertNull(BackupRun::latest('id')->first()->finished_at);

        $this->assertTask($this->get('/'), 1, 'Sauvegarde en retard');
        $this->get('/reglages')->assertSee('Aucune sauvegarde réussie depuis plus de 36 heures')->assertSee('Clé de sauvegarde invalide');
        $this->app->forgetScopedInstances();
        $this->actingAs($gerant)->get('/')->assertDontSee('Sauvegarde en retard');
    }
}
