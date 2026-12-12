<?php
declare(strict_types=1);

namespace App\Domain\Question\Moodle;

use App\Domain\Question\CategoryRepository;
use App\Domain\Question\HtmlSanitizer;
use App\Domain\Question\QuestionService;
use App\Domain\Question\TextFormatter;
use App\Infra\Db;

/**
 * Impor Moodle XML ke bank soal satu kelas.
 *
 * File divalidasi utuh dulu (XML rusak/DOCTYPE → DomainException, tidak ada yang tersimpan),
 * lalu dibaca streaming soal demi soal. Kategori dari XML dibuat di bawah kategori tujuan;
 * kategori yang sudah ada (nama sama, induk sama) dipakai ulang sehingga impor ulang tidak
 * menggandakan kategori.
 */
final class QuestionImporter
{
    public function __construct(
        private Db $db,
        private MoodleXmlReader $reader,
        private CategoryRepository $categories,
        private QuestionService $questions,
        private HtmlSanitizer $sanitizer,
    ) {
    }

    /**
     * @param callable(int):void|null $progress dipanggil dengan jumlah soal yang sudah diproses
     * @return array{total:int,imported:int,skipped:int,categories:int,items:list<array{no:int,name:string,qtype:string,status:string,reason:string}>}
     */
    public function import(string $path, int $courseId, int $categoryId, int $userId, ?callable $progress = null): array
    {
        if ($this->categories->findInCourse($courseId, $categoryId) === null) {
            throw new \DomainException('Kategori tujuan tidak ditemukan.');
        }
        $this->reader->validate($path);
        $countCategories = fn () => (int) $this->db->value('SELECT count(*) FROM question_categories WHERE course_id = ?', [$courseId]);
        $before = $countCategories();
        $report = ['total' => 0, 'imported' => 0, 'skipped' => 0, 'categories' => 0, 'items' => []];
        $current = $categoryId;
        foreach ($this->reader->read($path) as $item) {
            if ($item['kind'] === 'category') {
                $current = $this->category($courseId, $categoryId, $item);
                continue;
            }
            $report['total']++;
            if ($item['kind'] === 'skipped') {
                $report['skipped']++;
                $report['items'][] = ['no' => $item['index'], 'name' => $item['name'], 'qtype' => $item['qtype'],
                    'status' => 'skipped', 'reason' => $item['reason']];
            } else {
                $q = $item['question'];
                try {
                    $this->questions->create($current, $q, $userId);
                    $report['imported']++;
                    $report['items'][] = ['no' => $item['index'], 'name' => $q['name'], 'qtype' => $q['qtype'], 'status' => 'imported', 'reason' => ''];
                } catch (\DomainException | \JsonException $e) {
                    $report['skipped']++;
                    $report['items'][] = ['no' => $item['index'], 'name' => $q['name'], 'qtype' => $q['qtype'],
                        'status' => 'skipped', 'reason' => $e->getMessage()];
                }
            }
            if ($progress !== null) {
                $progress($report['total']);
            }
        }
        $report['categories'] = $countCategories() - $before;
        return $report;
    }

    /** @param array{path:list<string>,info:string,infoformat:string,idnumber:string} $item */
    private function category(int $courseId, int $root, array $item): int
    {
        if ($item['path'] === []) {
            return $root;
        }
        $id = $this->categories->findOrCreatePath($courseId, $root, $item['path']);
        // Keterangan kategori hanya diisi bila masih kosong (tidak menimpa milik guru).
        if ($item['info'] !== '' || $item['idnumber'] !== '') {
            $info = $item['infoformat'] === 'html' || TextFormatter::looksLikeHtml($item['info'])
                ? $this->sanitizer->clean($item['info']) : $item['info'];
            $this->db->exec(
                "UPDATE question_categories SET
                    info = CASE WHEN info = '' THEN ? ELSE info END,
                    info_format = CASE WHEN info = '' THEN ? ELSE info_format END,
                    idnumber = CASE WHEN idnumber = '' THEN ? ELSE idnumber END
                 WHERE id = ?",
                [$info, $item['infoformat'], mb_substr($item['idnumber'], 0, 100), $id]
            );
        }
        return $id;
    }
}
