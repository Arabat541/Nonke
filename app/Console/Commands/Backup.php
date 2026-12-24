<?php

namespace App\Console\Commands;

use App\Actions\RunBackup;
use Illuminate\Console\Command;

class Backup extends Command
{
    protected $signature = 'nonke:backup';

    protected $description = 'Sauvegarde chiffrée de la base et des fichiers privés (lancée chaque jour par le planificateur)';

    public function handle(RunBackup $backup): int
    {
        $run = $backup->handle();
        if ($run->error !== null) {
            $this->error($run->error);

            return self::FAILURE;
        }
        $this->info("Sauvegarde envoyée : {$run->path} (".round($run->database_bytes / 1024)." Ko), {$run->files_sent} fichier(s) nouveau(x), {$run->files_waiting} en attente.");

        return self::SUCCESS;
    }
}
