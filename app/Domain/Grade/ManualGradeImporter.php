<?php
declare(strict_types=1);

namespace App\Domain\Grade;

use App\Domain\User\CsvReader;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Common\Entity\Style\Style;
use OpenSpout\Reader\XLSX\Reader;
use OpenSpout\Writer\XLSX\Writer;

/**
 * Impor nilai ke satu kolom manual dari CSV/XLSX (kolom `username` dan `nilai`), semua atau tidak sama sekali,
 * dan templat berisi daftar siswa kelas beserta nilai saat ini.
 */
final class ManualGradeImporter
{
    public const MAX_ROWS = 5000;
    public const MAX_BYTES = 20 * 1024 * 1024;
    public const FORMATS = ['csv', 'xlsx'];

    public function __construct(private ManualGrades $manual, private CsvReader $csv)
    {
    }

    /**
     * @param array{id:int,course_id:int,title:string,max_grade:float} $item
     * @return array{saved:int, errors:list<string>}
     */
    public function import(array $item, string $path, string $clientName, int $by): array
    {
        $ext = strtolower(pathinfo($clientName, PATHINFO_EXTENSION));
        if (!in_array($ext, self::FORMATS, true)) {
            return ['saved' => 0, 'errors' => ['Format file harus .csv atau .xlsx.']];
        }
        if ((int) @filesize($path) > self::MAX_BYTES) {
            return ['saved' => 0, 'errors' => ['File terlalu besar (maksimal 20 MB).']];
        }
        try {
            $rows = $ext === 'csv' ? iterator_to_array($this->csv->rows($path), true) : $this->xlsxRows($path);
        } catch (\DomainException $e) {
            return ['saved' => 0, 'errors' => [$e->getMessage()]];
        } catch (\Throwable) {
            return ['saved' => 0, 'errors' => ['File tidak bisa dibaca. Pastikan formatnya .csv atau .xlsx yang benar.']];
        }
        if ($rows === []) {
            return ['saved' => 0, 'errors' => ['File tidak berisi baris nilai.']];
        }
        $first = reset($rows);
        if (!array_key_exists('username', $first) || !array_key_exists('nilai', $first)) {
            return ['saved' => 0, 'errors' => ['File harus punya kolom "username" dan "nilai" di baris pertama.']];
        }
        if (count($rows) > self::MAX_ROWS) {
            return ['saved' => 0, 'errors' => ['File berisi lebih dari 5.000 baris.']];
        }

        $students = [];
        foreach ($this->manual->students($item['course_id']) as $s) {
            $students[mb_strtolower($s['username'])] = $s['id'];
        }
        $max = Number::short($item['max_grade']);
        $errors = [];
        $grades = [];
        $seen = [];
        foreach ($rows as $line => $row) {
            $username = trim((string) $row['username']);
            $value = $row['nilai'];
            if ($username === '' && ($value === '' || $value === null)) {
                continue;
            }
            $key = mb_strtolower($username);
            if (!isset($students[$key])) {
                $errors[] = "Baris $line: \"$username\" bukan siswa kelas ini.";
                continue;
            }
            if (isset($seen[$key])) {
                $errors[] = "Baris $line: \"$username\" sudah muncul di baris {$seen[$key]}.";
                continue;
            }
            $seen[$key] = $line;
            try {
                $g = is_int($value) || is_float($value) ? (float) $value : Number::parse((string) $value);
            } catch (\DomainException) {
                $errors[] = "Baris $line: nilai \"$value\" bukan angka.";
                continue;
            }
            if ($g === null) {
                continue; // sel kosong = nilai tidak diubah
            }
            if ($g < 0 || $g > $item['max_grade']) {
                $errors[] = "Baris $line: nilai " . Number::short($g) . " di luar 0–$max.";
                continue;
            }
            $grades[$students[$key]] = $g;
        }
        if ($errors !== []) {
            return ['saved' => 0, 'errors' => $errors];
        }
        return ['saved' => $this->manual->save($item, $grades, $by), 'errors' => []];
    }

    /**
     * @param array{id:int,course_id:int,title:string,max_grade:float} $item
     * @param resource $stream
     */
    public function template(array $item, string $format, $stream): void
    {
        if (!in_array($format, self::FORMATS, true)) {
            throw new \InvalidArgumentException("Format '$format' tidak didukung.");
        }
        $grades = $this->manual->grades($item['id']);
        $rows = [];
        foreach ($this->manual->students($item['course_id']) as $s) {
            $rows[] = [$s['username'], $s['name'], $grades[$s['id']] ?? null];
        }
        if ($format === 'csv') {
            fwrite($stream, "\xEF\xBB\xBF");
            fputcsv($stream, ['username', 'nama', 'nilai'], ',', '"', '');
            foreach ($rows as [$u, $n, $g]) {
                fputcsv($stream, [self::cell($u), self::cell($n), $g === null ? '' : number_format($g, 2, '.', '')], ',', '"', '');
            }
            return;
        }
        $tmp = tempnam(sys_get_temp_dir(), 'templat');
        try {
            $w = new Writer();
            $w->openToFile($tmp);
            $w->addRow(Row::fromValues(['username', 'nama', 'nilai'], (new Style())->setFontBold()));
            foreach ($rows as $r) {
                $w->addRow(Row::fromValues($r));
            }
            $w->close();
            $in = fopen($tmp, 'rb');
            stream_copy_to_stream($in, $stream);
            fclose($in);
        } finally {
            @unlink($tmp);
        }
    }

    /** @return array<int,array<string,mixed>> nomor baris => kolom (header lowercase) */
    private function xlsxRows(string $path): array
    {
        $reader = new Reader();
        $reader->open($path);
        $out = [];
        try {
            foreach ($reader->getSheetIterator() as $sheet) {
                $header = null;
                $n = 0;
                foreach ($sheet->getRowIterator() as $row) {
                    $n++;
                    $cells = $row->toArray();
                    if (array_filter($cells, static fn ($c) => $c !== null && trim((string) (is_scalar($c) ? $c : 'x')) !== '') === []) {
                        continue;
                    }
                    if ($header === null) {
                        $header = array_map(static fn ($h) => mb_strtolower(trim(is_scalar($h) ? (string) $h : '')), $cells);
                        continue;
                    }
                    $r = [];
                    foreach ($header as $i => $name) {
                        if ($name !== '') {
                            $c = $cells[$i] ?? '';
                            $r[$name] = is_int($c) || is_float($c) ? $c : (is_scalar($c) ? trim((string) $c) : 'x');
                        }
                    }
                    $out[$n] = $r;
                    if (count($out) > self::MAX_ROWS) {
                        break;
                    }
                }
                break; // hanya sheet pertama
            }
        } finally {
            $reader->close();
        }
        return $out;
    }

    /** Cegah injeksi formula saat CSV dibuka di spreadsheet. */
    private static function cell(string $s): string
    {
        return preg_match('/^[=+\-@\t\r]/', $s) ? "'" . $s : $s;
    }
}
