<?php
declare(strict_types=1);

namespace App\LoadTest;

use App\Infra\Db;

/** Memeriksa hasil load test: setiap jawaban final yang dikirim k6 harus ada di database. */
final class Verifier
{
    private const MAX_EXAMPLES = 10;

    public function __construct(private Db $db)
    {
    }

    /** @return array{attempts:int, submitted:int, graded:int, in_progress:int, expected:int, missing:int, wrong:int, examples:list<string>} */
    public function verify(int $quizId): array
    {
        $r = ['attempts' => 0, 'submitted' => 0, 'graded' => 0, 'in_progress' => 0, 'expected' => 0, 'missing' => 0, 'wrong' => 0, 'examples' => []];
        $answers = [];
        foreach ($this->db->all(
            'SELECT x.attempt_id, x.slot, x.response FROM attempt_answers x JOIN quiz_attempts a ON a.id = x.attempt_id WHERE a.quiz_id = ?',
            [$quizId]
        ) as $row) {
            $answers[(int) $row['attempt_id']][(int) $row['slot']] = json_decode((string) $row['response'], true) ?: [];
        }
        foreach ($this->db->all(
            'SELECT a.id, a.status, a.sumgrades, a.layout, u.username FROM quiz_attempts a JOIN users u ON u.id = a.user_id WHERE a.quiz_id = ? ORDER BY a.id',
            [$quizId]
        ) as $a) {
            $r['attempts']++;
            if ($a['status'] === 'in_progress') {
                $r['in_progress']++;
                $this->example($r, "{$a['username']}: attempt {$a['id']} belum dikirim");
                continue;
            }
            $r['submitted']++;
            // Dinilai otomatis = sumgrades terisi (esai yang menunggu guru tetap berstatus submitted).
            if ($a['status'] === 'graded' || $a['sumgrades'] !== null) {
                $r['graded']++;
            }
            foreach (json_decode((string) $a['layout'], true) ?: [] as $slot) {
                $want = AnswerKey::final((string) $a['username'], $slot);
                if ($want === null) {
                    continue;
                }
                $r['expected']++;
                $got = $answers[(int) $a['id']][(int) $slot['slot']] ?? [];
                if ($got === []) {
                    $r['missing']++;
                    $this->example($r, "{$a['username']} slot {$slot['slot']}: tidak tersimpan");
                } elseif ($got != $want) {
                    $r['wrong']++;
                    $this->example($r, "{$a['username']} slot {$slot['slot']}: tersimpan " . json_encode($got) . ', seharusnya ' . json_encode($want));
                }
            }
        }
        return $r;
    }

    public static function passed(array $r): bool
    {
        return $r['missing'] + $r['wrong'] + $r['in_progress'] === 0 && $r['graded'] === $r['submitted'];
    }

    private function example(array &$r, string $line): void
    {
        if (count($r['examples']) < self::MAX_EXAMPLES) {
            $r['examples'][] = $line;
        }
    }
}
