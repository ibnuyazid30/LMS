<?php
declare(strict_types=1);

namespace App\LoadTest;

use App\Domain\Question\CategoryRepository;
use App\Domain\Quiz\AttemptMeta;
use App\Domain\Quiz\SlotService;
use App\Infra\Db;
use App\Seed\QuizSeeder;

/**
 * Kuis ujian untuk load test di kelas UJIAN-BERSAMA (dibuat oleh `bin/console seed`):
 * 30 soal (18 PG, 4 B/S, 4 isian singkat, 2 numerik, 2 esai), 5 soal per halaman, 45 menit.
 * Idempoten; setiap pemanggilan menghapus attempt lama agar run bisa diulang.
 */
final class ExamFixture
{
    public const COURSE = 'UJIAN-BERSAMA';
    public const TITLE = 'Ujian Beban (load test)';

    public function __construct(
        private Db $db,
        private CategoryRepository $categories,
        private QuizSeeder $seeder,
        private AttemptMeta $meta,
        private SlotService $slots,
    ) {
    }

    /** @return array{course_id:int, quiz_id:int, questions:int} */
    public function prepare(): array
    {
        $course = (int) $this->db->value('SELECT id FROM courses WHERE code = ?', [self::COURSE]);
        if ($course === 0) {
            throw new \RuntimeException('Kelas ' . self::COURSE . ' belum ada. Jalankan `bin/console seed` dulu.');
        }
        $quiz = (int) $this->db->value('SELECT id FROM quizzes WHERE course_id = ? AND title = ?', [$course, self::TITLE]);
        if ($quiz === 0) {
            $quiz = $this->create($course);
        }
        $this->reset($quiz);
        return [
            'course_id' => $course,
            'quiz_id' => $quiz,
            'questions' => (int) $this->db->value('SELECT count(*) FROM quiz_slots WHERE quiz_id = ?', [$quiz]),
        ];
    }

    private function reset(int $quiz): void
    {
        foreach ($this->db->all('SELECT id FROM quiz_attempts WHERE quiz_id = ?', [$quiz]) as $a) {
            $this->meta->forget((int) $a['id']);
        }
        $this->db->exec('DELETE FROM quiz_attempts WHERE quiz_id = ?', [$quiz]);
        $this->db->exec('DELETE FROM quiz_grades WHERE quiz_id = ?', [$quiz]);
    }

    private function create(int $course): int
    {
        return $this->db->tx(function () use ($course) {
            $teacher = (int) ($this->db->value("SELECT user_id FROM course_members WHERE course_id = ? AND role = 'teacher' ORDER BY user_id LIMIT 1", [$course])
                ?: $this->db->value("SELECT id FROM users WHERE role = 'admin' ORDER BY id LIMIT 1"));
            $category = $this->categories->create($course, $this->categories->ensureDefault($course), 'Load test');
            $ids = [];
            for ($i = 1; $i <= 18; $i++) {
                $ids[] = $this->seeder->question($category, QuizSeeder::mc("PG $i", "Soal pilihan ganda nomor $i: pilih jawaban yang paling tepat.",
                    ["Pilihan A $i" => 100, "Pilihan B $i" => 0, "Pilihan C $i" => 0, "Pilihan D $i" => 0]), $teacher);
            }
            for ($i = 1; $i <= 4; $i++) {
                $ids[] = $this->seeder->question($category, ['qtype' => 'truefalse', 'name' => "B/S $i",
                    'questiontext' => "<p>Pernyataan nomor $i benar.</p>", 'correct' => $i % 2 ? 'true' : 'false'], $teacher);
                $ids[] = $this->seeder->question($category, ['qtype' => 'shortanswer', 'name' => "Isian $i",
                    'questiontext' => "<p>Tuliskan bilangan $i.</p>", 'answer' => [['text' => (string) $i, 'fraction' => '100']]], $teacher);
            }
            for ($i = 1; $i <= 2; $i++) {
                $ids[] = $this->seeder->question($category, ['qtype' => 'numerical', 'name' => "Numerik $i",
                    'questiontext' => "<p>Berapa $i + $i?</p>", 'answer' => [['text' => (string) (2 * $i), 'fraction' => '100', 'tolerance' => '0']]], $teacher);
                $ids[] = $this->seeder->question($category, ['qtype' => 'essay', 'name' => "Esai $i",
                    'questiontext' => "<p>Jelaskan pendapatmu tentang topik $i.</p>", 'responseformat' => 'editor', 'responsefieldlines' => '10'], $teacher);
            }
            $position = (int) $this->db->value('SELECT coalesce(max(position), -1) + 1 FROM sections WHERE course_id = ?', [$course]);
            $section = $this->db->insert('sections', ['course_id' => $course, 'title' => 'Load test', 'position' => $position]);
            $quiz = $this->seeder->quiz($course, $section, $teacher, [
                'title' => self::TITLE, 'intro' => '<p>Kuis untuk uji beban. Jangan dipakai untuk penilaian.</p>',
                'time_limit_min' => '45', 'attempts_allowed' => '0', 'grade_method' => 'highest', 'questions_per_page' => '5',
                'shuffle_questions' => '1', 'shuffle_answers' => '1', 'tab_policy' => 'log', 'review' => ['after_submit' => ['marks' => '1']],
            ]);
            $this->slots->addQuestions($quiz, $ids);
            return $quiz;
        });
    }
}
