<?php
declare(strict_types=1);

namespace App\Http\Controllers;

use App\Domain\Course\CourseAccess;
use App\Domain\Quiz\AttemptGrader;
use App\Domain\Quiz\AttemptMeta;
use App\Domain\Quiz\AttemptRepository;
use App\Domain\Quiz\QuestionRenderer;
use App\Domain\Quiz\QuizGrades;
use App\Domain\Quiz\QuizRepository;
use App\Http\CourseGuard;
use App\Http\Session\SessionStore;
use App\Http\View;
use App\Infra\Audit;
use App\Infra\Db;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

/** Hasil kuis, hapus attempt, penilaian esai massal, dan ubah nilai soal dari tinjauan. */
final class QuizResultController extends Controller
{
    public function __construct(
        private View $view,
        private CourseGuard $guard,
        private CourseAccess $access,
        private QuizRepository $quizzes,
        private AttemptRepository $attempts,
        private AttemptGrader $grader,
        private AttemptMeta $meta,
        private QuizGrades $grades,
        private QuestionRenderer $renderer,
        private SessionStore $session,
        private Audit $audit,
        private Db $db,
    ) {
    }

    public function results(Request $request, Response $response, array $args): Response
    {
        [$course, $quiz] = $this->load($request, $args);
        $q = $request->getQueryParams();
        $filter = ['status' => is_string($q['status'] ?? null) ? $q['status'] : '', 'q' => is_string($q['q'] ?? null) ? trim($q['q']) : ''];
        return $this->view->render($response, 'quiz/results.twig', [
            'course' => $course, 'quiz' => $quiz, 'tab' => 'results', 'filter' => $filter,
            'result' => $this->attempts->forQuiz((int) $quiz['id'], $filter, (int) ($q['page'] ?? 1)),
            'query' => $filter,
            'pendingCount' => array_sum(array_column($this->attempts->needingGrading((int) $quiz['id']), 'count')),
        ]);
    }

    public function deleteAttempt(Request $request, Response $response, array $args): Response
    {
        [$course, $quiz] = $this->load($request, $args);
        $attempt = $this->attempts->find((int) $args['aid']);
        $this->notFoundUnless($attempt && (int) $attempt['quiz_id'] === (int) $quiz['id'], $request);
        $this->db->exec('DELETE FROM quiz_attempts WHERE id = ?', [$attempt['id']]);
        $this->meta->forget((int) $attempt['id']);
        $this->grades->recompute((int) $quiz['id'], (int) $attempt['user_id']);
        $this->audit->log((int) $this->user($request)['id'], 'attempt.delete', 'attempt', (int) $attempt['id'],
            ['quiz_id' => (int) $quiz['id'], 'user_id' => (int) $attempt['user_id'], 'attempt_no' => (int) $attempt['attempt_no']]);
        $this->session->flash('success', 'Attempt dihapus; nilai kuis siswa dihitung ulang.');
        return $this->redirect($response, "/kelas/{$course['id']}/kuis/{$quiz['id']}/hasil");
    }

    public function grading(Request $request, Response $response, array $args): Response
    {
        [$course, $quiz] = $this->load($request, $args);
        return $this->view->render($response, 'quiz/grading.twig', [
            'course' => $course, 'quiz' => $quiz, 'tab' => 'grading', 'slots' => $this->attempts->needingGrading((int) $quiz['id']),
        ]);
    }

    public function gradeSlot(Request $request, Response $response, array $args): Response
    {
        [$course, $quiz] = $this->load($request, $args);
        return $this->slotPage($response, $course, $quiz, (int) $args['slot'], $request);
    }

