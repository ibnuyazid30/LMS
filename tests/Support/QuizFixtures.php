<?php
declare(strict_types=1);

namespace Tests\Support;

use App\Domain\Question\CategoryRepository;
use App\Domain\Question\QuestionService;
use App\Domain\Question\QuestionTypes;
use App\Domain\Quiz\QuizService;
use App\Domain\Quiz\QuizSettings;

/** Pembuat data kuis untuk tes integrasi (dipakai dari HttpTestCase). */
trait QuizFixtures
{
    protected int $course;
    protected int $section;
    protected int $top;
    protected array $teacher;
    protected array $student;

    protected function setUpCourse(string $code = 'MTK'): void
    {
        $this->course = $this->db->insert('courses', ['code' => $code, 'name' => "Kelas $code"]);
        $this->section = $this->db->insert('sections', ['course_id' => $this->course, 'title' => 'Bab 1', 'position' => 0]);
        $this->teacher = $this->createUser('teacher');
        $this->student = $this->createUser('student');
        $this->db->exec("INSERT INTO course_members (course_id, user_id, role) VALUES (?, ?, 'teacher'), (?, ?, 'student')",
            [$this->course, $this->teacher['id'], $this->course, $this->student['id']]);
        $this->top = $this->svc(CategoryRepository::class)->ensureDefault($this->course);
    }

    /** @template T @param class-string<T> $id @return T */
    protected function svc(string $id): mixed
    {
        return $this->app->getContainer()->get($id);
    }

    protected function enrolStudent(?int $course = null): array
    {
        $u = $this->createUser('student');
        $this->db->exec("INSERT INTO course_members (course_id, user_id, role) VALUES (?, ?, 'student')", [$course ?? $this->course, $u['id']]);
        return $u;
    }

    /** Soal pilihan ganda: jawaban benar "A" (100%), "B" (0%), "C" (−50%). */
    protected function mcQuestion(?int $category = null, string $name = 'PG', array $over = []): int
    {
        $q = QuestionTypes::get('multichoice')->defaults();
        $q['name'] = $name;
        $q['questiontext'] = "<p>Soal $name</p>";
        $q['data']['shuffleanswers'] = false;
        $q['data']['answers'] = [
            ['text' => '<p>A</p>', 'format' => 'html', 'fraction' => 1.0, 'feedback' => ['text' => 'Umpan A', 'format' => 'html']],
            ['text' => '<p>B</p>', 'format' => 'html', 'fraction' => 0.0, 'feedback' => ['text' => 'Umpan B', 'format' => 'html']],
            ['text' => '<p>C</p>', 'format' => 'html', 'fraction' => -0.5, 'feedback' => ['text' => 'Umpan C', 'format' => 'html']],
        ];
        $q['data'] += ['hints' => [], 'tags' => []];
        return $this->svc(QuestionService::class)->create($category ?? $this->top, array_replace_recursive($q, $over), (int) $this->teacher['id']);
    }

    protected function essayQuestion(?int $category = null, string $name = 'Esai'): int
    {
        $q = QuestionTypes::get('essay')->defaults();
        $q['name'] = $name;
        $q['questiontext'] = '<p>Jelaskan.</p>';
        $q['data'] += ['hints' => [], 'tags' => []];
        return $this->svc(QuestionService::class)->create($category ?? $this->top, $q, (int) $this->teacher['id']);
    }

    protected function quiz(array $form = [], ?int $section = null): int
    {
        $r = QuizSettings::fromForm(array_merge(['title' => 'Kuis', 'grade_method' => 'highest', 'max_grade' => '100',
            'questions_per_page' => '1', 'tab_policy' => 'log', 'tab_limit' => '3', 'attempts_allowed' => '0'], $form), new \DateTimeZone('Asia/Jakarta'));
        if ($r['errors'] !== []) {
            throw new \LogicException(json_encode($r['errors']));
        }
        return $this->svc(QuizService::class)->create($this->course, $section ?? $this->section, $r['settings'], true, (int) $this->teacher['id']);
    }
}
