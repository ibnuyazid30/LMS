<?php
declare(strict_types=1);

namespace Tests\Integration\Infra;

use App\Infra\Migrator;
use Tests\Support\DbTestCase;

final class MigratorTest extends DbTestCase
{
    public function test_run_is_idempotent(): void
    {
        $migrator = new Migrator($this->db, dirname(__DIR__, 3) . '/migrations');
        self::assertSame([], $migrator->run());
        self::assertGreaterThanOrEqual(1, (int) $this->db->value('SELECT count(*) FROM schema_migrations'));
    }

    public function test_core_tables_exist(): void
    {
        $tables = array_column($this->db->all(
            "SELECT table_name FROM information_schema.tables WHERE table_schema = 'public'"
        ), 'table_name');
        foreach (['users', 'cohorts', 'cohort_members', 'courses', 'course_members', 'course_cohorts',
                  'sections', 'jobs', 'audit_logs', 'settings', 'files', 'materials', 'course_items'] as $t) {
            self::assertContains($t, $tables, "Tabel $t belum ada");
        }
    }
}
