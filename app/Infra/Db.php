<?php
declare(strict_types=1);

namespace App\Infra;

use PDO;
use PDOStatement;

/**
 * Pembungkus tipis PDO. Semua query memakai prepared statement.
 */
final class Db
{
    public function __construct(private PDO $pdo)
    {
    }

    public static function connect(Config $config, bool $testing = false): self
    {
        $name = $testing ? $config->get('DB_DATABASE_TEST', 'lms_test') : $config->get('DB_DATABASE', 'lms');
        $dsn = sprintf(
            'pgsql:host=%s;port=%d;dbname=%s',
            $config->get('DB_HOST', '127.0.0.1'),
            $config->int('DB_PORT', 5432),
            $name
        );
        $pdo = new PDO($dsn, (string) $config->get('DB_USERNAME', 'lms'), (string) $config->get('DB_PASSWORD', ''), [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_STRINGIFY_FETCHES => false,
            // Emulasi prepare: aman (nilai di-quote oleh driver) dan kompatibel dengan
            // PgBouncer mode transaction tanpa prepared statement di sisi server.
            PDO::ATTR_EMULATE_PREPARES => true,
            PDO::ATTR_PERSISTENT => $config->bool('DB_PERSISTENT', false),
        ]);
        // Sengaja tidak memakai SET TIME ZONE per koneksi: di PgBouncer mode transaction
        // perintah sesi tidak bisa diandalkan. Semua kolom bertipe timestamptz sehingga
        // nilai yang dibaca selalu membawa offset; zona tampilan diatur di PHP.
        return new self($pdo);
    }

    public function pdo(): PDO
    {
        return $this->pdo;
    }

    /** @param array<int|string,mixed> $params */
    public function run(string $sql, array $params = []): PDOStatement
    {
        $stmt = $this->pdo->prepare($sql);
        foreach ($params as $k => $v) {
            $name = is_int($k) ? $k + 1 : (str_starts_with($k, ':') ? $k : ':' . $k);
            $type = match (true) {
                is_int($v) => PDO::PARAM_INT,
                is_bool($v) => PDO::PARAM_BOOL,
                $v === null => PDO::PARAM_NULL,
                default => PDO::PARAM_STR,
            };
            $stmt->bindValue($name, $v, $type);
        }
        $stmt->execute();
        return $stmt;
    }

    /** @return list<array<string,mixed>> */
    public function all(string $sql, array $params = []): array
    {
        return $this->run($sql, $params)->fetchAll();
    }

    /** @return array<string,mixed>|null */
    public function one(string $sql, array $params = []): ?array
    {
        $row = $this->run($sql, $params)->fetch();
        return $row === false ? null : $row;
    }

    public function value(string $sql, array $params = []): mixed
    {
        $row = $this->run($sql, $params)->fetch(PDO::FETCH_NUM);
        return $row === false ? null : $row[0];
    }

    /** Menjalankan perintah, mengembalikan jumlah baris terdampak. */
    public function exec(string $sql, array $params = []): int
    {
        if ($params === []) {
            return (int) $this->pdo->exec($sql);
        }
        return $this->run($sql, $params)->rowCount();
    }

    /** @param array<string,mixed> $row */
    public function insert(string $table, array $row, string $returning = 'id'): int
    {
        [$cols, $marks, $params] = $this->prepareRow($row);
        $sql = sprintf('INSERT INTO %s (%s) VALUES (%s) RETURNING %s', self::ident($table), $cols, $marks, self::ident($returning));
        return (int) $this->value($sql, $params);
    }

    /** @param array<string,mixed> $row @param array<string,mixed> $where */
    public function update(string $table, array $row, array $where): int
    {
        $sets = [];
        $params = [];
        foreach ($row as $col => $v) {
            $sets[] = self::ident($col) . ' = ?';
            $params[] = self::normalize($v);
        }
        $conds = [];
        foreach ($where as $col => $v) {
            $conds[] = self::ident($col) . ' = ?';
            $params[] = self::normalize($v);
        }
        $sql = sprintf('UPDATE %s SET %s WHERE %s', self::ident($table), implode(', ', $sets), implode(' AND ', $conds));
        return $this->exec($sql, $params);
    }

    /**
     * Menjalankan callback di dalam transaksi. Jika sudah ada transaksi aktif
     * (mis. di tes), dipakai SAVEPOINT sehingga bisa bersarang.
     */
    public function tx(callable $fn): mixed
    {
        if ($this->pdo->inTransaction()) {
            $sp = 'sp_' . bin2hex(random_bytes(4));
            $this->pdo->exec("SAVEPOINT $sp");
            try {
                $result = $fn($this);
                $this->pdo->exec("RELEASE SAVEPOINT $sp");
                return $result;
            } catch (\Throwable $e) {
                $this->pdo->exec("ROLLBACK TO SAVEPOINT $sp");
                throw $e;
            }
        }
        $this->pdo->beginTransaction();
        try {
            $result = $fn($this);
            $this->pdo->commit();
            return $result;
        } catch (\Throwable $e) {
            $this->pdo->rollBack();
            throw $e;
        }
    }

    /** Membuat daftar placeholder "?, ?, ?" untuk klausa IN. */
    public static function placeholders(int $n): string
    {
        return implode(', ', array_fill(0, max(1, $n), '?'));
    }

    public static function ident(string $name): string
    {
        if (!preg_match('/^[a-z_][a-z0-9_]*$/', $name)) {
            throw new \InvalidArgumentException("Identifier tidak valid: $name");
        }
        return $name;
    }

    private static function normalize(mixed $v): mixed
    {
        return match (true) {
            is_bool($v) => $v ? 't' : 'f',
            is_array($v) => json_encode($v, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
            $v instanceof \DateTimeInterface => $v->format(DATE_ATOM),
            default => $v,
        };
    }

    /** @return array{0:string,1:string,2:list<mixed>} */
    private function prepareRow(array $row): array
    {
        $cols = [];
        $params = [];
        foreach ($row as $col => $v) {
            $cols[] = self::ident($col);
            $params[] = self::normalize($v);
        }
        return [implode(', ', $cols), self::placeholders(count($cols)), $params];
    }
}
