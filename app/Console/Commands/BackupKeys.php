<?php

namespace App\Console\Commands;

use App\Support\Backup\SealedFile;
use Illuminate\Console\Command;

class BackupKeys extends Command
{
    protected $signature = 'nonke:backup-keys';

    protected $description = 'Crée la paire de clés des sauvegardes (à lancer sur un ordinateur du patron, pas sur le serveur)';

    public function handle(): int
    {
        if (app()->isProduction()) {
            $this->error('À lancer sur un ordinateur du patron : la clé secrète ne doit jamais passer par le serveur.');

            return self::FAILURE;
        }
        $keys = SealedFile::newKeys();

        $this->line('Clé publique, à mettre dans le fichier .env du serveur :');
        $this->line("BACKUP_PUBLIC_KEY={$keys['public']}");
        $this->newLine();
        $this->line('Clé SECRÈTE, à imprimer et à garder en deux endroits sûrs, jamais sur le serveur ni dans un message :');
        $this->line($keys['secret']);
        $this->newLine();
        $this->warn('Sans la clé secrète, aucune sauvegarde ne peut être relue. Elle ne sera plus affichée : notez-la avant de fermer.');

        return self::SUCCESS;
    }
}
