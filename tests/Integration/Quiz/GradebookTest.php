<?php
declare(strict_types=1);

namespace Tests\Integration\Quiz;

use App\Domain\Quiz\AttemptGrader;
use App\Domain\Quiz\AttemptService;
use App\Domain\Quiz\Gradebook;
use App\Domain\Quiz\QuizStatistics;
use App\Domain\Quiz\SlotService;
use OpenSpout\Reader\XLSX\Reader;
use Tests\Support\HttpTestCase;
use Tests\Support\QuizFixtures;

final class GradebookTest extends HttpTestCase
{
    use QuizFixtures;

    private int $q1;
    private int $q2;
    private array $other;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpCourse();
        $this->db->update('users', ['name' => 'Andi'], ['id' => $this->student['id']]);
        $this->other = $this->enrolStudent();
        $this->db->update('users', ['name' => 'Budi'], ['id' => $this->other['id']]);
        // q1: nilai boleh dilihat setelah dikirim; q2: nilai baru dilihat setelah ditutup (belum ditutup)
        $this->q1 = $this->quiz(['title' => 'Kuis Satu', 'review' => ['after_submit' => ['marks' => '1']]]);
        $this->q2 = $this->quiz(['title' => 'Kuis Dua', 'max_grade' => '10', 'review' => ['after_close' => ['marks' => '1']]]);
        $this->db->exec('INSERT INTO quiz_grades (quiz_id, user_id, grade) VALUES (?, ?, 80.5), (?, ?, 6.25)',
            [$this->q1, $this->student['id'], $this->q2, $this->student['id']]);
    }

    public function test_grid_has_scaled_grades_and_nulls(): void
    {
        $g = $this->svc(Gradebook::class)->forCourse($this->course);
        self::assertSame([$this->q1, $this->q2], array_column($g['quizzes'], 'id'));
        self::assertSame(['Kuis Satu', 'Kuis Dua'], array_column($g['quizzes'], 'title'));
        self::assertEquals([100.0, 10.0], array_column($g['quizzes'], 'max_grade'));
        self::assertSame(['Andi', 'Budi'], array_column($g['rows'], 'name'), 'hanya siswa, urut nama');
        self::assertSame([$this->q1 => 80.5, $this->q2 => 6.25], $g['rows'][0]['grades']);
        self::assertSame([$this->q1 => null, $this->q2 => null], $g['rows'][1]['grades']);
    }

    public function test_teacher_page(): void
    {
        $this->actingAs($this->teacher);
        $r = $this->get("/kelas/{$this->course}/nilai");
        self::assertSame(200, $r->getStatusCode());
        $html = $this->body($r);
        self::assertStringContainsString('Budi', $html);
        self::assertStringContainsString('80,50', $html);
        self::assertStringContainsString('6,25', $html);
        self::assertStringContainsString("/kelas/{$this->course}/nilai/ekspor?format=xlsx", $html);
    }

    public function test_csv_export_with_bom_and_audit(): void
    {
        $this->actingAs($this->teacher);
        $r = $this->get("/kelas/{$this->course}/nilai/ekspor?format=csv");
        self::assertSame(200, $r->getStatusCode());
        self::assertStringStartsWith('text/csv', $r->getHeaderLine('Content-Type'));
        self::assertStringContainsString('attachment;', $r->getHeaderLine('Content-Disposition'));
        $csv = $this->body($r);
        self::assertStringStartsWith("\xEF\xBB\xBF", $csv);
        $lines = array_map('str_getcsv', preg_split('/\r?\n/', trim(substr($csv, 3))));
        self::assertSame(['Nama', 'Username', 'Kuis Satu (maks 100)', 'Kuis Dua (maks 10)', 'Nilai akhir', 'Keterangan (KKM 75)'], $lines[0]);
        self::assertSame(['Andi', $this->student['username'], '80.50', '6.25', '71.50', 'Belum tuntas'], $lines[1]);
        self::assertSame(['Budi', $this->other['username'], '', '', '', ''], $lines[2]);
        $audit = $this->db->one("SELECT user_id, entity_id, data FROM audit_logs WHERE action = 'gradebook.export'");
        self::assertSame((int) $this->teacher['id'], (int) $audit['user_id']);
        self::assertSame($this->course, (int) $audit['entity_id']);
        self::assertSame('csv', json_decode($audit['data'], true)['format']);
    }

    public function test_xlsx_export_is_readable(): void
    {
        $this->actingAs($this->teacher);
        $r = $this->get("/kelas/{$this->course}/nilai/ekspor?format=xlsx");
        self::assertSame(200, $r->getStatusCode());
        self::assertSame('application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', $r->getHeaderLine('Content-Type'));
        $file = tempnam(sys_get_temp_dir(), 'gb') . '.xlsx';
        file_put_contents($file, $this->body($r));
        $reader = new Reader();
        $reader->open($file);
        $rows = [];
        foreach ($reader->getSheetIterator() as $sheet) {
            foreach ($sheet->getRowIterator() as $row) {
                $rows[] = $row->toArray();
            }
            break;
        }
        $reader->close();
        unlink($file);
        self::assertSame(['Nama', 'Username', 'Kuis Satu (maks 100)', 'Kuis Dua (maks 10)', 'Nilai akhir', 'Keterangan (KKM 75)'], $rows[0]);
        self::assertEqualsWithDelta(71.5, $rows[1][4], 1e-9);
        self::assertSame('Belum tuntas', $rows[1][5]);
        self::assertSame('Andi', $rows[1][0]);
        self::assertEqualsWithDelta(80.5, $rows[1][2], 1e-9);
        self::assertEqualsWithDelta(6.25, $rows[1][3], 1e-9);
        self::assertSame('Budi', $rows[2][0]);
        self::assertSame('', (string) ($rows[2][2] ?? ''));
    }

    public function test_bad_format_is_404(): void
    {
        $this->actingAs($this->teacher);
        self::assertSame(404, $this->get("/kelas/{$this->course}/nilai/ekspor?format=pdf")->getStatusCode());
    }

    public function test_student_sees_only_own_released_grades(): void
    {
        $this->actingAs($this->student);
        $r = $this->get("/kelas/{$this->course}/nilai");
        self::assertSame(200, $r->getStatusCode());
        $html = $this->body($r);
        self::assertStringContainsString('Kuis Satu', $html);
        self::assertStringContainsString('80,50', $html);
        self::assertStringContainsString('Kuis Dua', $html);
        self::assertStringNotContainsString('6,25', $html, 'nilai q2 belum dirilis');
        self::assertStringNotContainsString('Budi', $html);
        self::assertSame(403, $this->get("/kelas/{$this->course}/nilai/ekspor?format=csv")->getStatusCode());

        // setelah kuis ditutup, nilai q2 terlihat
        $this->db->exec("UPDATE quizzes SET time_close = now() - interval '1 minute' WHERE id = ?", [$this->q2]);
        self::assertStringContainsString('6,25', $this->body($this->get("/kelas/{$this->course}/nilai")));
    }

    public function test_hidden_quiz_not_shown_to_student(): void
    {
        $this->db->exec('UPDATE course_items SET visible = false WHERE quiz_id = ?', [$this->q1]);
        $this->actingAs($this->student);
        $html = $this->body($this->get("/kelas/{$this->course}/nilai"));
        self::assertStringNotContainsString('Kuis Satu', $html);
    }

    public function test_outside_teacher_forbidden(): void
    {
        $this->actingAs($this->createUser('teacher'));
        self::assertSame(403, $this->get("/kelas/{$this->course}/nilai")->getStatusCode());
        self::assertSame(403, $this->get("/kelas/{$this->course}/nilai/ekspor?format=csv")->getStatusCode());
        self::assertSame(403, $this->get("/kelas/{$this->course}/kuis/{$this->q1}/statistik")->getStatusCode());
    }

    private function answer(int $quiz, array $student, string $choice): int
    {
        $svc = $this->svc(AttemptService::class);
        $aid = $svc->start($quiz, (int) $student['id'], '10.0.0.1', true);
        $svc->submit($aid, (int) $student['id'], [['slot' => 1, 'seq' => 1, 'response' => ['answer' => $choice]], ['slot' => 2, 'seq' => 1, 'response' => ['answer' => '0']]]);
        $this->svc(AttemptGrader::class)->grade($aid);
        return $aid;
    }

    public function test_statistics_use_first_graded_attempt(): void
    {
        $quiz = $this->quiz(['title' => 'Kuis Stat']);
        $this->svc(SlotService::class)->addQuestions($quiz, [$this->mcQuestion(null, 'PG Satu'), $this->mcQuestion(null, 'PG Dua')]);
        $this->answer($quiz, $this->student, '1');   // percobaan pertama: slot 1 salah (B)
        $this->answer($quiz, $this->student, '0');   // percobaan kedua tidak dihitung
        $this->answer($quiz, $this->other, '0');     // slot 1 benar

        $s = $this->svc(QuizStatistics::class)->forQuiz($quiz);
        self::assertSame(2, $s['count']);
        self::assertEqualsWithDelta(50.0, $s['slots'][1]['facility'], 1e-9);
        self::assertEqualsWithDelta(1.0, $s['slots'][1]['discrimination'], 1e-9);
        self::assertEqualsWithDelta(100.0, $s['slots'][2]['facility'], 1e-9);

        $this->actingAs($this->teacher);
        $r = $this->get("/kelas/{$this->course}/kuis/$quiz/statistik");
        self::assertSame(200, $r->getStatusCode());
        $html = $this->body($r);
        self::assertStringContainsString('PG Satu', $html);
        self::assertStringContainsString('50,0', $html);
        self::assertStringContainsString('1,00', $html);
        self::assertStringContainsString('2 siswa', $html);

        $this->actingAs($this->student);
        self::assertSame(403, $this->get("/kelas/{$this->course}/kuis/$quiz/statistik")->getStatusCode());
    }
}
