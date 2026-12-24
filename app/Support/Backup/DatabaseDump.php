<?php

namespace App\Support\Backup;

use Illuminate\Database\Connection;
use PDO;

/**
 * Export SQL compressé, en PHP seul : `mysqldump` ne peut pas être lancé chez Hostinger. Tout est lu dans une transaction :
 * l'image est cohérente et les ventes continuent pendant ce temps. Une instruction par ligne, ce que lit DatabaseRestore.
 */
final class DatabaseDump
{
    private const INSERT_BYTES = 500_000;

    public function __construct(private readonly Connection $db) {}

    /** @param  callable(string): void  $write  reçoit des morceaux compressés (gzip) */
    public function write(callable $write): void
    {
        $gzip = deflate_init(ZLIB_ENCODING_GZIP, ['level' => 6]);
        $line = function (string $sql) use ($gzip, $write) {
            if (($bytes = deflate_add($gzip, $sql.";\n", ZLIB_NO_FLUSH)) !== '') {
                $write($bytes);
            }
        };

        $zone = $this->db->scalar('SELECT @@session.time_zone');
        $this->db->statement("SET time_zone = '+00:00'");
        $this->db->beginTransaction();
        try {
            foreach ($this->db->getSchemaBuilder()->getTables($this->db->getDatabaseName()) as $table) {
                $this->table($table['name'], $line);
            }
        } finally {
            $this->db->rollBack();
            $this->db->statement('SET time_zone = ?', [$zone]);
        }

        $write(deflate_add($gzip, DatabaseRestore::END."\n", ZLIB_FINISH));
    }

    /** @param  callable(string): void  $line */
    private function table(string $table, callable $line): void
    {
        $create = (array) $this->db->selectOne("SHOW CREATE TABLE `$table`");
        $line(str_replace("\n", ' ', $create['Create Table']));
        if (in_array($table, config('backup.without_rows'), true)) {
            return;
        }

        $pdo = $this->db->getPdo();
        $prefix = "INSERT INTO `$table` VALUES ";
        $rows = '';
        // Lignes lues une à une, sans charger la table en mémoire.
        $pdo->setAttribute(PDO::MYSQL_ATTR_USE_BUFFERED_QUERY, false);
        try {
            $statement = $pdo->query("SELECT * FROM `$table`");
            while ($row = $statement->fetch(PDO::FETCH_NUM)) {
                $values = '('.implode(',', array_map(fn ($value) => match (true) {
                    $value === null => 'NULL',
                    is_int($value), is_float($value) => (string) $value,
                    default => $pdo->quote($value),
                }, $row)).')';
                if ($rows !== '' && strlen($rows) + strlen($values) > self::INSERT_BYTES) {
                    $line($prefix.$rows);
                    $rows = '';
                }
                $rows .= ($rows === '' ? '' : ',').$values;
            }
            $statement->closeCursor();
        } finally {
            $pdo->setAttribute(PDO::MYSQL_ATTR_USE_BUFFERED_QUERY, true);
        }
        if ($rows !== '') {
            $line($prefix.$rows);
        }
    }
}
