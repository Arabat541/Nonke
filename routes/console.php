<?php

use App\Models\BackupRun;
use App\Models\ReportExport;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Schedule;
use Illuminate\Support\Facades\Storage;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Artisan::command('nonke:purge-exports', function () {
    ReportExport::where('expires_at', '<=', now())->eachById(function (ReportExport $export) {
        // Le fichier d'abord : une ligne restée sans fichier se retente, un fichier sans ligne serait oublié.
        if ($export->path === null || Storage::disk('local')->delete($export->path)) {
            $export->delete();
        }
    });
})->purpose('Supprimer les fichiers de rapports expirés');

// Hostinger : une seule tâche cron, `schedule:run` chaque minute. `proc_open` y est désactivé, donc rien ne passe par
// Schedule::command (qui lance un autre processus) : tout tourne dans celui-ci.
Schedule::call(fn () => Artisan::call('queue:work', ['--stop-when-empty' => true, '--max-time' => 50, '--memory' => 512]))
    ->everyMinute()->name('file-attente')->withoutOverlapping(10);
Schedule::call(fn () => Artisan::call('nonke:purge-exports'))->hourly()->name('purge-exports');
// Une sauvegarde par jour, dès minuit passé ; si elle échoue (réseau, Backblaze), nouvel essai chaque heure.
Schedule::call(fn () => Artisan::call('nonke:backup'))->hourlyAt(10)->name('sauvegarde')->withoutOverlapping(120)
    ->when(fn () => BackupRun::isConfigured() && ! BackupRun::where('finished_at', '>=', today())->exists());
// Trace du planificateur, lue par nonke:check.
Schedule::call(fn () => Cache::forever('nonke.cron', now()->timestamp))->everyMinute()->name('battement');
