<?php
declare(strict_types=1);

namespace Tests\Integration;

use App\Domain\Quiz\SlotService;
use Tests\Support\HttpTestCase;
use Tests\Support\QuizFixtures;

/**
 * Anggaran ukuran halaman siswa (spec §10: < 100 KB). Dihitung seperti yang dikirim Nginx:
 * HTML + semua aset lokal yang dirujuk, masing-masing dikompres gzip level 5.
 */
final class PageBudgetTest extends HttpTestCase
{
    use QuizFixtures;

    private const BUDGET = 100 * 1024;

    private function weight(string $html): int
    {
        $total = strlen(gzencode($html, 5));
        preg_match_all('#(?:src|href)="(/assets/[^"?]+)#', $html, $m);
        foreach (array_unique($m[1]) as $asset) {
            $file = dirname(__DIR__, 2) . '/public' . $asset;
            self::assertFileExists($file);
            $total += strlen(gzencode((string) file_get_contents($file), 5));
        }
        return $total;
    }

    public function test_student_pages_stay_under_100kb(): void
    {
        $this->setUpCourse();
        $quiz = $this->quiz(['title' => 'Ujian', 'questions_per_page' => '5']);
        $ids = [];
        for ($i = 1; $i <= 10; $i++) {
            $ids[] = $this->mcQuestion(null, "PG $i");
        }
        $this->svc(SlotService::class)->addQuestions($quiz, $ids);

        $login = $this->body($this->get('/login'));
        self::assertLessThan(self::BUDGET, $this->weight($login), 'halaman login');

        $this->actingAs($this->student);
        $course = $this->body($this->get("/kelas/{$this->course}"));
        self::assertLessThan(self::BUDGET, $this->weight($course), 'halaman kelas');

        $r = $this->post("/kelas/{$this->course}/kuis/$quiz/mulai", []);
        self::assertSame(302, $r->getStatusCode());
        $page = $this->body($this->get($r->getHeaderLine('Location')));
        self::assertStringContainsString('attempt.js', $page);
        self::assertLessThan(self::BUDGET, $w = $this->weight($page), 'halaman pengerjaan kuis');
    }
}
