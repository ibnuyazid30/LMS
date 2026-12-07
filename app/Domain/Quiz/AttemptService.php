<?php
declare(strict_types=1);

namespace App\Domain\Quiz;

use App\Domain\Question\CategoryRepository;
use App\Infra\Clock;
use App\Infra\Db;
use App\Infra\Queue;

/**
 * Siklus hidup attempt: mulai (layout dibekukan per versi soal), autosave, kirim, finalisasi otomatis.
 * Batas waktu dihitung server; jawaban diterima sampai deadline + GRACE detik.
 */
final class AttemptService
{
    public const GRACE = 15;
    private const TAB_EVENTS = ['tab_hidden', 'tab_blur'];
    private const MAX_EVENTS = 20;

    public function __construct(
        private Db $db,
        private AttemptMeta $meta,
        private AttemptRepository $attempts,
        private QuizRepository $quizzes,
        private CategoryRepository $categories,
        private Queue $queue,
        private Clock $clock,
    ) {
    }

    /** Lanjutkan attempt yang sedang berjalan, atau buat baru bila aturan akses mengizinkan. */
    public function start(int $quizId, int $userId, string $ip, bool $passwordOk): int
    {
        $open = $this->attempts->openFor($quizId, $userId);
        if ($open !== null) {
            if (!$this->expired($open)) {
                return (int) $open['id'];
            }
            $this->finalize((int) $open['id']);
        }
        try {
            [$id, $attempt, $quiz] = $this->db->tx(fn () => $this->create($quizId, $userId, $ip, $passwordOk));
        } catch (\PDOException $e) {
            // Dua permintaan "mulai" bersamaan: unique index menolak yang kedua → lanjutkan yang pertama.
            $existing = $e->getCode() === '23505' ? $this->attempts->openFor($quizId, $userId) : null;
            if ($existing === null) {
                throw $e;
            }
            return (int) $existing['id'];
        }
        $this->meta->put($attempt, $quiz);
        return $id;
    }

    /**
     * Autosave: satu UPSERT untuk semua slot; seq terbesar menang.
     * @param list<array{slot:int,seq:int,response:mixed}> $answers
     * @param list<array{kind:string,at?:int}> $events
     * @return array{saved:list<int>, remaining:?int, status:string, warnings:int}
     */
    public function save(int $attemptId, int $userId, array $answers, array $events = []): array
    {
        $meta = $this->ownedMeta($attemptId, $userId);
        $now = $this->clock->ts();
        $remaining = $meta['deadline'] > 0 ? max(0, $meta['deadline'] - $now) : null;
        if ($meta['status'] !== 'in_progress') {
            return ['saved' => [], 'remaining' => $remaining, 'status' => 'closed', 'warnings' => 0];
        }
        if ($meta['deadline'] > 0 && $now > $meta['deadline'] + self::GRACE) {
            $this->finalize($attemptId);
            return ['saved' => [], 'remaining' => 0, 'status' => 'closed', 'warnings' => 0];
        }
        $saved = $this->upsert($attemptId, $meta, $answers);
        $status = 'in_progress';
        $warnings = $this->recordEvents($attemptId, $meta, $events);
        if ($warnings !== null && $meta['tab_policy'] === 'autosubmit' && $warnings >= $meta['tab_limit']) {
            $this->finalize($attemptId);
            $status = 'submitted';
        }
        if ($warnings === null) {
            $warnings = $meta['tab_policy'] === 'off' ? 0 : (int) $this->db->value('SELECT tab_violations FROM quiz_attempts WHERE id = ?', [$attemptId]);
        }
        return ['saved' => $saved, 'remaining' => $remaining, 'status' => $status, 'warnings' => $warnings];
    }

