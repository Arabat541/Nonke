<?php

namespace App\Console\Commands;

use App\Models\BackupRun;
use App\Models\Shop;
use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

/** Contrôle avant l'ouverture et après chaque mise à jour. Lecture seule. */
class Check extends Command
{
    protected $signature = 'nonke:check';

    protected $description = 'Vérifie que le serveur est prêt : réglages, planificateur, sauvegarde, comptes';

    public function handle(): int
    {
        $cron = (int) Cache::get('nonke.cron', 0);
        $extensions = array_filter(['pdo_mysql', 'mbstring', 'gd', 'zip', 'sodium', 'zlib', 'curl', 'openssl', 'dom', 'fileinfo'], fn ($name) => ! extension_loaded($name));

        // [libellé, réussi, quoi faire sinon]
        $required = [
            ['Mode production', app()->isProduction(), 'APP_ENV=production dans .env'],
            ['Détails des erreurs cachés', ! config('app.debug'), 'APP_DEBUG=false dans .env'],
            ['Adresse en https', str_starts_with((string) config('app.url'), 'https://'), 'APP_URL=https://… dans .env'],
            ['Cookie de connexion en https seulement', config('session.secure') === true, 'SESSION_SECURE_COOKIE=true dans .env'],
            ['Extensions PHP', $extensions === [], 'À activer chez Hostinger : '.implode(', ', $extensions)],
            ['Dossiers accessibles en écriture', is_writable(storage_path('app')) && is_writable(storage_path('framework')) && is_writable(storage_path('logs')) && is_writable(base_path('bootstrap/cache')), 'Droits de storage/ et bootstrap/cache/'],
            ['Tables à jour', $this->isMigrated(), 'php artisan migrate --force'],
            ['Écrans compilés', is_file(public_path('build/manifest.json')) && ! is_file(public_path('hot')), 'Envoyer public/build (npm run build), sans le fichier public/hot'],
            ['Logos des boutiques visibles', is_dir(public_path('storage')), 'php artisan storage:link'],
            ['Planificateur (moins de 5 minutes)', $cron >= now()->subMinutes(5)->timestamp, 'Tâche cron de chaque minute : php artisan schedule:run'],
            ['Sauvegarde réglée', BackupRun::isConfigured(), 'BACKUP_* dans .env, voir docs/mise-en-service.md'],
            ['Sauvegarde réussie récemment', ! BackupRun::isLate(), 'php artisan nonke:backup, puis lire le message'],
            ['Un patron actif', User::role('patron')->where('is_active', true)->exists(), 'php artisan nonke:create-patron'],
            ["Aucun compte avec le mot de passe d'essai", ! $this->hasDemoPassword(), "Changer le mot de passe de ces comptes, ou repartir d'une base neuve"],
        ];
        $missing = 0;
        foreach ($required as [$label, $ok, $fix]) {
            $missing += $ok ? 0 : 1;
            $ok ? $this->line("<info>OK</info>         $label") : $this->line("<error>À CORRIGER</error> $label : $fix");
        }

        foreach (Shop::active()->orderBy('city')->get() as $shop) {
            $empty = array_keys(array_filter(['adresse' => $shop->address, 'numéro principal' => $shop->phone_1, 'RCCM' => $shop->rccm, 'compte contribuable' => $shop->tax_number], 'blank'));
            if ($empty !== []) {
                $this->line("<comment>À COMPLÉTER</comment> Fiche de {$shop->displayName()} : ".implode(', ', $empty));
            }
        }

        $this->newLine();
        $missing === 0 ? $this->info('Prêt.') : $this->error("$missing point(s) à corriger avant d'ouvrir.");

        return $missing === 0 ? self::SUCCESS : self::FAILURE;
    }

    private function isMigrated(): bool
    {
        $files = array_map(fn ($path) => basename($path, '.php'), glob(database_path('migrations/*.php')));

        return array_diff($files, DB::table('migrations')->pluck('migration')->all()) === [];
    }

    private function hasDemoPassword(): bool
    {
        return User::where('is_active', true)->pluck('password')->contains(fn ($hash) => Hash::check('password', $hash));
    }
}
