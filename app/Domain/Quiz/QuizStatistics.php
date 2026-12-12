<?php
declare(strict_types=1);

namespace App\Domain\Quiz;

use App\Infra\Db;

/**
 * Analisis butir soal: indeks kesukaran (facility) dan daya beda (D, metode kelompok 27%).
 * Dihitung dari attempt pertama yang sudah dinilai per siswa, seperti statistik kuis Moodle.
 */
final class QuizStatistics
{
    private const GROUP = 0.27;

    public function __construct(private Db $db)
    {
    }

    /**
     * @param list<array{total:float, slots:array<int,array{mark:?float,maxmark:float}>}> $attempts
     * @return array{count:int, slots:array<int,array{facility:?float, discrimination:?float, count:int}>}
     */
    public static function compute(array $attempts): array
    {
        $n = count($attempts);
        if ($n === 0) {
            return ['count' => 0, 'slots' => []];
        }
        // Urut total tertinggi dulu (usort stabil sejak PHP 8).
        usort($attempts, fn ($a, $b) => (float) $b['total'] <=> (float) $a['total']);
        $k = max(1, (int) round($n * self::GROUP));
        $upper = array_slice($attempts, 0, $k);
        $lower = array_slice($attempts, -$k);

        $slots = [];
        foreach ($attempts as $a) {
            foreach ($a['slots'] as $slot => $s) {
                if ((float) $s['maxmark'] > 0) {
                    $slots[(int) $slot] = true;
                }
            }
        }
        ksort($slots);
        $out = [];
        foreach (array_keys($slots) as $slot) {
            $all = self::fractions($attempts, $slot);
            $up = self::fractions($upper, $slot);
            $low = self::fractions($lower, $slot);
            $out[$slot] = [
                'facility' => $all === [] ? null : array_sum($all) / count($all) * 100,
                'discrimination' => $n < 2 || $up === [] || $low === [] ? null : array_sum($up) / count($up) - array_sum($low) / count($low),
                'count' => count($all),
            ];
        }
        return ['count' => $n, 'slots' => $out];
    }

    /** @return list<float> mark/maxmark per attempt (mark kosong = 0) */
    private static function fractions(array $attempts, int $slot): array
    {
        $f = [];
        foreach ($attempts as $a) {
            $s = $a['slots'][$slot] ?? null;
            if ($s !== null && (float) $s['maxmark'] > 0) {
                $f[] = (float) ($s['mark'] ?? 0) / (float) $s['maxmark'];
            }
        }
        return $f;
    }

    /** @return array{count:int, slots:array, average:?float} average = rata-rata nilai dalam persen */
    public function forQuiz(int $quizId): array
    {
        $rows = $this->db->all(
            "SELECT DISTINCT ON (user_id) id, layout, sumgrades, max_sumgrades
             FROM quiz_attempts WHERE quiz_id = ? AND status = 'graded'
             ORDER BY user_id, attempt_no",
            [$quizId]
        );
        if ($rows === []) {
            return ['count' => 0, 'slots' => [], 'average' => null];
        }
        $marks = [];
        $ids = '{' . implode(',', array_map(fn ($r) => (int) $r['id'], $rows)) . '}';
        foreach ($this->db->all('SELECT attempt_id, slot, mark FROM attempt_answers WHERE attempt_id = ANY(?::bigint[])', [$ids]) as $m) {
            $marks[(int) $m['attempt_id']][(int) $m['slot']] = $m['mark'] === null ? null : (float) $m['mark'];
        }
        $attempts = [];
        $percent = [];
        foreach ($rows as $r) {
            $slots = [];
            foreach (json_decode((string) $r['layout'], true) ?: [] as $l) {
                $slots[(int) $l['slot']] = ['mark' => $marks[(int) $r['id']][(int) $l['slot']] ?? null, 'maxmark' => (float) $l['maxmark']];
            }
            $attempts[] = ['total' => (float) $r['sumgrades'], 'slots' => $slots];
            $max = (float) $r['max_sumgrades'];
            $percent[] = $max > 0 ? max(0.0, (float) $r['sumgrades']) / $max * 100 : 0.0;
        }
        return self::compute($attempts) + ['average' => array_sum($percent) / count($percent)];
    }
}
