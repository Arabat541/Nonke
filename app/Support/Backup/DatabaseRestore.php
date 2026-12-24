<?php

namespace App\Support\Backup;

use Illuminate\Database\Connection;
use RuntimeException;

/** Rejoue un export de DatabaseDump, dans une base vide seulement : une base en service n'est jamais écrasée. */
final class DatabaseRestore
{
    public const END = '-- fin de la sauvegarde';

    private \InflateContext $gzip;

    private string $pending = '';

    private bool $complete = false;

    public function __construct(private readonly Connection $db)
    {
        if ($this->db->getSchemaBuilder()->getTables($this->db->getDatabaseName()) !== []) {
            throw new RuntimeException("La base « {$this->db->getDatabaseName()} » n'est pas vide. Créez une base neuve et indiquez-la dans le fichier .env.");
        }
        $this->gzip = inflate_init(ZLIB_ENCODING_GZIP);
        $this->db->unprepared("SET foreign_key_checks = 0, time_zone = '+00:00', sql_mode = 'NO_AUTO_VALUE_ON_ZERO'");
    }

    public function add(string $bytes): void
    {
        $lines = explode("\n", $this->pending.inflate_add($this->gzip, $bytes));
        $this->pending = array_pop($lines);
        foreach ($lines as $line) {
            $line === self::END ? $this->complete = true : $this->db->getPdo()->exec($line);
        }
    }

    public function finish(): void
    {
        $this->db->disconnect();
        if (! $this->complete || $this->pending !== '') {
            throw new RuntimeException('Sauvegarde incomplète : la base restaurée ne doit pas être utilisée.');
        }
    }
}
