<?php
declare(strict_types=1);

namespace Tests\Integration\Import;

use App\Domain\Course\EnrolmentService;
use App\Domain\User\CsvReader;
use App\Domain\User\PasswordHasher;
use App\Domain\User\UserCsvImporter;
use App\Infra\Config;
use Tests\Support\DbTestCase;

final class UserCsvImporterTest extends DbTestCase
{
    private UserCsvImporter $importer;

    protected function setUp(): void
    {
        parent::setUp();
        $hasher = new PasswordHasher(Config::fromArray(['ARGON_MEMORY_KIB' => '1024', 'ARGON_TIME' => '1']));
        $this->importer = new UserCsvImporter($this->db, $hasher, new EnrolmentService($this->db), new CsvReader());
        $this->db->insert('courses', ['code' => 'MTK-X1', 'name' => 'Matematika X-1']);
        $this->db->insert('courses', ['code' => 'BIO-X1', 'name' => 'Biologi X-1']);
        $this->db->insert('cohorts', ['code' => 'X-1', 'name' => 'X-1']);
    }

    private function csv(string $content): string
    {
        $f = tempnam(sys_get_temp_dir(), 'imp');
        file_put_contents($f, $content);
        return $f;
    }

    private function fixture(string $name): string
    {
        return dirname(__DIR__, 2) . '/fixtures/csv/' . $name;
    }

    public function test_imports_users_with_role_mapping_and_enrolments(): void
    {
        $report = $this->importer->import($this->fixture('excel-id.csv'));
        self::assertSame(2, $report['total']);
        self::assertSame(2, $report['created']);
        self::assertSame([], $report['failed']);

        $siti = $this->db->one("SELECT * FROM users WHERE username = 'siti'");
        self::assertSame('student', $siti['role']);
        self::assertTrue($siti['must_change_password']);
        self::assertTrue(password_verify('awal1234', $siti['password_hash']));
        $budi = $this->db->one("SELECT * FROM users WHERE username = 'pakbudi'");
        self::assertSame('teacher', $budi['role']);
        self::assertSame('Budi Guru', $budi['name']);

        $enrol = $this->db->all(
            'SELECT c.code, m.role, m.source FROM course_members m JOIN courses c ON c.id = m.course_id WHERE m.user_id = ? ORDER BY c.code',
            [$siti['id']]
        );
        self::assertSame([
            ['code' => 'BIO-X1', 'role' => 'student', 'source' => 'csv'],
            ['code' => 'MTK-X1', 'role' => 'student', 'source' => 'csv'],
        ], $enrol);
        self::assertSame('teacher', $this->db->value('SELECT role FROM course_members WHERE user_id = ?', [$budi['id']]));
        self::assertSame(1, (int) $this->db->value("SELECT count(*) FROM cohort_members cm JOIN cohorts h ON h.id = cm.cohort_id WHERE h.code = 'X-1' AND cm.user_id = ?", [$siti['id']]));
    }

    public function test_duplicate_username_in_file_fails_second_row_only(): void
    {
        $report = $this->importer->import($this->fixture('duplicate.csv'));
        self::assertSame(1, $report['created']);
        self::assertCount(1, $report['failed']);
        self::assertSame(3, $report['failed'][0]['line']);
        self::assertStringContainsString('duplikat', $report['failed'][0]['errors'][0]);
    }

    public function test_unknown_course_code_fails_row_with_message(): void
    {
        $report = $this->importer->import($this->csv("nama,username,password,peran,kelas\nAni,ani,awal1234,siswa,XYZ\nBeni,beni,awal1234,siswa,MTK-X1\n"));
        self::assertSame(1, $report['created']);
        self::assertSame('ani', $report['failed'][0]['username']);
        self::assertContains('Kelas XYZ tidak ditemukan', $report['failed'][0]['errors']);
        self::assertNull($this->db->one("SELECT id FROM users WHERE username = 'ani'"), 'baris gagal tidak membuat pengguna setengah jadi');
    }

    public function test_existing_user_is_updated_without_touching_password_when_blank(): void
    {
        $id = $this->db->insert('users', ['username' => 'lama', 'name' => 'Nama Lama', 'password_hash' => password_hash('tetap123', PASSWORD_DEFAULT), 'role' => 'student']);
        $report = $this->importer->import($this->csv("nama,username,email,password,peran\nNama Baru,LAMA,baru@x.id,,siswa\n"));
        self::assertSame(1, $report['updated']);
        $row = $this->db->one('SELECT name, email, password_hash FROM users WHERE id = ?', [$id]);
        self::assertSame('Nama Baru', $row['name']);
        self::assertSame('baru@x.id', $row['email']);
        self::assertTrue(password_verify('tetap123', $row['password_hash']));
        self::assertSame(0, (int) $this->db->value('SELECT session_epoch FROM users WHERE id = ?', [$id]), 'sandi tidak berubah → sesi tetap');
    }

    public function test_password_set_by_import_ends_existing_sessions(): void
    {
        // Sama dengan reset sandi oleh admin: sesi lama pengguna itu harus berakhir.
        $id = $this->db->insert('users', ['username' => 'lama', 'name' => 'Nama Lama', 'password_hash' => password_hash('tetap123', PASSWORD_DEFAULT), 'role' => 'student']);
        $report = $this->importer->import($this->csv("nama,username,email,password,peran\nNama Lama,lama,,Baru12345,siswa\n"));
        self::assertSame(1, $report['updated']);
        $row = $this->db->one('SELECT password_hash, must_change_password, session_epoch FROM users WHERE id = ?', [$id]);
        self::assertTrue(password_verify('Baru12345', $row['password_hash']));
        self::assertTrue((bool) $row['must_change_password']);
        self::assertSame(1, (int) $row['session_epoch']);
    }

    public function test_row_validation_errors(): void
    {
        $report = $this->importer->import($this->csv(
            "nama,username,email,password,peran\n"
            . ",tanpanama,,awal1234,siswa\n"
            . "Ada,ada spasi,,awal1234,siswa\n"
            . "Ani,ani2,bukan-email,awal1234,siswa\n"
            . "Ani,ani3,,,siswa\n"
            . "Ani,ani4,,awal1234,kepsek\n"
            . "Ani,ani5,,pendek,siswa\n"
        ));
        self::assertSame(0, $report['created']);
        self::assertSame([2, 3, 4, 5, 6, 7], array_column($report['failed'], 'line'));
    }

    public function test_missing_required_header_fails_whole_file_clearly(): void
    {
        $this->expectException(\DomainException::class);
        $this->expectExceptionMessage('Kolom wajib tidak ada: username');
        $this->importer->import($this->csv("nama,email\nA,a@b.c\n"));
    }

    public function test_progress_callback_is_called(): void
    {
        $calls = [];
        $this->importer->import($this->fixture('duplicate.csv'), function (int $done) use (&$calls) { $calls[] = $done; });
        self::assertNotEmpty($calls);
        self::assertSame(2, end($calls));
    }
}
