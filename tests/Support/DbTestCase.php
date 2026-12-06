<?php
declare(strict_types=1);

namespace Tests\Support;

use App\Infra\Config;
use App\Infra\Db;
use App\Infra\Migrator;
use PHPUnit\Framework\TestCase;

/**
 * Basis tes yang butuh database. Skema dimigrasi sekali per proses ke database
 * DB_DATABASE_TEST; setiap tes berjalan di dalam transaksi yang di-rollback.
 */
abstract class DbTestCase extends TestCase
{
    private static ?Db $sharedDb = null;
    protected Db $db;

    public static function sharedDb(): Db
    {
        if (self::$sharedDb === null) {
            $config = Config::load(dirname(__DIR__, 2));
            $db = Db::connect($config, testing: true);
            $db->exec('DROP SCHEMA public CASCADE');
            $db->exec('CREATE SCHEMA public');
            (new Migrator($db, dirname(__DIR__, 2) . '/migrations'))->run();
            self::$sharedDb = $db;
        }
        return self::$sharedDb;
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->db = self::sharedDb();
        $this->db->pdo()->beginTransaction();
    }

    protected function tearDown(): void
    {
        if ($this->db->pdo()->inTransaction()) {
            $this->db->pdo()->rollBack();
        }
        parent::tearDown();
    }
}
