<?php
declare(strict_types=1);

namespace Tests\Integration\Question;

use App\Domain\Job\JobRepository;
use App\Domain\Question\CategoryRepository;
use App\Domain\Question\Moodle\QuestionExporter;
use App\Domain\Question\Moodle\QuestionImporter;
use App\Domain\Question\QuestionService;
use App\Infra\Queue;
use App\Worker\Worker;
use Tests\Support\HttpTestCase;

final class ImportExportTest extends HttpTestCase
{
    private QuestionImporter $importer;
    private QuestionExporter $exporter;
    private QuestionService $service;
    private CategoryRepository $categories;
    private int $course;
    private int $top;
    private array $teacher;

    protected function setUp(): void
    {
        parent::setUp();
        $c = $this->app->getContainer();
        $this->importer = $c->get(QuestionImporter::class);
        $this->exporter = $c->get(QuestionExporter::class);
        $this->service = $c->get(QuestionService::class);
        $this->categories = $c->get(CategoryRepository::class);
        $this->teacher = $this->createUser('teacher');
        [$this->course, $this->top] = $this->newCourse('MTK-X1');
    }

    /** @return array{0:int,1:int} [course id, top category id] */
    private function newCourse(string $code): array
    {
        $course = $this->db->insert('courses', ['code' => $code, 'name' => "Kelas $code"]);
        return [$course, $this->categories->ensureDefault($course)];
    }

    private static function fixture(string $name): string
    {
        return dirname(__DIR__, 2) . '/fixtures/moodle/' . $name;
    }

    private function import(string $fixture, ?int $course = null, ?int $category = null): array
    {
        return $this->importer->import(self::fixture($fixture), $course ?? $this->course, $category ?? $this->top, (int) $this->teacher['id']);
    }

    /** @return list<string> jalur kategori di bawah kategori teratas, mis. "Default for MTK-X1/Aljabar" */
    private function paths(int $course): array
    {
        return array_values(array_map(fn ($c) => $c['path'], array_filter($this->categoryRows($course), fn ($c) => $c['path'] !== '')));
    }

