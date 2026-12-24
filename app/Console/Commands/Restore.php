<?php

namespace App\Console\Commands;

use App\Actions\RunBackup;
use App\Support\Backup\DatabaseRestore;
use App\Support\Backup\SealedFile;
use Illuminate\Console\Command;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use RuntimeException;

class Restore extends Command
{
    protected $signature = 'nonke:restore
        {--dossier= : Dossier où les sauvegardes ont été téléchargées, au lieu de Backblaze}
        {--sans-fichiers : Restaurer la base seulement}';

    protected $description = 'Restaure une sauvegarde dans une base vide, puis les fichiers absents';

    public function handle(): int
    {
        $disk = $this->option('dossier')
            ? Storage::build(['driver' => 'local', 'root' => $this->option('dossier'), 'throw' => true])
            : Storage::disk(config('backup.disk'));

        try {
            $restore = new DatabaseRestore(DB::connection());

            $available = collect($disk->files('base'))->filter(fn ($path) => str_ends_with($path, '.enc'))->sortDesc()->values();
            if ($available->isEmpty()) {
                throw new RuntimeException('Aucune sauvegarde trouvée.');
            }
            $path = $this->choice('Quelle sauvegarde ?', $available->take(40)->all(), 0);
            $secret = (string) $this->secret('Clé secrète des sauvegardes');

            $this->open($disk, $path, $secret, $restore->add(...));
            $restore->finish();
            $this->info('Base restaurée.');

            if (! $this->option('sans-fichiers')) {
                $this->info($this->files($disk, $secret).' fichier(s) restauré(s).');
            }
        } catch (RuntimeException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }
        $this->line('Lancez maintenant : php artisan migrate --force, puis php artisan nonke:check');

        return self::SUCCESS;
    }

    private function files(Filesystem $disk, string $secret): int
    {
        $count = 0;
        foreach (array_keys(RunBackup::FOLDERS) as $name) {
            $local = Storage::disk($name);
            foreach ($disk->allFiles("fichiers/$name") as $source) {
                $target = substr($source, strlen("fichiers/$name/"), -strlen('.enc'));
                if ($local->exists($target)) {
                    continue;
                }
                $temporary = tmpfile();
                $this->open($disk, $source, $secret, fn (string $bytes) => fwrite($temporary, $bytes));
                rewind($temporary);
                $local->writeStream($target, $temporary);
                $count++;
            }
        }

        return $count;
    }

    /** @param  callable(string): mixed  $consume */
    private function open(Filesystem $disk, string $path, string $secret, callable $consume): void
    {
        $in = $disk->readStream($path);
        try {
            SealedFile::read($in, $secret, $consume);
        } finally {
            fclose($in);
        }
    }
}
