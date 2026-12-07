<?php
declare(strict_types=1);

namespace Tests\Integration\Quiz;

use App\Domain\Question\CategoryRepository;
use App\Domain\Question\QuestionService;
use App\Domain\Quiz\AttemptForbidden;
use App\Domain\Quiz\AttemptGrader;
use App\Domain\Quiz\AttemptService;
use App\Domain\Quiz\SlotService;
use App\Infra\Clock;
use App\Worker\Worker;
use Tests\Support\HttpTestCase;
use Tests\Support\QuizFixtures;

final class AttemptServiceTest extends HttpTestCase
{
    use QuizFixtures;

    private AttemptService $attempts;
    private Clock $clock;
    private int $t0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpCourse();
        $this->attempts = $this->svc(AttemptService::class);
        $this->clock = $this->svc(Clock::class);
        $this->t0 = (new \DateTimeImmutable('2026-12-10 08:00:00'))->getTimestamp();
        $this->at(0);
    }

    private function at(int $offsetSec): void
    {
        $this->clock->set(new \DateTimeImmutable('@' . ($this->t0 + $offsetSec)));
    }

    private function row(int $attemptId): array
    {
        $a = $this->db->one('SELECT * FROM quiz_attempts WHERE id = ?', [$attemptId]);
        $a['layout'] = json_decode($a['layout'], true);
        return $a;
    }

    private function answer(int $attemptId, int $slot): ?array
    {
        $r = $this->db->one('SELECT * FROM attempt_answers WHERE attempt_id = ? AND slot = ?', [$attemptId, $slot]);
        if ($r) {
            $r['response'] = json_decode($r['response'], true);
        }
        return $r;
    }

    /** Kuis dengan 2 soal PG (A benar) + opsi. @return array{0:int,1:list<int>} */
    private function mcQuiz(array $form = [], int $n = 2): array
    {
        $quiz = $this->quiz($form);
        $qs = [];
        for ($i = 0; $i < $n; $i++) {
            $qs[] = $this->mcQuestion(null, "PG$i");
        }
        $this->svc(SlotService::class)->addQuestions($quiz, $qs);
        return [$quiz, $qs];
    }

    private function start(int $quiz, ?array $user = null): int
    {
        return $this->attempts->start($quiz, (int) ($user ?? $this->student)['id'], '127.0.0.1', false);
    }

    private function save(int $attemptId, array $answers, array $events = [], ?array $user = null): array
    {
        return $this->attempts->save($attemptId, (int) ($user ?? $this->student)['id'], $answers, $events);
    }

    public function test_start_builds_layout_with_current_versions_and_deadline(): void
    {
        [$quiz, $qs] = $this->mcQuiz(['time_limit_min' => '60', 'questions_per_page' => '1']);
        $id = $this->start($quiz);
        $a = $this->row($id);
        self::assertSame('in_progress', $a['status']);
        self::assertSame(1, (int) $a['attempt_no']);
        self::assertCount(2, $a['layout']);
        self::assertSame([1, 2], array_column($a['layout'], 'slot'));
        self::assertSame([0, 1], array_column($a['layout'], 'page'));
        $vid = (int) $this->db->value('SELECT current_version_id FROM questions WHERE id = ?', [$qs[0]]);
        self::assertSame($vid, $a['layout'][0]['version_id']);
        self::assertSame('multichoice', $a['layout'][0]['qtype']);
        self::assertTrue($a['layout'][0]['single']);
        self::assertSame([0, 1, 2], $a['layout'][0]['order'], 'soal tidak mengizinkan acak jawaban');
        self::assertSame(2.0, (float) $a['max_sumgrades']);
        self::assertSame($this->t0 + 3600, strtotime($a['deadline_at']));
    }

    public function test_deadline_clamped_to_time_close(): void
    {
        [$quiz] = $this->mcQuiz(['time_limit_min' => '60', 'time_close' => date('Y-m-d\TH:i', $this->t0 + 1800)]);
        self::assertSame($this->t0 + 1800, strtotime($this->row($this->start($quiz))['deadline_at']));
    }

    public function test_second_start_resumes_and_unique_index_blocks_duplicate(): void
    {
        [$quiz] = $this->mcQuiz();
        $id = $this->start($quiz);
        self::assertSame($id, $this->start($quiz));
        try {
            $this->db->tx(fn () => $this->db->insert('quiz_attempts', ['quiz_id' => $quiz, 'user_id' => $this->student['id'], 'attempt_no' => 2,
                'status' => 'in_progress', 'layout' => '[]', 'question_version_ids' => '{}', 'max_sumgrades' => 1]));
            self::fail('unique index harus menolak');
        } catch (\PDOException $e) {
            self::assertSame('23505', $e->getCode());
        }
        self::assertSame($id, $this->start($quiz));
        self::assertSame(1, (int) $this->db->value('SELECT count(*) FROM quiz_attempts WHERE quiz_id = ?', [$quiz]));
    }

    public function test_random_slots_pick_distinct_visible_questions(): void
    {
        $cats = $this->svc(CategoryRepository::class);
        $cat = $cats->create($this->course, $this->top, 'Acak');
        $ids = [];
        for ($i = 0; $i < 5; $i++) {
            $ids[] = $this->mcQuestion($cat, "R$i");
        }
        $this->db->exec('UPDATE questions SET hidden = true WHERE id IN (?, ?)', [$ids[0], $ids[1]]);
        $quiz = $this->quiz();
        $this->svc(SlotService::class)->addRandom($quiz, $cat, false, 3);
        $layout = $this->row($this->start($quiz))['layout'];
        $picked = array_column($layout, 'question_id');
        sort($picked);
        self::assertSame([$ids[2], $ids[3], $ids[4]], $picked);

        $small = $cats->create($this->course, $this->top, 'Kecil');
        $this->mcQuestion($small, 'K1');
        $this->mcQuestion($small, 'K2');
        $quiz2 = $this->quiz(['title' => 'Kuis 2']);
        $this->svc(SlotService::class)->addRandom($quiz2, $small, false, 3);
        try {
            $this->start($quiz2);
            self::fail('kurang soal');
        } catch (\DomainException $e) {
            self::assertStringContainsString('Kecil', $e->getMessage());
        }
        self::assertSame(0, (int) $this->db->value('SELECT count(*) FROM quiz_attempts WHERE quiz_id = ?', [$quiz2]));
    }

    public function test_shuffle_questions_keeps_slot_identity(): void
    {
        $quiz = $this->quiz(['shuffle_questions' => '1', 'questions_per_page' => '2']);
        $ids = [];
        for ($i = 0; $i < 6; $i++) {
            $ids[] = $this->mcQuestion(null, "S$i");
        }
        $this->svc(SlotService::class)->addQuestions($quiz, $ids);
        $layout = $this->row($this->start($quiz))['layout'];
        foreach ($layout as $s) {
            self::assertSame($ids[$s['slot'] - 1], $s['question_id'], 'slot = posisi slot di kuis, sama untuk semua siswa');
        }
        self::assertSame([0, 0, 1, 1, 2, 2], array_column($layout, 'page'), 'halaman mengikuti urutan tampilan');
        $slots = array_column($layout, 'slot');
        sort($slots);
        self::assertSame([1, 2, 3, 4, 5, 6], $slots);
    }

    public function test_shuffle_answers_gives_permutation(): void
    {
        $quiz = $this->quiz(['shuffle_answers' => '1']);
        $qid = $this->mcQuestion(null, 'Acak', ['data' => ['shuffleanswers' => true]]);
        $this->svc(SlotService::class)->addQuestions($quiz, [$qid]);
        $order = $this->row($this->start($quiz))['layout'][0]['order'];
        sort($order);
        self::assertSame([0, 1, 2], $order);
    }

    public function test_autosave_keeps_highest_seq(): void
    {
        [$quiz] = $this->mcQuiz();
        $id = $this->start($quiz);
        $r = $this->save($id, [['slot' => 1, 'seq' => 200, 'response' => ['answer' => '1']], ['slot' => 2, 'seq' => 200, 'response' => ['answer' => '0']]]);
        self::assertSame([1, 2], $r['saved']);
        self::assertSame('in_progress', $r['status']);
        self::assertNull($r['remaining']);
        // Autosave lama yang datang terlambat tidak menimpa.
        $r = $this->save($id, [['slot' => 1, 'seq' => 100, 'response' => ['answer' => '2']]]);
        self::assertSame([], $r['saved']);
        self::assertSame(['answer' => 1], $this->answer($id, 1)['response']);
        $this->save($id, [['slot' => 1, 'seq' => 300, 'response' => ['answer' => '0']]]);
        self::assertSame(['answer' => 0], $this->answer($id, 1)['response']);
        // Slot tak dikenal diabaikan; jawaban dikosongkan tersimpan sebagai {}.
        $r = $this->save($id, [['slot' => 9, 'seq' => 400, 'response' => ['answer' => '0']], ['slot' => 2, 'seq' => 400, 'response' => []]]);
        self::assertSame([2], $r['saved']);
        self::assertSame([], $this->answer($id, 2)['response']);
    }

    public function test_autosave_grace_window(): void
    {
        [$quiz] = $this->mcQuiz(['time_limit_min' => '10']);
        $id = $this->start($quiz);
        $this->at(300);
        self::assertSame(300, $this->save($id, [])['remaining']);
        $this->at(610);
        $r = $this->save($id, [['slot' => 1, 'seq' => 1, 'response' => ['answer' => '0']]]);
        self::assertSame('in_progress', $r['status']);
        self::assertSame(0, $r['remaining']);
        self::assertSame([1], $r['saved']);
        $this->at(620);
        $r = $this->save($id, [['slot' => 2, 'seq' => 2, 'response' => ['answer' => '0']]]);
        self::assertSame('closed', $r['status']);
        self::assertSame([], $r['saved']);
        self::assertNull($this->answer($id, 2));
        self::assertNotSame('in_progress', $this->row($id)['status'], 'attempt langsung difinalisasi');
    }

    public function test_new_question_version_does_not_affect_running_attempt(): void
    {
        [$quiz, $qs] = $this->mcQuiz([], 1);
        $id = $this->start($quiz);
        $v1 = $this->row($id)['layout'][0]['version_id'];
        $svc = $this->svc(QuestionService::class);
        $q = $svc->load($qs[0]);
        // Versi 2: jawaban benar pindah ke B.
        $q['data']['answers'][0]['fraction'] = 0.0;
        $q['data']['answers'][1]['fraction'] = 1.0;
        $svc->update($qs[0], $q, (int) $this->teacher['id']);
        self::assertSame($v1, $this->row($id)['layout'][0]['version_id']);
        $this->attempts->submit($id, (int) $this->student['id'], [['slot' => 1, 'seq' => 1, 'response' => ['answer' => '0']]]);
        $this->svc(AttemptGrader::class)->grade($id);
        self::assertSame(1.0, (float) $this->row($id)['sumgrades'], 'dinilai dengan versi 1');
    }

    public function test_other_users_attempt_is_forbidden(): void
    {
        [$quiz] = $this->mcQuiz();
        $id = $this->start($quiz);
        $this->expectException(AttemptForbidden::class);
        $this->save($id, [['slot' => 1, 'seq' => 1, 'response' => ['answer' => '0']]], [], $this->enrolStudent());
    }

    public function test_tab_autosubmit_after_limit(): void
    {
        [$quiz] = $this->mcQuiz(['tab_policy' => 'autosubmit', 'tab_limit' => '2']);
        $id = $this->start($quiz);
        $r = $this->save($id, [], [['kind' => 'tab_hidden']]);
        self::assertSame(['in_progress', 1], [$r['status'], $r['warnings']]);
        $r = $this->save($id, [], [['kind' => 'tab_hidden'], ['kind' => 'bogus']]);
        self::assertSame('submitted', $r['status']);
        self::assertSame(2, (int) $this->row($id)['tab_violations']);
        self::assertSame(2, (int) $this->db->value('SELECT count(*) FROM attempt_events WHERE attempt_id = ?', [$id]));
    }

    public function test_tab_policy_off_ignores_events(): void
    {
        [$quiz] = $this->mcQuiz(['tab_policy' => 'off']);
        $id = $this->start($quiz);
        self::assertSame(0, $this->save($id, [], [['kind' => 'tab_hidden']])['warnings']);
        self::assertSame(0, (int) $this->db->value('SELECT count(*) FROM attempt_events WHERE attempt_id = ?', [$id]));
    }

    public function test_submit_queues_grading_and_worker_grades(): void
    {
        [$quiz] = $this->mcQuiz();
        $id = $this->start($quiz);
        $this->save($id, [['slot' => 1, 'seq' => 1, 'response' => ['answer' => '0']]]);
        $this->attempts->submit($id, (int) $this->student['id'], [['slot' => 2, 'seq' => 2, 'response' => ['answer' => '2']]]);
        $this->attempts->submit($id, (int) $this->student['id']);
        $a = $this->row($id);
        self::assertSame('submitted', $a['status']);
        self::assertNotNull($a['submitted_at']);
        self::assertSame(1, $this->redis->lLen('q:ready'), 'idempoten: satu job');
        self::assertTrue($this->svc(Worker::class)->runOnce(1));
        $a = $this->row($id);
        self::assertSame('graded', $a['status']);
        self::assertSame(0.5, (float) $a['sumgrades']);
        self::assertSame(-0.5, (float) $this->answer($id, 2)['fraction']);
        self::assertSame(25.0, (float) $this->db->value('SELECT grade FROM quiz_grades WHERE quiz_id = ? AND user_id = ?', [$quiz, $this->student['id']]), '0,5 dari 2 → 25');
        self::assertSame('closed', $this->save($id, [['slot' => 1, 'seq' => 9, 'response' => ['answer' => '1']]])['status']);
    }

    public function test_essay_needs_manual_grading(): void
    {
        $quiz = $this->quiz();
        $this->svc(SlotService::class)->addQuestions($quiz, [$this->mcQuestion(), $this->essayQuestion()]);
        $id = $this->start($quiz);
        $this->attempts->submit($id, (int) $this->student['id'], [
            ['slot' => 1, 'seq' => 1, 'response' => ['answer' => '0']], ['slot' => 2, 'seq' => 1, 'response' => ['answer' => '<p>Jawaban saya</p>']]]);
        $grader = $this->svc(AttemptGrader::class);
        $grader->grade($id);
        $a = $this->row($id);
        self::assertSame('submitted', $a['status']);
        self::assertTrue((bool) $a['needs_grading']);
        self::assertNull($this->db->value('SELECT grade FROM quiz_grades WHERE quiz_id = ?', [$quiz]));
        try {
            $grader->setManualMark($id, 2, 5, '', (int) $this->teacher['id']);
            self::fail('melebihi maxmark');
        } catch (\DomainException) {
        }
        $grader->setManualMark($id, 2, 0.5, 'Kurang lengkap', (int) $this->teacher['id']);
        $a = $this->row($id);
        self::assertSame('graded', $a['status']);
        self::assertFalse((bool) $a['needs_grading']);
        self::assertSame(1.5, (float) $a['sumgrades']);
        self::assertSame('Kurang lengkap', $this->answer($id, 2)['comment']);
        // Penilaian ulang otomatis tidak menimpa nilai manual.
        $grader->grade($id);
        self::assertSame(0.5, (float) $this->answer($id, 2)['mark']);
        self::assertSame(75.0, (float) $this->db->value('SELECT grade FROM quiz_grades WHERE quiz_id = ?', [$quiz]));
    }

    public function test_finalize_due_submits_overdue_attempts_with_saved_answers(): void
    {
        [$quiz] = $this->mcQuiz(['time_limit_min' => '1']);
        $id = $this->start($quiz);
        $other = $this->start($quiz, $this->enrolStudent());
        $this->save($id, [['slot' => 1, 'seq' => 1, 'response' => ['answer' => '0']]]);
        $this->at(70);
        self::assertSame(0, $this->attempts->finalizeDue($this->t0 + 70), 'masih dalam grace');
        $this->at(80);
        self::assertSame(2, $this->attempts->finalizeDue($this->t0 + 80));
        self::assertSame('submitted', $this->row($id)['status']);
        self::assertSame($this->t0 + 60, strtotime($this->row($id)['submitted_at']), 'waktu kirim = batas waktu');
        self::assertSame('submitted', $this->row($other)['status']);
        // Sapuan DB menemukan attempt yang tidak ada di ZSET (mis. Redis dikosongkan).
        $third = $this->start($quiz, $this->enrolStudent());
        $this->redis->del('attempts:deadlines');
        $this->at(200);
        self::assertSame(1, $this->attempts->finalizeDue($this->t0 + 200));
        self::assertSame('submitted', $this->row($third)['status']);
        $this->svc(Worker::class)->runOnce(1);
        self::assertSame(1.0, (float) $this->row($id)['sumgrades']);
    }

    public function test_attempts_allowed_enforced(): void
    {
        [$quiz] = $this->mcQuiz(['attempts_allowed' => '1']);
        $id = $this->start($quiz);
        $this->attempts->submit($id, (int) $this->student['id']);
        $this->expectException(\DomainException::class);
        $this->expectExceptionMessage('habis');
        $this->start($quiz);
    }
}