    public function saveSlot(Request $request, Response $response, array $args): Response
    {
        [$course, $quiz] = $this->load($request, $args);
        $slot = (int) $args['slot'];
        $rows = array_column($this->attempts->answersForSlot((int) $quiz['id'], $slot), null, 'attempt_id');
        $this->notFoundUnless($rows, $request);
        $in = $this->input($request);
        $marks = is_array($in['marks'] ?? null) ? $in['marks'] : [];
        $comments = is_array($in['comments'] ?? null) ? $in['comments'] : [];
        // Validasi semua dulu agar tidak ada penyimpanan setengah jalan.
        $todo = [];
        $errors = [];
        foreach ($marks as $aid => $raw) {
            $aid = (int) $aid;
            $raw = is_scalar($raw) ? trim(str_replace(',', '.', (string) $raw)) : '';
            if (!isset($rows[$aid]) || $raw === '') {
                continue;
            }
            $max = (float) $rows[$aid]['maxmark'];
            if (!is_numeric($raw) || (float) $raw < 0 || (float) $raw > $max + 1e-9) {
                $errors[$aid] = sprintf('Nilai harus antara 0 dan %s.', self::num($max));
                continue;
            }
            $todo[$aid] = [(float) $raw, is_scalar($comments[$aid] ?? null) ? trim((string) $comments[$aid]) : ''];
        }
        if ($errors !== []) {
            return $this->slotPage($response, $course, $quiz, $slot, $request, $errors, $in, 422);
        }
        $userId = (int) $this->user($request)['id'];
        foreach ($todo as $aid => [$mark, $comment]) {
            $this->grader->setManualMark($aid, $slot, $mark, $comment, $userId);
            $this->audit->log($userId, 'grade.manual', 'attempt', $aid, ['quiz_id' => (int) $quiz['id'], 'slot' => $slot, 'mark' => $mark]);
        }
        $this->session->flash('success', count($todo) . ' jawaban dinilai.');
        return $this->redirect($response, "/kelas/{$course['id']}/kuis/{$quiz['id']}/penilaian/$slot");
    }

    /** Ubah nilai satu soal dari halaman tinjauan (guru/admin kelas). */
    public function override(Request $request, Response $response, array $args): Response
    {
        $attempt = $this->attempts->find((int) $args['aid']);
        $this->notFoundUnless($attempt, $request);
        $quiz = $this->quizzes->find((int) $attempt['quiz_id']);
        $this->forbidUnless(in_array($this->access->roleIn($this->user($request), (int) $quiz['course_id']), ['admin', 'teacher'], true), $request);
        $in = $this->input($request);
        $raw = str_replace(',', '.', $this->str($in, 'mark'));
        $slot = (int) $args['slot'];
        try {
            if (!is_numeric($raw)) {
                throw new \DomainException('Nilai harus berupa angka.');
            }
            $this->grader->setManualMark((int) $attempt['id'], $slot, (float) $raw, $this->str($in, 'comment'), (int) $this->user($request)['id']);
            $this->audit->log((int) $this->user($request)['id'], 'grade.override', 'attempt', (int) $attempt['id'], ['quiz_id' => (int) $quiz['id'], 'slot' => $slot, 'mark' => (float) $raw]);
            $this->session->flash('success', 'Nilai soal diubah.');
        } catch (\DomainException $e) {
            $this->session->flash('error', $e->getMessage());
        }
        return $this->redirect($response, "/attempt/{$attempt['id']}/tinjau#soal-$slot");
    }

    // ------------------------------------------------------------------

    private function slotPage(Response $response, array $course, array $quiz, int $slot, Request $request, array $errors = [], array $old = [], int $status = 200): Response
    {
        $rows = $this->attempts->answersForSlot((int) $quiz['id'], $slot);
        $this->notFoundUnless($rows, $request);
        $q = $request->getQueryParams();
        $onlyPending = ($q['semua'] ?? '') !== '1';
        $first = $rows[0];
        $parts = $this->renderer->parts((int) $quiz['id'], (int) $first['question_id'], (int) $first['version_id'], (int) $first['attempt_id']);
        foreach ($rows as &$r) {
            $r['pending'] = $r['graded_by'] === null && $r['fraction'] === null;
        }
        unset($r);
        $visible = array_values(array_filter($rows, fn ($r) => !$onlyPending || $r['pending'] || isset($errors[$r['attempt_id']])));
        return $this->view->render($response, 'quiz/grade_slot.twig', [
            'course' => $course, 'quiz' => $quiz, 'tab' => 'grading', 'slot' => $slot, 'rows' => $visible, 'all' => count($rows),
            'onlyPending' => $onlyPending, 'question' => $parts['text'], 'questionName' => $first['question_name'],
            'errors' => $errors, 'old' => $old,
        ], $status);
    }

    private static function num(float $v): string
    {
        return rtrim(rtrim(number_format($v, 2, ',', ''), '0'), ',');
    }

    /** @return array{0:array,1:array} */
    private function load(Request $request, array $args): array
    {
        $course = $this->guard->manage($request, (int) $args['id']);
        $quiz = $this->quizzes->findInCourse((int) $course['id'], (int) $args['qid']);
        $this->notFoundUnless($quiz, $request);
        return [$course, $quiz];
    }
}
