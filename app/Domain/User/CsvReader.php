<?php
declare(strict_types=1);

namespace App\Domain\User;

/**
 * Pembaca CSV yang toleran terhadap file dari Excel:
 * BOM UTF-8, pemisah ";" (Excel lokal Indonesia) atau ",", encoding Windows-1252,
 * baris kosong, dan spasi di sekitar nilai.
 */
final class CsvReader
{
    public const MAX_BYTES = 20 * 1024 * 1024;

    /** @return \Generator<int,array<string,string>> nomor baris asli => kolom (header lowercase) */
    public function rows(string $path): \Generator
    {
        $content = @file_get_contents($path, false, null, 0, self::MAX_BYTES + 1);
        if ($content === false) {
            throw new \RuntimeException('File CSV tidak dapat dibaca.');
        }
        if (strlen($content) > self::MAX_BYTES) {
            throw new \DomainException('File CSV terlalu besar (maksimal 20 MB).');
        }
        if (str_starts_with($content, "\xEF\xBB\xBF")) {
            $content = substr($content, 3);
        }
        if (!mb_check_encoding($content, 'UTF-8')) {
            $content = mb_convert_encoding($content, 'UTF-8', 'Windows-1252');
        }
        $firstLine = strtok($content, "\r\n") ?: '';
        $delimiter = $this->detectDelimiter($firstLine);

        $stream = fopen('php://temp', 'w+b');
        fwrite($stream, $content);
        unset($content);
        rewind($stream);

        $header = null;
        $line = 0;
        while (($cells = fgetcsv($stream, 0, $delimiter, '"', '')) !== false) {
            // fgetcsv tidak memberi nomor baris; hitung baris fisik termasuk newline di dalam quote.
            $line++;
            $physical = $line;
            foreach ($cells as $c) {
                $line += substr_count((string) $c, "\n");
            }
            if ($cells === [null] || (count($cells) === 1 && trim((string) $cells[0]) === '')) {
                continue;
            }
            $cells = array_map(static fn ($c) => trim((string) $c), $cells);
            if ($header === null) {
                $header = array_map(static fn ($h) => mb_strtolower($h), $cells);
                continue;
            }
            $row = [];
            foreach ($header as $i => $name) {
                if ($name !== '') {
                    $row[$name] = $cells[$i] ?? '';
                }
            }
            yield $physical => $row;
        }
        fclose($stream);
    }

    /** @return list<string> header ternormalisasi */
    public function header(string $path): array
    {
        foreach ($this->rowsWithHeader($path) as $h) {
            return $h;
        }
        return [];
    }

    /** @return \Generator<int,list<string>> */
    private function rowsWithHeader(string $path): \Generator
    {
        $content = (string) @file_get_contents($path, false, null, 0, 65536);
        if (str_starts_with($content, "\xEF\xBB\xBF")) {
            $content = substr($content, 3);
        }
        if (!mb_check_encoding($content, 'UTF-8')) {
            $content = mb_convert_encoding($content, 'UTF-8', 'Windows-1252');
        }
        $first = strtok($content, "\r\n") ?: '';
        yield array_map(static fn ($h) => mb_strtolower(trim($h)), str_getcsv($first, $this->detectDelimiter($first), '"', ''));
    }

    private function detectDelimiter(string $line): string
    {
        $counts = [';' => substr_count($line, ';'), ',' => substr_count($line, ','), "\t" => substr_count($line, "\t")];
        arsort($counts);
        $best = array_key_first($counts);
        return $counts[$best] > 0 ? $best : ',';
    }
}