    /** Kirim attempt (idempoten). Jawaban terakhir disimpan bila masih dalam batas waktu + grace. */
    public function submit(int $attemptId, int $userId, array $answers = []): void
    {
        $meta = $this->ownedMeta($attemptId, $userId);
        if ($meta['status'] === 'in_progress' && $answers !== []
            && ($meta['deadline'] === 0 || $this->clock->ts() <= $meta['deadline'] + self::GRACE)) {
            $this->upsert($attemptId, $meta, $answers);
        }
        $this->finalize($attemptId);
    }

    /** Kirim attempt yang batas waktunya (+ grace) sudah lewat. @return int jumlah yang dikirim */
    public function finalizeDue(int $now, bool $sweepDb = true): int
    {
        $until = $now - self::GRACE - 1;
        $ids = $this->meta->due($until);
        if ($sweepDb) {
            $ids = array_merge($ids, array_map('intval', array_column($this->db->all(
                "SELECT id FROM quiz_attempts WHERE status = 'in_progress' AND deadline_at <= to_timestamp(?) LIMIT 500", [$until]), 'id')));
        }
        $n = 0;
        foreach (array_unique($ids) as $id) {
            if ($this->finalize($id)) {
                $n++;
            }
        }
        return $n;
    }

    // ------------------------------------------------------------------

