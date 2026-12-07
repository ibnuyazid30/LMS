<?php
declare(strict_types=1);

namespace App\Seed;

use App\Domain\Question\CategoryRepository;
use App\Domain\Question\QuestionService;
use App\Domain\Question\QuestionTypes;
use App\Domain\Quiz\QuizService;
use App\Domain\Quiz\QuizSettings;
use App\Domain\Quiz\SlotService;
use App\Infra\Db;

/**
 * Bank soal dan dua kuis contoh untuk satu kelas: "Kuis Latihan" (tanpa batas waktu, 5 soal)
 * dan "Ulangan Harian" (60 menit, 10 soal termasuk 3 soal acak). Idempoten per kelas.
 */
final class QuizSeeder
{
    public const PRACTICE = 'Kuis Latihan (contoh)';
    public const EXAM = 'Ulangan Harian (contoh)';

    public function __construct(
        private Db $db,
        private CategoryRepository $categories,
        private QuestionService $questions,
        private QuizService $quizzes,
        private SlotService $slots,
    ) {
    }

    /** @return bool false bila kelas sudah punya kuis contoh */
    public function seed(int $courseId, int $teacherId): bool
    {
        if ($this->db->value('SELECT 1 FROM quizzes WHERE course_id = ? AND title = ?', [$courseId, self::PRACTICE])) {
            return false;
        }
        return $this->db->tx(function () use ($courseId, $teacherId) {
            $top = $this->categories->ensureDefault($courseId);
            $basic = $this->categories->create($courseId, $top, 'Latihan dasar');
            $exam = $this->categories->create($courseId, $top, 'Ulangan');
            $ids = [];
            foreach (self::basicQuestions() as $key => $form) {
                $ids[$key] = $this->question($basic, $form, $teacherId);
            }
            foreach (self::examQuestions() as $key => $form) {
                $ids[$key] = $this->question($exam, $form, $teacherId);
            }
            $position = (int) $this->db->value('SELECT coalesce(max(position), -1) + 1 FROM sections WHERE course_id = ?', [$courseId]);
            $section = $this->db->insert('sections', ['course_id' => $courseId, 'title' => 'Evaluasi', 'position' => $position]);

            $all = ['responses' => '1', 'marks' => '1', 'correct' => '1', 'feedback' => '1'];
            $practice = $this->quiz($courseId, $section, $teacherId, [
                'title' => self::PRACTICE, 'intro' => '<p>Latihan bebas: boleh dikerjakan berulang, nilai tertinggi dipakai.</p>',
                'time_limit_min' => '0', 'attempts_allowed' => '0', 'grade_method' => 'highest', 'questions_per_page' => '0',
                'shuffle_answers' => '1', 'tab_policy' => 'log', 'review' => ['after_submit' => $all, 'after_close' => $all],
            ]);
            $this->slots->addQuestions($practice, [$ids['mc1'], $ids['mc2'], $ids['tf1'], $ids['sa'], $ids['num']]);

            $exam60 = $this->quiz($courseId, $section, $teacherId, [
                'title' => self::EXAM, 'intro' => '<p>Kerjakan dengan jujur. Waktu 60 menit; jawaban tersimpan otomatis.</p>',
                'time_limit_min' => '60', 'attempts_allowed' => '1', 'grade_method' => 'highest', 'questions_per_page' => '5',
                'shuffle_questions' => '1', 'shuffle_answers' => '1', 'tab_policy' => 'warn',
                'review' => ['after_submit' => ['marks' => '1'], 'after_close' => $all],
            ]);
            $this->slots->addQuestions($exam60, [$ids['intro'], $ids['mc3'], $ids['tf2'], $ids['match'], $ids['cloze'], $ids['essay'], $ids['num']]);
            $this->slots->addRandom($exam60, $basic, false, 3, 1.0);
            return true;
        });
    }

    private function question(int $category, array $form, int $teacherId): int
    {
        $type = QuestionTypes::get($form['qtype']);
        $q = $type->fromForm($form);
        $errors = $type->validate($q);
        if ($errors !== []) {
            throw new \LogicException('Soal contoh tidak valid: ' . json_encode($errors));
        }
        $q['data'] += ['hints' => [], 'tags' => []];
        return $this->questions->create($category, $q, $teacherId);
    }

    private function quiz(int $courseId, int $section, int $teacherId, array $form): int
    {
        $r = QuizSettings::fromForm($form + ['max_grade' => '100', 'tab_limit' => '3', 'visible' => '1'], new \DateTimeZone(date_default_timezone_get()));
        if ($r['errors'] !== []) {
            throw new \LogicException('Kuis contoh tidak valid: ' . json_encode($r['errors']));
        }
        return $this->quizzes->create($courseId, $section, $r['settings'], true, $teacherId);
    }

