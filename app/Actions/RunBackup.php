<?php

namespace App\Actions;

use App\Models\BackupRun;
use App\Support\Backup\DatabaseDump;
use App\Support\Backup\SealedFile;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

/**
 * Envoie la base entière dans `base/`, puis dans `fichiers/` les photos, contrats signés et logos qui n'y sont pas encore
 * (ils ne changent jamais). Rien n'est effacé ici : les 30 jours de `base/` sont une règle de l'espace Backblaze.
 */
class RunBackup
{
    /** Disque local => dossier à garder. */
    public const FOLDERS = ['local' => 'boutiques', 'public' => 'shops'];

    public function handle(): BackupRun
    {
        $run = BackupRun::create();
        try {
            if (! BackupRun::isConfigured()) {
                throw new RuntimeException("La sauvegarde n'est pas réglée : BACKUP_PUBLIC_KEY et BACKUP_B2_* manquent dans le fichier .env.");
            }
            $disk = Storage::disk(config('backup.disk'));

            $path = 'base/nonke-'.now()->format('Y-m-d-His').'.sql.gz.enc';
            $bytes = $this->send($disk, $path, fn (callable $write) => (new DatabaseDump(DB::connection()))->write($write));
            $run->update(['path' => $path, 'database_bytes' => $bytes]);

            $this->sendFiles($disk, $run);
            $run->update(['finished_at' => now()]);
        } catch (Throwable $e) {
            report($e);
            $run->update(['error' => Str::limit($e->getMessage(), 250)]);
        }

        return $run;
    }

    private function sendFiles(Filesystem $disk, BackupRun $run): void
    {
        $known = array_flip($disk->allFiles('fichiers'));
        $until = microtime(true) + config('backup.files_seconds');
        $sent = $waiting = 0;

        foreach (self::FOLDERS as $name => $folder) {
            $local = Storage::disk($name);
            foreach ($local->allFiles($folder) as $file) {
                $target = "fichiers/$name/$file.enc";
                if (isset($known[$target])) {
                    continue;
                }
                if (microtime(true) >= $until) {
                    $waiting++;

                    continue;
                }
                $this->send($disk, $target, function (callable $write) use ($local, $file) {
                    $in = $local->readStream($file);
                    while (! feof($in)) {
                        $write((string) fread($in, 65536));
                    }
                    fclose($in);
                });
                $sent++;
            }
        }
        $run->update(['files_sent' => $sent, 'files_waiting' => $waiting]);
    }

    /** Chiffre sur place puis envoie : rien n'est jamais écrit en clair, et la taille reçue est vérifiée. */
    private function send(Filesystem $disk, string $path, callable $produce): int
    {
        $temporary = tempnam(storage_path('framework'), 'sauvegarde');
        try {
            SealedFile::write($temporary, config('backup.public_key'), $produce);
            $stream = fopen($temporary, 'rb');
            $disk->writeStream($path, $stream);
            if (is_resource($stream)) {
                fclose($stream);
            }
            clearstatcache(true, $temporary);
            $size = filesize($temporary);
            if ($disk->size($path) !== $size) {
                throw new RuntimeException("Envoi incomplet : $path");
            }

            return $size;
        } finally {
            @unlink($temporary);
        }
    }
}
