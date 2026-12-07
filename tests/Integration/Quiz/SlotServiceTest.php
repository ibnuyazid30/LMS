<?php
declare(strict_types=1);

namespace Tests\Integration\Quiz;

use App\Domain\Question\CategoryRepository;
use App\Domain\Quiz\QuizRepository;
use App\Domain\Quiz\SlotService;
use Tests\Support\HttpTestCase;
use Tests\Support\QuizFixtures;

final class SlotServiceTest extends HttpTestCase
{
    use QuizFixtures;

    private SlotService $slots;
    private int $quiz;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpCourse();
        $this->slots = $this->svc(SlotService::class);
        $this->quiz = $this->quiz();
    }

    private function slotRows(): array
    {
        return $this->svc(QuizRepository::class)->slots($this->quiz);
    }

    public function test_add_questions_uses_default_grade(): void
    {
        $a = $this->mcQuestion(null, 'A', ['defaultgrade' => 2.0]);
        $b = $this->essayQuestion();
        self::assertSame(2, $this->slots->addQuestions($this->quiz, [$a, $b]));
        $rows = $this->slotRows();
        self::assertSame([$a, $b], array_map(fn ($r) => (int) $r['question_id'], $rows));
        self::assertSame(2.0, (float) $rows[0]['maxmark']);
        self::assertSame('A', $rows[0]['question_name']);
        self::assertSame([1, 2], array_map(fn ($r) => (int) $r['position'], $rows));
    }

    public function test_questions_of_other_course_rejected(): void
    {
        $other = $this->db->insert('courses', ['code' => 'IPA', 'name' => 'IPA']);
        $foreign = $this->mcQuestion($this->svc(CategoryRepository::class)->ensureDefault($other));
        $this->expectException(\DomainException::class);
        $this->slots->addQuestions($this->quiz, [$foreign]);
    }

    public function test_add_random_creates_one_slot_per_question(): void
    {
        $cat = $this->svc(CategoryRepository::class)->create($this->course, $this->top, 'Aljabar');
        self::assertSame(3, $this->slots->addRandom($this->quiz, $cat, true, 3, 2.0));
        $rows = $this->slotRows();
        self::assertCount(3, $rows);
        self::assertNull($rows[0]['question_id']);
        self::assertSame($cat, (int) $rows[0]['random_category_id']);
        self::assertTrue((bool) $rows[0]['random_include_sub']);
        self::assertSame('Aljabar', $rows[0]['category_name']);
        $this->expectException(\DomainException::class);
        $this->slots->addRandom($this->quiz, $this->svc(CategoryRepository::class)->ensureDefault($this->db->insert('courses', ['code' => 'B', 'name' => 'B'])), false, 1);
    }

    public function test_reorder_maxmark_and_remove(): void
    {
        $this->slots->addQuestions($this->quiz, [$this->mcQuestion(null, 'A'), $this->mcQuestion(null, 'B'), $this->mcQuestion(null, 'C')]);
        $ids = array_map(fn ($r) => (int) $r['id'], $this->slotRows());
        $this->slots->reorder($this->quiz, [$ids[2], $ids[0], $ids[1]]);
        self::assertSame(['C', 'A', 'B'], array_column($this->slotRows(), 'question_name'));
        $this->slots->setMaxmark($this->quiz, $ids[0], 5);
        self::assertSame(5.0, (float) $this->db->value('SELECT maxmark FROM quiz_slots WHERE id = ?', [$ids[0]]));
        $this->slots->remove($this->quiz, $ids[2]);
        self::assertSame(['A', 'B'], array_column($this->slotRows(), 'question_name'));
        self::assertSame([1, 2], array_map(fn ($r) => (int) $r['position'], $this->slotRows()));
        $this->expectException(\DomainException::class);
        $this->slots->setMaxmark($this->quiz, $ids[0], -1);
    }

    public function test_changes_rejected_after_attempt_exists(): void
    {
        $this->slots->addQuestions($this->quiz, [$this->mcQuestion()]);
        $this->db->insert('quiz_attempts', ['quiz_id' => $this->quiz, 'user_id' => $this->student['id'], 'attempt_no' => 1, 'status' => 'in_progress',
            'layout' => '[]', 'question_version_ids' => '{}', 'max_sumgrades' => 1]);
        try {
            $this->slots->addQuestions($this->quiz, [$this->mcQuestion(null, 'X')]);
            self::fail('harus terkunci');
        } catch (\DomainException $e) {
            self::assertStringContainsString('sudah dikerjakan', $e->getMessage());
        }
    }

    public function test_deleting_category_moves_random_slots_to_parent(): void
    {
        $cats = $this->svc(CategoryRepository::class);
        $cat = $cats->create($this->course, $this->top, 'Aljabar');
        $this->slots->addRandom($this->quiz, $cat, false, 1);
        $cats->delete($cat);
        self::assertSame($this->top, (int) $this->db->value('SELECT random_category_id FROM quiz_slots WHERE quiz_id = ?', [$this->quiz]));
    }
}
