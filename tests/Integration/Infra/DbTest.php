<?php
declare(strict_types=1);

namespace Tests\Integration\Infra;

use Tests\Support\DbTestCase;

final class DbTest extends DbTestCase
{
    public function test_insert_returns_id_and_one_fetches_row(): void
    {
        $id = $this->db->insert('settings_test_kv', ['k' => 'a', 'v' => '1']);
        self::assertGreaterThan(0, $id);
        $row = $this->db->one('SELECT k, v FROM settings_test_kv WHERE id = ?', [$id]);
        self::assertSame(['k' => 'a', 'v' => '1'], $row);
        self::assertNull($this->db->one('SELECT * FROM settings_test_kv WHERE id = ?', [-1]));
        self::assertSame(1, (int) $this->db->value('SELECT count(*) FROM settings_test_kv'));
    }

    public function test_tx_rolls_back_on_exception(): void
    {
        try {
            $this->db->tx(function () {
                $this->db->insert('settings_test_kv', ['k' => 'b', 'v' => '2']);
                throw new \RuntimeException('gagal');
            });
            self::fail('Exception seharusnya diteruskan');
        } catch (\RuntimeException $e) {
            self::assertSame('gagal', $e->getMessage());
        }
        self::assertSame(0, (int) $this->db->value("SELECT count(*) FROM settings_test_kv WHERE k = 'b'"));
    }

    public function test_value_preserves_boolean_false(): void
    {
        self::assertFalse($this->db->value('SELECT false'));
        self::assertNull($this->db->value('SELECT 1 WHERE false'));
    }

    public function test_tx_returns_callback_value(): void
    {
        self::assertSame(42, $this->db->tx(fn () => 42));
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->db->exec('CREATE TEMP TABLE settings_test_kv (id bigserial primary key, k text, v text) ON COMMIT DROP');
    }
}
