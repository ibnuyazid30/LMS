<?php
declare(strict_types=1);

namespace Tests\Integration\Quiz;

use App\Domain\Question\QuestionService;
use App\Domain\Quiz\QuizRepository;
use App\Domain\Quiz\QuizService;
use App\Domain\Quiz\QuizSettings;
use App\Domain\Quiz\SlotService;
use Tests\Support\HttpTestCase;
use Tests\Support\QuizFixtures;

final class QuizServiceTest extends HttpTestCase
{
    use QuizFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpCourse();
    }

    public function test_create_adds_quiz_item_to_section(): void
    {
        $id = $this->quiz(['title' => 'Latihan 1', 'intro' => '<p onclick="x()">Halo</p>']);
        $item = $this->db->one('SELECT * FROM course_items WHERE quiz_id = ?', [$id]);
        self::assertSame($this->section, (int) $item['section_id']);
        self::assertSame('quiz', $item['kind']);
        $quiz = $this->svc(QuizRepository::class)->findInCourse($this->course, $id);
        self::assertSame('Latihan 1', $quiz['title']);
        self::assertSame('<p>Halo</p>', $quiz['intro']);
        self::assertTrue($quiz['visible']);
        self::assertSame(QuizSettings::DEFAULT_REVIEW, $quiz['review_options']);
        self::assertNull($this->svc(QuizRepository::class)->findInCourse($this->db->insert('courses', ['code' => 'X', 'name' => 'X']), $id));
    }

    public function test_update_bumps_version_and_password_is_hashed(): void
    {
        $id = $this->quiz();
        $s = QuizSettings::fromForm(['title' => 'Baru', 'grade_method' => 'last', 'max_grade' => '10', 'questions_per_page' => '0',
            'tab_policy' => 'off', 'tab_limit' => '3', 'attempts_allowed' => '1', 'password' => 'rahasia'], new \DateTimeZone('Asia/Jakarta'))['settings'];
        $this->svc(QuizService::class)->update($id, $s, false);
        $row = $this->db->one('SELECT * FROM quizzes WHERE id = ?', [$id]);
        self::assertSame(2, (int) $row['version']);
        self::assertSame('Baru', $row['title']);
        self::assertStringStartsWith('$argon2id$', $row['password_hash']);
        self::assertFalse((bool) $this->db->value('SELECT visible FROM course_items WHERE quiz_id = ?', [$id]));
        // Sandi kosong = tidak diubah; clear = dihapus.
        $s['password'] = null;
        $this->svc(QuizService::class)->update($id, $s, true);
        self::assertSame($row['password_hash'], $this->db->value('SELECT password_hash FROM quizzes WHERE id = ?', [$id]));
        $s['password'] = '';
        $this->svc(QuizService::class)->update($id, $s, true);
        self::assertNull($this->db->value('SELECT password_hash FROM quizzes WHERE id = ?', [$id]));
    }

    public function test_delete_section_and_course_remove_quizzes(): void
    {
        $a = $this->quiz();
        $this->svc(QuizService::class)->deleteForSection($this->section);
        self::assertNull($this->db->one('SELECT id FROM quizzes WHERE id = ?', [$a]));
        $b = $this->quiz();
        $this->svc(SlotService::class)->addQuestions($b, [$this->mcQuestion()]);
        $this->svc(QuestionService::class)->deleteForCourse($this->course);
        self::assertSame(0, (int) $this->db->value('SELECT count(*) FROM quizzes'));
        self::assertSame(0, (int) $this->db->value('SELECT count(*) FROM questions'));
    }

    public function test_question_used_in_quiz_cannot_be_deleted(): void
    {
        $qid = $this->mcQuestion();
        $this->svc(SlotService::class)->addQuestions($this->quiz(['title' => 'Ulangan Harian']), [$qid]);
        try {
            $this->svc(QuestionService::class)->delete($this->course, [$qid]);
            self::fail('harus ditolak');
        } catch (\DomainException $e) {
            self::assertStringContainsString('Ulangan Harian', $e->getMessage());
        }
        self::assertNotNull($this->db->one('SELECT id FROM questions WHERE id = ?', [$qid]));
    }

    public function test_question_referenced_by_attempt_is_hidden_not_deleted(): void
    {
        $qid = $this->mcQuestion();
        $vid = (int) $this->db->value('SELECT current_version_id FROM questions WHERE id = ?', [$qid]);
        $quiz = $this->quiz();
        $this->db->insert('quiz_attempts', ['quiz_id' => $quiz, 'user_id' => $this->student['id'], 'attempt_no' => 1, 'status' => 'graded',
            'layout' => '[]', 'question_version_ids' => '{' . $vid . '}', 'max_sumgrades' => 1]);
        $n = $this->svc(QuestionService::class)->delete($this->course, [$qid]);
        self::assertSame(0, $n);
        self::assertTrue((bool) $this->db->value('SELECT hidden FROM questions WHERE id = ?', [$qid]));
    }
}
