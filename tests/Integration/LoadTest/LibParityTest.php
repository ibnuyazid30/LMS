<?php
declare(strict_types=1);

namespace Tests\Integration\LoadTest;

use App\LoadTest\AnswerKey;
use App\LoadTest\ExamFixture;
use Tests\Support\HttpTestCase;

/**
 * loadtest/lib.js harus membaca halaman attempt yang sebenarnya dan menghasilkan jawaban yang
 * sama dengan AnswerKey.php; kalau tidak, loadtest:verify akan salah lapor.
 */
final class LibParityTest extends HttpTestCase
{
    public function test_js_answers_match_php_answer_key_on_real_pages(): void
    {
        $node = trim((string) shell_exec('command -v node'));
        if ($node === '') {
            self::markTestSkipped('node tidak tersedia');
        }
        $course = $this->db->insert('courses', ['code' => ExamFixture::COURSE, 'name' => 'Ujian Bersama']);
        $teacher = $this->createUser('teacher');
        $student = $this->createUser('student', ['username' => 'siswa0042']);
        $this->db->exec("INSERT INTO course_members (course_id, user_id, role) VALUES (?, ?, 'teacher'), (?, ?, 'student')",
            [$course, $teacher['id'], $course, $student['id']]);
        $quiz = $this->app->getContainer()->get(ExamFixture::class)->prepare()['quiz_id'];

        $this->actingAs($student);
        $aid = (int) basename($this->post("/kelas/$course/kuis/$quiz/mulai", [])->getHeaderLine('Location'));
        $layout = array_column(json_decode((string) $this->db->value('SELECT layout FROM quiz_attempts WHERE id = ?', [$aid]), true), null, 'slot');
        $checked = 0;
        foreach (range(0, 5) as $page) {
            $html = $this->body($this->get("/attempt/$aid?hal=$page"));
            $slots = json_decode($this->node($node, [], $html)[1], true);
            self::assertCount(5, $slots, "halaman $page berisi 5 soal");
            foreach ([false, true] as $draft) {
                $cases = array_map(fn ($s) => ['username' => 'siswa0042', 'slot' => $s, 'draft' => $draft], $slots);
                $js = json_decode($this->node($node, $cases)[0], true);
                foreach ($slots as $i => $s) {
                    $want = $draft ? AnswerKey::draft('siswa0042', $layout[$s['slot']]) : AnswerKey::final('siswa0042', $layout[$s['slot']]);
                    self::assertSame($want['answer'], $js[$i], "slot {$s['slot']} ({$layout[$s['slot']]['qtype']})" . ($draft ? ' draf' : ''));
                    $checked++;
                }
            }
        }
        self::assertSame(60, $checked);
    }

    /** @return list<string> baris keluaran answer-check.mjs */
    private function node(string $node, array $cases, ?string $html = null): array
    {
        $cmd = escapeshellarg($node) . ' ' . escapeshellarg(dirname(__DIR__, 3) . '/loadtest/answer-check.mjs') . ' ' . escapeshellarg(json_encode($cases))
            . ($html === null ? '' : ' ' . escapeshellarg($html));
        exec($cmd, $out, $code);
        self::assertSame(0, $code, implode("\n", $out));
        return $out;
    }
}
