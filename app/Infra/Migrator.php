<?php
declare(strict_types=1);

namespace App\Infra;

/**
 * Menerapkan file migrations/*.sql secara berurutan (berdasarkan nama) satu kali saja.
 */
final class Migrator
{
    public function __construct(private Db $db, private string $dir)
    {
    }

    /** @return list<string> nama file yang baru diterapkan */
    public function run(): array
    {
        $this->db->exec('CREATE TABLE IF NOT EXISTS schema_migrations (
            name text PRIMARY KEY,
            applied_at timestamptz NOT NULL DEFAULT now()
        )');
        $done = array_flip(array_column($this->db->all('SELECT name FROM schema_migrations'), 'name'));
        $files = glob($this->dir . '/*.sql') ?: [];
        sort($files, SORT_STRING);
        $applied = [];
        foreach ($files as $file) {
            $name = basename($file);
            if (isset($done[$name])) {
                continue;
            }
            $sql = (string) file_get_contents($file);
            $this->db->tx(function (Db $db) use ($sql, $name) {
                $db->pdo()->exec($sql);
                $db->exec('INSERT INTO schema_migrations (name) VALUES (?)', [$name]);
            });
            $applied[] = $name;
        }
        return $applied;
    }
}