    private static function mc(string $name, string $text, array $answers, bool $single = true): array
    {
        $rows = [];
        foreach ($answers as $t => $pct) {
            $rows[] = ['text' => "<p>$t</p>", 'fraction' => (string) $pct];
        }
        return ['qtype' => 'multichoice', 'name' => $name, 'questiontext' => "<p>$text</p>", 'single' => $single ? '1' : '0',
            'shuffleanswers' => '1', 'answernumbering' => 'abc', 'answer' => $rows,
            'correctfeedback' => 'Jawaban Anda benar.', 'partiallycorrectfeedback' => 'Jawaban Anda sebagian benar.', 'incorrectfeedback' => 'Jawaban Anda salah.'];
    }

    /** @return array<string,array> 6 soal kategori "Latihan dasar" */
    private static function basicQuestions(): array
    {
        return [
            'mc1' => self::mc('Ibu kota Indonesia', 'Ibu kota negara Indonesia saat ini adalah ...', ['Nusantara' => 100, 'Bandung' => 0, 'Surabaya' => 0, 'Medan' => 0]),
            'mc2' => self::mc('Hasil perkalian', 'Hasil dari 7 × 8 adalah ...', ['56' => 100, '54' => 0, '64' => 0, '48' => 0]),
            'tf1' => ['qtype' => 'truefalse', 'name' => 'Matahari terbit', 'questiontext' => '<p>Matahari terbit dari arah timur.</p>', 'correct' => 'true'],
            'sa' => ['qtype' => 'shortanswer', 'name' => 'Lambang sila pertama', 'questiontext' => '<p>Lambang sila pertama Pancasila adalah ...</p>',
                'answer' => [['text' => 'bintang', 'fraction' => '100']]],
            'num' => ['qtype' => 'numerical', 'name' => 'Jumlah hari', 'questiontext' => '<p>Berapa jumlah hari dalam satu minggu?</p>',
                'answer' => [['text' => '7', 'fraction' => '100', 'tolerance' => '0']]],
            'mc5' => self::mc('Planet terbesar', 'Planet terbesar di tata surya adalah ...', ['Jupiter' => 100, 'Mars' => 0, 'Bumi' => 0, 'Venus' => 0]),
        ];
    }

    /** @return array<string,array> 6 soal kategori "Ulangan" */
    private static function examQuestions(): array
    {
        return [
            'intro' => ['qtype' => 'description', 'name' => 'Petunjuk ulangan', 'questiontext' => '<p>Bacalah setiap soal dengan teliti sebelum menjawab.</p>'],
            'mc3' => self::mc('Bilangan prima', 'Pilih semua bilangan prima.', ['2' => 50, '3' => 50, '4' => -50, '9' => -50], false),
            'tf2' => ['qtype' => 'truefalse', 'name' => 'Air mendidih', 'questiontext' => '<p>Pada tekanan 1 atm, air mendidih pada suhu 50 °C.</p>', 'correct' => 'false'],
            'match' => ['qtype' => 'matching', 'name' => 'Pasangan negara', 'questiontext' => '<p>Pasangkan negara dengan ibu kotanya.</p>', 'shuffleanswers' => '1',
                'sub' => [['text' => 'Jepang', 'answer' => 'Tokyo'], ['text' => 'Malaysia', 'answer' => 'Kuala Lumpur'], ['text' => 'Thailand', 'answer' => 'Bangkok']],
                'correctfeedback' => 'Jawaban Anda benar.', 'partiallycorrectfeedback' => 'Jawaban Anda sebagian benar.', 'incorrectfeedback' => 'Jawaban Anda salah.'],
            'cloze' => ['qtype' => 'cloze', 'name' => 'Isian rumpang', 'questiontext' =>
                '<p>Indonesia merdeka pada tahun {1:NUMERICAL:=1945} dan proklamasi dibacakan oleh {1:MULTICHOICE:=Soekarno~Sudirman~Hatta}.</p>'],
            'essay' => ['qtype' => 'essay', 'name' => 'Pentingnya membaca', 'questiontext' => '<p>Jelaskan mengapa kebiasaan membaca penting bagi pelajar (minimal 3 kalimat).</p>',
                'responseformat' => 'editor', 'responserequired' => '1', 'responsefieldlines' => '10'],
        ];
    }
}
