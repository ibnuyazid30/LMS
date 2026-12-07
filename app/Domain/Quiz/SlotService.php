<?php
declare(strict_types=1);

namespace App\Domain\Quiz;

use App\Domain\Question\CategoryRepository;
use App\Infra\Db;

/**
 * Susunan soal kuis. Setiap slot memuat satu soal tertentu atau satu soal acak dari kategori.
 * Setelah ada siswa yang mulai mengerjakan, susunan dikunci agar nilai antarsiswa sebanding.
 */
final class SlotService
{
    public const LOCKED = 'Kuis sudah dikerjakan siswa; susunan soal tidak bisa diubah.';

    public function __construct(private Db $db, private CategoryRepository $categories)
    {
    }

    /** @param list<int> $questionIds @return int jumlah slot baru (soal yang sudah ada di kuis dilewati) */
    public function addQuestions(int $quizId, array $questionIds): int
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $questionIds), fn ($i) => $i > 0)));
        if ($ids === []) {
            return 0;
        }
        return $this->locked($quizId, function (array $quiz) use ($quizId, $ids) {
            $rows = $this->db->all(
                'SELECT q.id, v.defaultgrade, v.qtype FROM questions q
                 JOIN question_categories c ON c.id = q.category_id
                 JOIN question_versions v ON v.id = q.current_version_id
                 WHERE c.course_id = ? AND q.id IN (' . Db::placeholders(count($ids)) . ')',
                [(int) $quiz['course_id'], ...$ids]
            );
            if (count($rows) !== count($ids)) {
                throw new \DomainException('Soal tidak ditemukan di bank soal kelas ini.');
            }
            $byId = array_column($rows, null, 'id');
            $existing = array_map('intval', array_column($this->db->all('SELECT question_id FROM quiz_slots WHERE quiz_id = ? AND question_id IS NOT NULL', [$quizId]), 'question_id'));
            $pos = $this->nextPosition($quizId);
            $n = 0;
            foreach ($ids as $id) {
                if (in_array($id, $existing, true)) {
                    continue;
                }
                $r = $byId[$id];
                $this->db->insert('quiz_slots', [
                    'quiz_id' => $quizId, 'position' => $pos++, 'question_id' => $id,
                    'maxmark' => $r['qtype'] === 'description' ? 0 : (float) $r['defaultgrade'],
                ]);
                $n++;
            }
            return $n;
        });
    }

    public function addRandom(int $quizId, int $categoryId, bool $includeSub, int $count, float $maxmark = 1.0): int
    {
        if ($count < 1 || $count > 100) {
            throw new \DomainException('Jumlah soal acak harus 1–100.');
        }
        self::checkMark($maxmark);
        return $this->locked($quizId, function (array $quiz) use ($quizId, $categoryId, $includeSub, $count, $maxmark) {
            if (!$this->categories->findInCourse((int) $quiz['course_id'], $categoryId)) {
                throw new \DomainException('Kategori tidak ditemukan di bank soal kelas ini.');
            }
            $pos = $this->nextPosition($quizId);
            for ($i = 0; $i < $count; $i++) {
                $this->db->insert('quiz_slots', [
                    'quiz_id' => $quizId, 'position' => $pos++, 'random_category_id' => $categoryId,
                    'random_include_sub' => $includeSub, 'maxmark' => $maxmark,
                ]);
            }
            return $count;
        });
    }

    public function remove(int $quizId, int $slotId): void
    {
        $this->locked($quizId, function () use ($quizId, $slotId) {
            $this->db->exec('DELETE FROM quiz_slots WHERE id = ? AND quiz_id = ?', [$slotId, $quizId]);
            $this->renumber($quizId, array_map('intval', array_column($this->db->all('SELECT id FROM quiz_slots WHERE quiz_id = ? ORDER BY position, id', [$quizId]), 'id')));
        });
    }

    /** @param list<int> $slotIds semua slot kuis dalam urutan baru */
    public function reorder(int $quizId, array $slotIds): void
    {
        $slotIds = array_values(array_unique(array_map('intval', $slotIds)));
        $this->locked($quizId, function () use ($quizId, $slotIds) {
            $current = array_map('intval', array_column($this->db->all('SELECT id FROM quiz_slots WHERE quiz_id = ?', [$quizId]), 'id'));
            $a = $current;
            $b = $slotIds;
            sort($a);
            sort($b);
            if ($a !== $b) {
                throw new \DomainException('Urutan soal tidak valid; muat ulang halaman.');
            }
            $this->renumber($quizId, $slotIds);
        });
    }

    public function setMaxmark(int $quizId, int $slotId, float $mark): void
    {
        self::checkMark($mark);
        $this->locked($quizId, function () use ($quizId, $slotId, $mark) {
            $this->db->exec('UPDATE quiz_slots SET maxmark = ? WHERE id = ? AND quiz_id = ?', [$mark, $slotId, $quizId]);
        });
    }

    // ------------------------------------------------------------------

    /** Kunci baris kuis (serialisasi dengan mulai attempt) lalu tolak bila sudah ada attempt. */
    private function locked(int $quizId, callable $fn): mixed
    {
        return $this->db->tx(function () use ($quizId, $fn) {
            $quiz = $this->db->one('SELECT id, course_id FROM quizzes WHERE id = ? FOR UPDATE', [$quizId]) ?? throw new \DomainException('Kuis tidak ditemukan.');
            if ($this->db->value('SELECT 1 FROM quiz_attempts WHERE quiz_id = ? LIMIT 1', [$quizId])) {
                throw new \DomainException(self::LOCKED);
            }
            return $fn($quiz);
        });
    }

    private function nextPosition(int $quizId): int
    {
        return (int) $this->db->value('SELECT coalesce(max(position), 0) + 1 FROM quiz_slots WHERE quiz_id = ?', [$quizId]);
    }

    /** @param list<int> $ids */
    private function renumber(int $quizId, array $ids): void
    {
        if ($ids === []) {
            return;
        }
        $this->db->exec(
            'UPDATE quiz_slots s SET position = v.pos FROM unnest(?::bigint[]) WITH ORDINALITY AS v(id, pos)
             WHERE s.id = v.id AND s.quiz_id = ?',
            ['{' . implode(',', $ids) . '}', $quizId]
        );
    }

    private static function checkMark(float $mark): void
    {
        if ($mark < 0 || $mark > 1000) {
            throw new \DomainException('Nilai maksimum soal harus 0–1000.');
        }
    }
}
