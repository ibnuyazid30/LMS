<?php
declare(strict_types=1);

namespace Tests\Integration\Grade;

use App\Domain\Grade\ManualGrades;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Reader\XLSX\Reader;
use OpenSpout\Writer\XLSX\Writer;
use Psr\Http\Message\ResponseInterface;

final class ManualGradeImportTest extends GradeTestCase
{
    private int $kid;
    private array $files = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->kid = $this->svc(ManualGrades::class)->create($this->course, 'Praktik', 50.0);
    }

    protected function tearDown(): void
    {
        foreach ($this->files as $f) {
            @unlink($f);
        }
        parent::tearDown();
    }

    private function tmp(string $content): string
    {
        $f = tempnam(sys_get_temp_dir(), 'imp');
        file_put_contents($f, $content);
        return $this->files[] = $f;
    }

    /** @param list<list<mixed>> $rows */
    private function xlsx(array $rows): string
    {
        $f = tempnam(sys_get_temp_dir(), 'impx') . '.xlsx';
        $w = new Writer();
        $w->openToFile($f);
        foreach ($rows as $r) {
            $w->addRow(Row::fromValues($r));
        }
        $w->close();
        return $this->files[] = $f;
    }

    private function import(string $path, string $name): ResponseInterface
    {
        $this->actingAs($this->teacher);
        return $this->request('POST', "/kelas/{$this->course}/nilai/kolom/{$this->kid}/impor", [], [],
            ['file' => $this->uploaded($path, $name)]);
    }

    private function grade(array $user): ?float
    {
        $v = $this->db->value('SELECT grade FROM manual_grades WHERE item_id = ? AND user_id = ?', [$this->kid, $user['id']]);
        return $v === null || $v === false ? null : (float) $v;
    }

    public function test_import_csv_saves_and_keeps_empty_cells_unchanged(): void
    {
        $this->svc(ManualGrades::class)->save(['id' => $this->kid, 'course_id' => $this->course, 'max_grade' => 50.0], [$this->other['id'] => 30.0], (int) $this->teacher['id']);
        $r = $this->import($this->tmp("\xEF\xBB\xBFUsername;Nama;NILAI\r\nANDI;Andi;45,5\r\nbudi;Budi;\r\n"), 'nilai.csv');
        self::assertSame(302, $r->getStatusCode(), $this->body($r));
        self::assertSame(45.5, $this->grade($this->student));
        self::assertSame(30.0, $this->grade($this->other), 'sel kosong = tidak diubah');
        $page = $this->body($this->get($r->getHeaderLine('Location')));
        self::assertStringContainsString('1 nilai diimpor', $page);
        $audit = $this->db->one("SELECT data FROM audit_logs WHERE action = 'gradebook.manual_import'");
        self::assertSame(1, json_decode($audit['data'], true)['saved']);
    }

    public function test_import_xlsx_numeric_and_text_cells(): void
    {
        $r = $this->import($this->xlsx([['username', 'nilai'], ['andi', 40], ['budi', '35,5']]), 'nilai.xlsx');
        self::assertSame(302, $r->getStatusCode(), $this->body($r));
        self::assertSame(40.0, $this->grade($this->student));
        self::assertSame(35.5, $this->grade($this->other));
    }

    public function test_any_bad_row_saves_nothing(): void
    {
        $outsider = $this->createUser('student', ['username' => 'luar']);
        $cici = $this->enrolStudent();
        $this->db->update('users', ['username' => 'cici'], ['id' => $cici['id']]);
        $csv = "username,nilai\nandi,40\n{$this->teacher['username']},10\nluar,10\nbudi,abc\ncici,51\nandi,20\n";
        $r = $this->import($this->tmp($csv), 'nilai.csv');
        self::assertSame(422, $r->getStatusCode());
        $page = $this->body($r);
        foreach (['Baris 3', 'Baris 4', 'Baris 5', 'Baris 6', 'Baris 7'] as $line) {
            self::assertStringContainsString($line, $page);
        }
        self::assertStringNotContainsString('Baris 2', $page);
        self::assertSame(0, (int) $this->db->value('SELECT count(*) FROM manual_grades'));
    }

    public function test_missing_header_or_wrong_extension_or_too_many_rows(): void
    {
        $r = $this->import($this->tmp("username,skor\nandi,40\n"), 'nilai.csv');
        self::assertSame(422, $r->getStatusCode());
        self::assertStringContainsString('username', $this->body($r));
        self::assertStringContainsString('nilai', $this->body($r));
        self::assertSame(422, $this->import($this->tmp('%PDF-1.4'), 'nilai.pdf')->getStatusCode());
        self::assertSame(422, $this->import($this->tmp("username,nilai\n" . str_repeat("andi,1\n", 5001)), 'nilai.csv')->getStatusCode());
        self::assertSame(0, (int) $this->db->value('SELECT count(*) FROM manual_grades'));
    }

    public function test_template_lists_students_with_current_grades(): void
    {
        $this->svc(ManualGrades::class)->save(['id' => $this->kid, 'course_id' => $this->course, 'max_grade' => 50.0], [$this->student['id'] => 40.0], (int) $this->teacher['id']);
        $this->actingAs($this->teacher);
        $r = $this->get("/kelas/{$this->course}/nilai/kolom/{$this->kid}/templat?format=csv");
        self::assertSame(200, $r->getStatusCode());
        self::assertStringContainsString('attachment;', $r->getHeaderLine('Content-Disposition'));
        $lines = array_map('str_getcsv', preg_split('/\r?\n/', trim(substr($this->body($r), 3))));
        self::assertSame(['username', 'nama', 'nilai'], $lines[0]);
        self::assertSame(['andi', 'Andi', '40.00'], $lines[1]);
        self::assertSame(['budi', 'Budi', ''], $lines[2]);

        $x = $this->get("/kelas/{$this->course}/nilai/kolom/{$this->kid}/templat?format=xlsx");
        $f = $this->tmp($this->body($x));
        rename($f, $f . '.xlsx');
        $this->files[] = $f . '.xlsx';
        $reader = new Reader();
        $reader->open($f . '.xlsx');
        $rows = [];
        foreach ($reader->getSheetIterator() as $sheet) {
            foreach ($sheet->getRowIterator() as $row) {
                $rows[] = $row->toArray();
            }
            break;
        }
        $reader->close();
        self::assertSame(['username', 'nama', 'nilai'], $rows[0]);
        self::assertEquals(40, $rows[1][2]);
        self::assertSame(404, $this->get("/kelas/{$this->course}/nilai/kolom/{$this->kid}/templat?format=pdf")->getStatusCode());
    }

    public function test_sheet_page_has_import_form_and_template_links(): void
    {
        $this->actingAs($this->teacher);
        $page = $this->body($this->get("/kelas/{$this->course}/nilai/kolom/{$this->kid}"));
        self::assertStringContainsString("/kelas/{$this->course}/nilai/kolom/{$this->kid}/impor", $page);
        self::assertStringContainsString("/kelas/{$this->course}/nilai/kolom/{$this->kid}/templat?format=xlsx", $page);
    }
}