    /** @return list<array{id:int,path:string}> */
    private function categoryRows(int $course): array
    {
        $rows = $this->db->all(
            "WITH RECURSIVE t AS (
                SELECT id, ''::text AS path FROM question_categories WHERE course_id = ? AND parent_id IS NULL
                UNION ALL
                SELECT c.id, CASE WHEN t.path = '' THEN c.name ELSE t.path || '/' || c.name END
                FROM question_categories c JOIN t ON c.parent_id = t.id)
             SELECT id, path FROM t ORDER BY path",
            [$course]
        );
        return array_map(fn ($r) => ['id' => (int) $r['id'], 'path' => $r['path']], $rows);
    }

    /** Data kanonik semua soal kelas, dikelompokkan per jalur kategori, tanpa id dan dengan hash isi file. */
    private function canonical(int $course): array
    {
        $out = [];
        foreach ($this->categoryRows($course) as $cat) {
            $ids = array_map('intval', array_column($this->db->all('SELECT id FROM questions WHERE category_id = ? ORDER BY id', [$cat['id']]), 'id'));
            foreach ($ids as $id) {
                $q = $this->service->load($id);
                unset($q['id'], $q['version_id'], $q['version'], $q['category_id']);
                $q['files'] = array_map(function ($f) {
                    $key = $this->db->value('SELECT storage_key FROM files WHERE id = ?', [$f['file_id']]);
                    return [$f['area'], $f['name'], hash('sha256', $this->storage->read($key))];
                }, $q['files']);
                usort($q['files'], fn ($a, $b) => [$a[0], $a[1]] <=> [$b[0], $b[1]]);
                $out[$cat['path']][] = self::ksortDeep($q);
            }
        }
        return $out;
    }

    private static function ksortDeep(array $a): array
    {
        foreach ($a as $k => $v) {
            if (is_array($v)) {
                $a[$k] = self::ksortDeep($v);
            }
        }
        if (!array_is_list($a)) {
            ksort($a);
        }
        return $a;
    }

    public function test_moodle4_export_report(): void
    {
        $report = $this->import('moodle4-export.xml');
        self::assertSame(9, $report['total']);
        self::assertSame(8, $report['imported']);
        self::assertSame(1, $report['skipped']);
        self::assertSame(3, $report['categories']);
        $skipped = array_values(array_filter($report['items'], fn ($i) => $i['status'] === 'skipped'));
        self::assertCount(1, $skipped);
        self::assertSame('calculatedsimple', $skipped[0]['qtype']);
        self::assertStringContainsString('belum didukung', $skipped[0]['reason']);
        self::assertSame(range(1, 9), array_column($report['items'], 'no'));
        self::assertSame(8, (int) $this->db->value('SELECT count(*) FROM questions'));
    }

    public function test_nested_categories_are_created_under_target(): void
    {
        $this->import('moodle4-export.xml');
        self::assertSame(['Default for MTK-X1', 'Default for MTK-X1/Aljabar', 'Default for MTK-X1/Aljabar/Persamaan'], $this->paths($this->course));
        $byPath = array_column($this->categoryRows($this->course), 'id', 'path');
        $count = fn (string $p) => (int) $this->db->value('SELECT count(*) FROM questions WHERE category_id = ?', [$byPath[$p]]);
        self::assertSame(3, $count('Default for MTK-X1'));
        self::assertSame(3, $count('Default for MTK-X1/Aljabar'));
        self::assertSame(2, $count('Default for MTK-X1/Aljabar/Persamaan'));
        self::assertSame('<p>Soal aljabar dasar</p>', $this->db->value('SELECT info FROM question_categories WHERE id = ?', [$byPath['Default for MTK-X1/Aljabar']]));
    }

    public function test_import_into_subcategory(): void
    {
        $target = $this->categories->create($this->course, $this->top, 'Impor');
        $this->import('moodle4-export.xml', null, $target);
        self::assertContains('Impor/Default for MTK-X1/Aljabar/Persamaan', $this->paths($this->course));
    }

    public function test_double_import_does_not_duplicate_categories(): void
    {
        $this->import('moodle4-export.xml');
        $second = $this->import('moodle4-export.xml');
        self::assertSame(0, $second['categories']);
        self::assertSame(['Default for MTK-X1', 'Default for MTK-X1/Aljabar', 'Default for MTK-X1/Aljabar/Persamaan'], $this->paths($this->course));
        self::assertSame(16, (int) $this->db->value('SELECT count(*) FROM questions'));
    }

    public function test_export_then_import_into_other_course_is_identical(): void
    {
        $this->import('moodle4-export.xml');
        $this->import('images.xml');
        $out = fopen('php://temp', 'w+b');
        $n = $this->exporter->export($this->course, $this->top, true, $out);
        self::assertSame(9, $n);
        rewind($out);
        $file = tempnam(sys_get_temp_dir(), 'exp');
        file_put_contents($file, stream_get_contents($out));

        [$course2, $top2] = $this->newCourse('MTK-X2');
        $report = $this->importer->import($file, $course2, $top2, (int) $this->teacher['id']);
        unlink($file);
        self::assertSame(9, $report['imported']);
        self::assertSame(0, $report['skipped']);
        $a = $this->canonical($this->course);
        self::assertNotEmpty(array_merge(...array_column(array_merge(...array_values($a)), 'files')), 'ada gambar yang ikut');
        self::assertSame($a, $this->canonical($course2));
    }

    public function test_export_single_category_without_sub_and_selected_ids(): void
    {
        $this->import('moodle4-export.xml');
        $byPath = array_column($this->categoryRows($this->course), 'id', 'path');
        $out = fopen('php://temp', 'w+b');
        self::assertSame(3, $this->exporter->export($this->course, $byPath['Default for MTK-X1/Aljabar'], false, $out));
        rewind($out);
        $xml = stream_get_contents($out);
        self::assertStringContainsString('$course$/top/Default for MTK-X1/Aljabar</text>', $xml);
        self::assertStringNotContainsString('Persamaan', $xml);

        $one = (int) $this->db->value('SELECT id FROM questions WHERE category_id = ? ORDER BY id LIMIT 1', [$byPath['Default for MTK-X1/Aljabar']]);
        $out = fopen('php://temp', 'w+b');
        self::assertSame(1, $this->exporter->export($this->course, $this->top, true, $out, [$one]));
    }

    public function test_export_ignores_category_of_other_course(): void
    {
        [, $foreignTop] = $this->newCourse('IPA');
        $this->expectException(\DomainException::class);
        $this->exporter->export($this->course, $foreignTop, true, fopen('php://temp', 'w+b'));
    }

    private function queueImport(string $path): int
    {
        $c = $this->app->getContainer();
        $jobId = $c->get(JobRepository::class)->create('import_questions', (int) $this->teacher['id'], ['course_id' => $this->course]);
        $c->get(Queue::class)->push('import_questions', ['job_id' => $jobId, 'path' => $path, 'course_id' => $this->course, 'category_id' => $this->top]);
        $c->get(Worker::class)->runOnce(1);
        return $jobId;
    }

    private function copyFixture(string $name): string
    {
        $tmp = tempnam(sys_get_temp_dir(), 'qimp');
        copy(self::fixture($name), $tmp);
        return $tmp;
    }

    public function test_job_stores_report_and_audit(): void
    {
        $path = $this->copyFixture('moodle4-export.xml');
        $jobId = $this->queueImport($path);
        $job = $this->app->getContainer()->get(JobRepository::class)->find($jobId);
        self::assertSame('done', $job['status']);
        self::assertSame(8, $job['report']['imported']);
        self::assertSame(9, (int) $job['progress']);
        self::assertFileDoesNotExist($path);
        $audit = $this->db->one("SELECT user_id, data FROM audit_logs WHERE action = 'import.questions' AND entity_id = ?", [$jobId]);
        self::assertSame((int) $this->teacher['id'], (int) $audit['user_id']);
        self::assertSame(8, json_decode($audit['data'], true)['imported']);
    }

    public function test_failure_midway_is_not_retried_so_questions_are_not_duplicated(): void
    {
        // Storage yang gagal menulis: soal tanpa file tetap masuk, soal bergambar memicu RuntimeException.
        $fs = $this->createMock(\League\Flysystem\FilesystemOperator::class);
        $fs->method('write')->willThrowException(new \RuntimeException('Disk penuh'));
        $this->app = \App\Kernel::create(\App\Infra\Config::load(dirname(__DIR__, 3)), [
            \App\Infra\Db::class => $this->db,
            \Redis::class => $this->redis,
            \App\Infra\Storage\Storage::class => new \App\Infra\Storage\Storage($fs, 'local'),
        ]);
        $xml = (string) file_get_contents(self::fixture('moodle4-export.xml'));
        $img = (string) file_get_contents(self::fixture('images.xml'));
        preg_match('#<question type="multichoice">.*?</question>#s', $img, $m);
        $path = tempnam(sys_get_temp_dir(), 'qimp');
        file_put_contents($path, str_replace('</quiz>', $m[0] . "\n</quiz>", $xml));

        $c = $this->app->getContainer();
        $c->get(Worker::class)->retryDelays = [0, 0];
        $jobId = $this->queueImport($path);
        for ($i = 0; $i < 2; $i++) {
            $c->get(Worker::class)->runOnce(1);
        }

        $job = $c->get(JobRepository::class)->find($jobId);
        self::assertSame('failed', $job['status']);
        self::assertStringContainsString('Disk penuh', $job['error']);
        self::assertStringContainsString('8 soal sudah tersimpan', $job['error']);
        self::assertSame(8, (int) $this->db->value('SELECT count(*) FROM questions'), 'tidak diimpor ulang');
        self::assertFileDoesNotExist($path);
    }

    public function test_broken_xml_fails_job_without_saving_questions(): void
    {
        $path = $this->copyFixture('broken.xml');
        $jobId = $this->queueImport($path);
        $job = $this->app->getContainer()->get(JobRepository::class)->find($jobId);
        self::assertSame('failed', $job['status']);
        self::assertStringContainsString('XML rusak', $job['error']);
        self::assertSame(0, (int) $this->db->value('SELECT count(*) FROM questions'));
        self::assertFileDoesNotExist($path);
    }
}
