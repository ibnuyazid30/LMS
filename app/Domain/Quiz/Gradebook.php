<?php
declare(strict_types=1);

namespace App\Domain\Quiz;

use App\Infra\Db;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Common\Entity\Style\Style;
use OpenSpout\Writer\XLSX\Writer;

/** Rekap nilai kuis per kelas (dari quiz_grades) dan ekspornya ke CSV/XLSX. */
final class Gradebook
{
    public const FORMATS = ['csv', 'xlsx'];

    public function __construct(private Db $db)
    {
    }

    /** @return list<array{id:int,title:string,max_grade:float,visible:bool,review_options:array,time_close:?string}> kuis kelas, urut topik & posisi */
    public function quizzes(int $courseId): array
    {
        $rows = $this->db->all(
            'SELECT z.id, z.title, z.max_grade, z.review_options, z.time_close, ci.visible
             FROM quizzes z
             JOIN course_items ci ON ci.quiz_id = z.id
             JOIN sections s ON s.id = ci.section_id
             WHERE z.course_id = ?
             ORDER BY s.position, s.id, ci.position, ci.id',
            [$courseId]
        );
        return array_map(fn ($r) => [
            'id' => (int) $r['id'],
            'title' => (string) $r['title'],
            'max_grade' => (float) $r['max_grade'],
            'visible' => (bool) $r['visible'],
            'review_options' => json_decode((string) $r['review_options'], true) ?: QuizSettings::DEFAULT_REVIEW,
            'time_close' => $r['time_close'],
        ], $rows);
    }

    /**
     * @return array{quizzes:list<array{id:int,title:string,max_grade:float}>, rows:list<array{user_id:int,name:string,username:string,grades:array<int,?float>}>}
     */
    public function forCourse(int $courseId): array
    {
        $quizzes = array_map(fn ($q) => ['id' => $q['id'], 'title' => $q['title'], 'max_grade' => $q['max_grade']], $this->quizzes($courseId));
        $empty = array_fill_keys(array_column($quizzes, 'id'), null);
        $rows = [];
        foreach ($this->db->all(
            "SELECT u.id, u.name, u.username, g.quiz_id, g.grade
             FROM course_members m
             JOIN users u ON u.id = m.user_id
             LEFT JOIN (SELECT qg.* FROM quiz_grades qg JOIN quizzes z ON z.id = qg.quiz_id AND z.course_id = ?) g ON g.user_id = u.id
             WHERE m.course_id = ? AND m.role = 'student'
             ORDER BY lower(u.name), u.username, u.id",
            [$courseId, $courseId]
        ) as $r) {
            $uid = (int) $r['id'];
            $rows[$uid] ??= ['user_id' => $uid, 'name' => (string) $r['name'], 'username' => (string) $r['username'], 'grades' => $empty];
            if ($r['quiz_id'] !== null && array_key_exists((int) $r['quiz_id'], $empty)) {
                $rows[$uid]['grades'][(int) $r['quiz_id']] = (float) $r['grade'];
            }
        }
        return ['quizzes' => $quizzes, 'rows' => array_values($rows)];
    }

    /**
     * Nilai seorang siswa: hanya kuis yang tampil, dan nilainya hanya bila tinjauan mengizinkan "Nilai".
     * @return list<array{id:int,title:string,max_grade:float,grade:?float,graded:bool,released:bool}>
     */
    public function forStudent(int $courseId, int $userId, \DateTimeImmutable $now): array
    {
        $grades = [];
        foreach ($this->db->all(
            'SELECT qg.quiz_id, qg.grade FROM quiz_grades qg JOIN quizzes z ON z.id = qg.quiz_id WHERE z.course_id = ? AND qg.user_id = ?',
            [$courseId, $userId]
        ) as $g) {
            $grades[(int) $g['quiz_id']] = (float) $g['grade'];
        }
        $out = [];
        foreach ($this->quizzes($courseId) as $q) {
            if (!$q['visible']) {
                continue;
            }
            $released = ReviewPolicy::forStudent($q, ['status' => 'graded'], $now)['marks'];
            $graded = isset($grades[$q['id']]);
            $out[] = [
                'id' => $q['id'], 'title' => $q['title'], 'max_grade' => $q['max_grade'],
                'grade' => $graded && $released ? $grades[$q['id']] : null, 'graded' => $graded, 'released' => $released,
            ];
        }
        return $out;
    }

    /** @param resource $stream tujuan tulis */
    public function export(int $courseId, string $format, $stream): int
    {
        if (!in_array($format, self::FORMATS, true)) {
            throw new \InvalidArgumentException("Format '$format' tidak didukung.");
        }
        $data = $this->forCourse($courseId);
        $header = ['Nama', 'Username'];
        foreach ($data['quizzes'] as $q) {
            $header[] = sprintf('%s (maks %s)', $q['title'], self::num($q['max_grade']));
        }
        if ($format === 'csv') {
            fwrite($stream, "\xEF\xBB\xBF");   // BOM agar Excel membaca UTF-8
            fputcsv($stream, array_map([self::class, 'cell'], $header), ',', '"', '');
            foreach ($data['rows'] as $r) {
                $line = [self::cell($r['name']), self::cell($r['username'])];
                foreach ($r['grades'] as $g) {
                    $line[] = $g === null ? '' : number_format($g, 2, '.', '');
                }
                fputcsv($stream, $line, ',', '"', '');
            }
            return count($data['rows']);
        }
        // OpenSpout XLSX hanya menulis ke file: tulis ke file sementara lalu salin.
        $tmp = tempnam(sys_get_temp_dir(), 'nilai');
        try {
            $writer = new Writer();
            $writer->openToFile($tmp);
            $writer->addRow(Row::fromValues($header, (new Style())->setFontBold()));
            foreach ($data['rows'] as $r) {
                $writer->addRow(Row::fromValues(array_merge([$r['name'], $r['username']], array_map(
                    fn ($g) => $g === null ? null : round($g, 2), array_values($r['grades'])
                ))));
            }
            $writer->close();
            $in = fopen($tmp, 'rb');
            stream_copy_to_stream($in, $stream);
            fclose($in);
        } finally {
            @unlink($tmp);
        }
        return count($data['rows']);
    }

    /** Cegah injeksi formula saat CSV dibuka di spreadsheet. */
    private static function cell(string $s): string
    {
        return preg_match('/^[=+\-@\t\r]/', $s) ? "'" . $s : $s;
    }

    private static function num(float $v): string
    {
        return rtrim(rtrim(number_format($v, 2, ',', ''), '0'), ',');
    }
}
