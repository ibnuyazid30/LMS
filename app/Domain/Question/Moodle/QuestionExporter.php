<?php
declare(strict_types=1);

namespace App\Domain\Question\Moodle;

use App\Domain\Question\CategoryRepository;
use App\Domain\Question\QuestionRepository;
use App\Domain\Question\QuestionService;
use App\Infra\Db;
use App\Infra\Storage\Storage;

/**
 * Ekspor bank soal ke Moodle XML, ditulis langsung ke stream (soal demi soal).
 * Jalur kategori ditulis lengkap dari kategori teratas kelas ($course$/top/A/B),
 * seperti Moodle, sehingga impor di tempat lain membangun ulang struktur yang sama.
 */
final class QuestionExporter
{
    public function __construct(
        private Db $db,
        private CategoryRepository $categories,
        private QuestionRepository $repo,
        private QuestionService $questions,
        private Storage $storage,
    ) {
    }

    /**
     * @param resource $stream
     * @param list<int>|null $questionIds hanya soal ini (yang berada di kategori yang diekspor)
     * @return int jumlah soal yang ditulis
     */
    public function export(int $courseId, int $categoryId, bool $withSub, $stream, ?array $questionIds = null): int
    {
        if ($this->categories->findInCourse($courseId, $categoryId) === null) {
            throw new \DomainException('Kategori tidak ditemukan.');
        }
        $wanted = $withSub ? array_flip($this->categories->descendantIds($categoryId)) : [$categoryId => true];
        $only = $questionIds === null ? null : array_flip(array_map('intval', $questionIds));
        $writer = new MoodleXmlWriter($stream);
        $count = 0;
        foreach ($this->paths($courseId) as $cat) {
            if (!isset($wanted[$cat['id']])) {
                continue;
            }
            $ids = $this->repo->idsInCategories([$cat['id']]);
            if ($only !== null) {
                $ids = array_values(array_filter($ids, fn ($id) => isset($only[$id])));
                if ($ids === []) {
                    continue;
                }
            }
            $writer->category($cat['path'], $cat['info'], $cat['info_format'], $cat['idnumber']);
            foreach ($ids as $id) {
                $writer->question($this->withContent($this->questions->load($id)));
                $count++;
            }
        }
        $writer->finish();
        return $count;
    }

    /** @return list<array{id:int,path:list<string>,info:string,info_format:string,idnumber:string}> urutan pre-order */
    private function paths(int $courseId): array
    {
        $byId = [];
        $out = [];
        foreach ($this->categories->tree($courseId) as $c) {
            $id = (int) $c['id'];
            $parent = $c['parent_id'] === null ? null : (int) $c['parent_id'];
            // Kategori teratas kelas = "top"; jalurnya kosong.
            $path = $parent === null ? [] : [...$byId[$parent], $c['name']];
            $byId[$id] = $path;
            $out[] = ['id' => $id, 'path' => $path, 'info' => (string) $c['info'], 'info_format' => (string) ($c['info_format'] ?? 'html'),
                'idnumber' => (string) ($c['idnumber'] ?? '')];
        }
        return $out;
    }

    private function withContent(array $q): array
    {
        $q['files'] = array_map(function (array $f) {
            $key = (string) $this->db->value('SELECT storage_key FROM files WHERE id = ?', [$f['file_id']]);
            return ['area' => $f['area'], 'name' => $f['name'], 'content' => $this->storage->read($key)];
        }, $q['files']);
        return $q;
    }
}
