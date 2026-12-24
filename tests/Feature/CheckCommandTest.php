<?php

namespace Tests\Feature;

use App\Models\BackupRun;
use App\Models\Shop;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

class CheckCommandTest extends TestCase
{
    use RefreshDatabase;

    public function test_le_controle_signale_ce_qui_manque_puis_dit_pret(): void
    {
        $this->seed(DatabaseSeeder::class);
        $patron = User::factory()->patron()->create();
        Shop::factory()->create(['rccm' => null]);

        $this->assertSame(1, Artisan::call('nonke:check'));
        $output = Artisan::output();
        foreach (['Mode production', 'Planificateur', 'Sauvegarde réglée', "mot de passe d'essai"] as $label) {
            $this->assertMatchesRegularExpression('/À CORRIGER .*'.preg_quote($label, '/').'/u', $output);
        }
        $this->assertStringContainsString('À COMPLÉTER', $output);

        $patron->update(['password' => 'mangue74']);
        $this->app['env'] = 'production';
        config(['app.debug' => false, 'app.url' => 'https://nonke.test', 'session.secure' => true, 'backup.public_key' => 'x', 'backup.bucket' => 'x']);
        Cache::forever('nonke.cron', now()->timestamp);
        BackupRun::create(['finished_at' => now()]);
        Artisan::call('nonke:check');
        // Ces deux points dépendent de l'ordinateur qui lance les tests.
        $left = array_filter(explode("\n", Artisan::output()), fn ($line) => str_contains($line, 'À CORRIGER') && ! preg_match('/Écrans compilés|Logos des boutiques/u', $line));
        $this->assertSame([], $left);
    }
}