    /** @return array{0:int,1:array,2:array} */
    private function create(int $quizId, int $userId, string $ip, bool $passwordOk): array
    {
        // FOR SHARE: berjalan bersamaan dengan "mulai" siswa lain, tetapi menunggu perubahan susunan soal.
        $quiz = $this->db->one('SELECT * FROM quizzes WHERE id = ? FOR SHARE', [$quizId]) ?? throw new \DomainException('Kuis tidak ditemukan.');
        $now = $this->clock->now();
        $denied = AccessRules::check($quiz, $this->attempts->countFor($quizId, $userId), $ip, $passwordOk, $now);
        if ($denied !== null) {
            throw new \DomainException($denied);
        }
        $layout = $this->layout($quiz);
        $deadline = null;
        if ($quiz['time_limit_sec']) {
            $deadline = $now->getTimestamp() + (int) $quiz['time_limit_sec'];
        }
        if ($quiz['time_close']) {
            $close = strtotime((string) $quiz['time_close']);
            $deadline = $deadline === null ? $close : min($deadline, $close);
        }
        $row = [
            'quiz_id' => $quizId,
            'user_id' => $userId,
            'attempt_no' => (int) $this->db->value('SELECT coalesce(max(attempt_no), 0) + 1 FROM quiz_attempts WHERE quiz_id = ? AND user_id = ?', [$quizId, $userId]),
            'status' => 'in_progress',
            'started_at' => $now,
            'deadline_at' => $deadline === null ? null : $now->setTimestamp($deadline),
            'layout' => json_encode($layout, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
            'question_version_ids' => '{' . implode(',', array_column($layout, 'version_id')) . '}',
            'max_sumgrades' => array_sum(array_column($layout, 'maxmark')),
        ];
        $id = $this->db->insert('quiz_attempts', $row);
        $attempt = ['id' => $id, 'layout' => $layout, 'deadline_at' => $row['deadline_at']?->format(DATE_ATOM)] + $row;
        return [$id, $attempt, $quiz];
    }

    /** Susunan soal attempt: soal acak dipilih, versi dibekukan, urutan jawaban diacak. */
    private function layout(array $quiz): array
    {
        $slots = $this->quizzes->slots((int) $quiz['id']);
        if ($slots === []) {
            throw new \DomainException('Kuis belum berisi soal.');
        }
        $used = array_map('intval', array_filter(array_column($slots, 'question_id')));
        $picked = [];
        foreach ($slots as $i => $s) {
            if ($s['question_id'] !== null) {
                $picked[$i] = (int) $s['question_id'];
                continue;
            }
            $cats = $s['random_include_sub'] ? $this->categories->descendantIds((int) $s['random_category_id']) : [(int) $s['random_category_id']];
            $params = [...$cats, ...$used];
            $candidates = array_map('intval', array_column($this->db->all(
                'SELECT q.id FROM questions q JOIN question_versions v ON v.id = q.current_version_id
                 WHERE q.category_id IN (' . Db::placeholders(count($cats)) . ") AND NOT q.hidden AND v.qtype <> 'description'"
                . ($used === [] ? '' : ' AND q.id NOT IN (' . Db::placeholders(count($used)) . ')'),
                $params
            ), 'id'));
            if ($candidates === []) {
                throw new \DomainException(sprintf('Kategori soal acak "%s" tidak memiliki cukup soal.', $s['category_name']));
            }
            $picked[$i] = $candidates[random_int(0, count($candidates) - 1)];
            $used[] = $picked[$i];
        }
        $ids = array_values(array_unique($picked));
        $versions = [];
        foreach ($this->db->all(
            'SELECT q.id, v.id AS version_id, v.qtype, v.data FROM questions q JOIN question_versions v ON v.id = q.current_version_id
             WHERE q.id IN (' . Db::placeholders(count($ids)) . ')', $ids) as $r) {
            $versions[(int) $r['id']] = $r;
        }
        $order = array_keys($slots);
        if ($quiz['shuffle_questions']) {
            shuffle($order);
        }
        $perPage = (int) $quiz['questions_per_page'];
        $shuffle = (bool) $quiz['shuffle_answers'];
        $layout = [];
        foreach ($order as $n => $i) {
            $v = $versions[$picked[$i]] ?? throw new \DomainException('Soal di kuis tidak ditemukan.');
            $data = json_decode((string) $v['data'], true) ?: [];
            $entry = [
                // slot = posisi slot di kuis (sama untuk semua siswa); urutan list = urutan tampilan.
                'slot' => $i + 1,
                'page' => $perPage > 0 ? intdiv($n, $perPage) : 0,
                'maxmark' => $v['qtype'] === 'description' ? 0.0 : (float) $slots[$i]['maxmark'],
                'question_id' => $picked[$i],
                'version_id' => (int) $v['version_id'],
                'qtype' => $v['qtype'],
            ];
            $layout[] = $entry + self::shape($v['qtype'], $data, $shuffle);
        }
        return $layout;
    }

    /** Bagian layout khusus tipe soal (lihat ResponseNormalizer). */
    private static function shape(string $qtype, array $data, bool $shuffleQuiz): array
    {
        $perm = function (int $n, bool $shuffle): array {
            $o = $n > 0 ? range(0, $n - 1) : [];
            if ($shuffle) {
                shuffle($o);
            }
            return $o;
        };
        switch ($qtype) {
            case 'multichoice':
                return ['single' => !empty($data['single']), 'order' => $perm(count($data['answers'] ?? []), $shuffleQuiz && !empty($data['shuffleanswers']))];
            case 'matching':
                $q = ['data' => $data];
                $stems = Grader::matchingStems($q);
                $doShuffle = $shuffleQuiz && !empty($data['shuffleanswers']);
                if ($doShuffle) {
                    shuffle($stems);
                }
                return ['stems' => $stems, 'choices' => $perm(count(Grader::matchingChoices($q)), true)];
            case 'cloze':
                $subs = [];
                foreach ($data['subquestions'] ?? [] as $k => $sq) {
                    $sub = ['type' => $sq['type'], 'count' => count($sq['answers'] ?? [])];
                    if (in_array($sq['type'], ['multichoice', 'multiresponse'], true)) {
                        $sub['order'] = $perm($sub['count'], $shuffleQuiz && !empty($sq['shuffle']));
                    }
                    $subs[$k + 1] = $sub;
                }
                return ['subs' => $subs];
            default:
                return [];
        }
    }

    private function ownedMeta(int $attemptId, int $userId): array
    {
        $meta = $this->meta->get($attemptId);
        if ($meta === null || $meta['user_id'] !== $userId) {
            throw new AttemptForbidden('Attempt tidak ditemukan.');
        }
        return $meta;
    }

    /** Sisa detik attempt (null = tanpa batas waktu). */
    public function remaining(array $attempt): ?int
    {
        return $attempt['deadline_at'] === null ? null : max(0, strtotime((string) $attempt['deadline_at']) - $this->clock->ts());
    }

    /** Batas waktu + grace sudah lewat. */
    public function expired(array $attempt): bool
    {
        return $attempt['deadline_at'] !== null && $this->clock->ts() > strtotime((string) $attempt['deadline_at']) + self::GRACE;
    }

    /** @return list<int> slot yang benar-benar tersimpan */
    private function upsert(int $attemptId, array $meta, array $answers): array
    {
        $rows = [];
        foreach ($answers as $a) {
            $slot = (int) ($a['slot'] ?? 0);
            $layoutSlot = $meta['slots'][$slot] ?? $meta['slots'][(string) $slot] ?? null;
            $seq = (int) ($a['seq'] ?? 0);
            if ($layoutSlot === null || $seq <= 0) {
                continue;
            }
            $response = ResponseNormalizer::normalize((string) $layoutSlot['qtype'], $a['response'] ?? [], $layoutSlot);
            if (!isset($rows[$slot]) || $rows[$slot][1] < $seq) {
                $rows[$slot] = [$response, min($seq, PHP_INT_MAX)];
            }
        }
        if ($rows === []) {
            return [];
        }
        $values = [];
        $params = [];
        foreach ($rows as $slot => [$response, $seq]) {
            $values[] = '(?, ?, ?::jsonb, ?, now())';
            array_push($params, $attemptId, $slot, $response === [] ? '{}' : json_encode($response, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), $seq);
        }
        $saved = array_map('intval', array_column($this->db->all(
            'INSERT INTO attempt_answers (attempt_id, slot, response, seq, saved_at) VALUES ' . implode(', ', $values) . '
             ON CONFLICT (attempt_id, slot) DO UPDATE SET response = EXCLUDED.response, seq = EXCLUDED.seq, saved_at = EXCLUDED.saved_at
             WHERE attempt_answers.seq < EXCLUDED.seq
             RETURNING slot',
            $params
        ), 'slot'));
        sort($saved);
        return $saved;
    }

    /** @return int|null jumlah pelanggaran terbaru, null bila tidak ada event yang dicatat */
    private function recordEvents(int $attemptId, array $meta, array $events): ?int
    {
        if ($meta['tab_policy'] === 'off') {
            return null;
        }
        $kinds = [];
        foreach (array_slice($events, 0, self::MAX_EVENTS) as $e) {
            if (is_array($e) && in_array($e['kind'] ?? null, self::TAB_EVENTS, true)) {
                $kinds[] = $e['kind'];
            }
        }
        if ($kinds === []) {
            return null;
        }
        $values = implode(', ', array_fill(0, count($kinds), '(?, ?)'));
        $params = [];
        foreach ($kinds as $k) {
            array_push($params, $attemptId, $k);
        }
        $this->db->exec("INSERT INTO attempt_events (attempt_id, kind) VALUES $values", $params);
        return (int) $this->db->value(
            "UPDATE quiz_attempts SET tab_violations = tab_violations + ? WHERE id = ? AND status = 'in_progress' RETURNING tab_violations",
            [count($kinds), $attemptId]
        );
    }

    /** Ubah status ke submitted dan antrekan penilaian. True bila attempt ini baru saja dikirim. */
    private function finalize(int $attemptId): bool
    {
        $now = $this->clock->now()->format(DATE_ATOM);
        $done = $this->db->value(
            "UPDATE quiz_attempts SET status = 'submitted',
                submitted_at = CASE WHEN deadline_at IS NOT NULL AND deadline_at < ?::timestamptz THEN deadline_at ELSE ?::timestamptz END
             WHERE id = ? AND status = 'in_progress' RETURNING id",
            [$now, $now, $attemptId]
        );
        $this->meta->setStatus($attemptId, 'submitted');
        if ($done) {
            $this->queue->push('grade_attempt', ['attempt_id' => $attemptId]);
            return true;
        }
        return false;
    }
}
