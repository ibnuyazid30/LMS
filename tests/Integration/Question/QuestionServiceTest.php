<?php
declare(strict_types=1);

namespace Tests\Integration\Question;

use App\Domain\Question\CategoryRepository;
use App\Domain\Question\HtmlSanitizer;
use App\Domain\Question\QuestionRepository;
use App\Domain\Question\QuestionService;
use App\Domain\Question\QuestionTypes;
use App\Infra\Config;
use App\Infra\Storage\Storage;
use App\Infra\Storage\StorageFactory;
use Tests\Support\DbTestCase;

final class QuestionServiceTest extends DbTestCase
{
    private const PNG = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==';

    private QuestionService $service;
    private QuestionRepository $repo;
    private CategoryRepository $categories;
    private Storage $storage;
    private string $root;
    private int $course;
    private int $top;
    private int $user;

    protected function setUp(): void
    {
        parent::setUp();
        $this->root = sys_get_temp_dir() . '/lms-qs-' . bin2hex(random_bytes(4));
        $this->storage = StorageFactory::create(Config::fromArray(['STORAGE_DRIVER' => 'local', 'STORAGE_PATH' => $this->root]));
        $this->categories = new CategoryRepository($this->db);
        $this->repo = new QuestionRepository($this->db);
        $this->service = new QuestionService($this->db, $this->storage, new HtmlSanitizer(sys_get_temp_dir() . '/lms-purifier-test'), $this->repo);
        $this->course = $this->db->insert('courses', ['code' => 'MTK', 'name' => 'Matematika']);
        $this->top = $this->categories->ensureDefault($this->course);
        $this->user = $this->db->insert('users', ['username' => 'guru.qs', 'name' => 'Guru', 'role' => 'teacher', 'password_hash' => 'x']);
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->root));
        parent::tearDown();
    }

    private function question(string $text = '<p>Berapa 2 + 2?</p>', array $files = []): array
    {
        $q = QuestionTypes::get('multichoice')->defaults();
        $q['name'] = 'Penjumlahan';
        $q['questiontext'] = $text;
        $q['data']['answers'] = [
            ['text' => '4', 'format' => 'html', 'fraction' => 1.0, 'feedback' => ['text' => '', 'format' => 'html']],
            ['text' => '5', 'format' => 'html', 'fraction' => 0.0, 'feedback' => ['text' => '<b>Salah</b>', 'format' => 'html']],
        ];
        $q['files'] = $files;
        return $q;
    }

    private function png(string $name = 'gambar.png', string $area = 'questiontext'): array
    {
        return ['area' => $area, 'name' => $name, 'content' => base64_decode(self::PNG)];
    }

    public function test_create_stores_version_one(): void
    {
        $id = $this->service->create($this->top, $this->question(), $this->user);
        $q = $this->service->load($id);
        self::assertSame(1, $q['version']);
        self::assertSame($this->top, $q['category_id']);
        self::assertSame('Penjumlahan', $q['name']);
        self::assertSame(1.0, $q['data']['answers'][0]['fraction']);
        self::assertSame($q['version_id'], (int) $this->db->value('SELECT current_version_id FROM questions WHERE id = ?', [$id]));
    }

    public function test_update_creates_new_version_and_keeps_old(): void
    {
        $id = $this->service->create($this->top, $this->question(), $this->user);
        $v1 = $this->service->load($id)['version_id'];
        $q = $this->question('<p>Berapa 3 + 3?</p>');
        $this->service->update($id, $q, $this->user);
        $now = $this->service->load($id);
        self::assertSame(2, $now['version']);
        self::assertSame('<p>Berapa 3 + 3?</p>', $now['questiontext']);
        self::assertSame('<p>Berapa 2 + 2?</p>', $this->service->load($id, $v1)['questiontext']);
        self::assertSame(2, (int) $this->db->value('SELECT count(*) FROM question_versions WHERE question_id = ?', [$id]));
    }

    public function test_html_text_is_sanitized(): void
    {
        $q = $this->question('<p onclick="x()">Soal</p><script>alert(1)</script>');
        $q['generalfeedback'] = '<a href="javascript:alert(1)">klik</a>';
        $id = $this->service->create($this->top, $q, $this->user);
        $loaded = $this->service->load($id);
        self::assertSame('<p>Soal</p>', $loaded['questiontext']);
        self::assertStringNotContainsString('javascript', $loaded['generalfeedback']);
        self::assertSame('<b>Salah</b>', $loaded['data']['answers'][1]['feedback']['text']);
    }

    public function test_plain_text_is_not_sanitized_but_auto_format_with_tags_is(): void
    {
        $q = $this->question();
        $q['data']['answers'][0] = ['text' => 'a < b & c', 'format' => 'plain_text', 'fraction' => 1.0, 'feedback' => ['text' => '', 'format' => 'html']];
        $q['data']['answers'][1]['text'] = '<b onmouseover="x()">5</b>';
        $q['data']['answers'][1]['format'] = 'moodle_auto_format';
        $loaded = $this->service->load($this->service->create($this->top, $q, $this->user));
        self::assertSame('a < b & c', $loaded['data']['answers'][0]['text']);
        self::assertSame('<b>5</b>', $loaded['data']['answers'][1]['text']);
    }

    public function test_files_are_stored_and_listed_without_content(): void
    {
        $q = $this->question('<p><img src="@@PLUGINFILE@@/gambar.png" alt="g"></p>', [$this->png()]);
        $id = $this->service->create($this->top, $q, $this->user);
        $loaded = $this->service->load($id);
        self::assertSame('<p><img src="@@PLUGINFILE@@/gambar.png" alt="g"></p>', $loaded['questiontext']);
        self::assertCount(1, $loaded['files']);
        self::assertSame(['area' => 'questiontext', 'name' => 'gambar.png'], array_intersect_key($loaded['files'][0], ['area' => 1, 'name' => 1]));
        self::assertArrayNotHasKey('content', $loaded['files'][0]);
        $file = $this->repo->fileFor($loaded['version_id'], 'questiontext', 'gambar.png');
        self::assertSame('image/png', $file['mime']);
        self::assertSame(base64_decode(self::PNG), $this->storage->read($file['storage_key']));
        self::assertNull($this->repo->fileFor($loaded['version_id'], 'questiontext', 'lain.png'));
    }

    public function test_update_keeps_listed_files_only(): void
    {
        $q = $this->question('<p>x</p>', [$this->png('a.png'), $this->png('b.png', 'generalfeedback')]);
        $id = $this->service->create($this->top, $q, $this->user);
        $this->service->update($id, $this->question('<p>y</p>'), $this->user, [['area' => 'questiontext', 'name' => 'a.png']]);
        $loaded = $this->service->load($id);
        self::assertSame([['questiontext', 'a.png']], array_map(fn ($f) => [$f['area'], $f['name']], $loaded['files']));
        self::assertNotNull($this->repo->fileFor($loaded['version_id'], 'questiontext', 'a.png'));
        // Versi lama tetap punya kedua file.
        self::assertSame(2, (int) $this->db->value('SELECT count(*) FROM question_files qf JOIN question_versions v ON v.id = qf.question_version_id WHERE v.question_id = ? AND v.version = 1', [$id]));
    }

    public function test_update_new_file_replaces_kept_file_with_same_name(): void
    {
        $id = $this->service->create($this->top, $this->question('<p>x</p>', [$this->png('a.png')]), $this->user);
        $gif = 'GIF89a' . "\x01\x00\x01\x00\x00\x00\x00;";
        $this->service->update($id, $this->question('<p>x</p>', [['area' => 'questiontext', 'name' => 'a.png', 'content' => $gif]]), $this->user, [['area' => 'questiontext', 'name' => 'a.png']]);
        $loaded = $this->service->load($id);
        $file = $this->repo->fileFor($loaded['version_id'], 'questiontext', 'a.png');
        self::assertSame($gif, $this->storage->read($file['storage_key']));
    }

    public function test_delete_removes_unreferenced_storage_files(): void
    {
        $id = $this->service->create($this->top, $this->question('<p>x</p>', [$this->png('a.png')]), $this->user);
        $this->service->update($id, $this->question('<p>y</p>'), $this->user, [['area' => 'questiontext', 'name' => 'a.png']]);
        $other = $this->service->create($this->top, $this->question('<p>z</p>', [$this->png('c.png')]), $this->user);
        $keyA = $this->repo->fileFor($this->service->load($id)['version_id'], 'questiontext', 'a.png')['storage_key'];
        $keyC = $this->repo->fileFor($this->service->load($other)['version_id'], 'questiontext', 'c.png')['storage_key'];

        $this->service->delete($this->course, [$id]);

        self::assertNull($this->db->one('SELECT id FROM questions WHERE id = ?', [$id]));
        self::assertFalse($this->storage->exists($keyA));
        self::assertSame(0, (int) $this->db->value('SELECT count(*) FROM files WHERE storage_key = ?', [$keyA]));
        self::assertTrue($this->storage->exists($keyC));
    }

    public function test_delete_ignores_questions_of_other_course(): void
    {
        $otherCourse = $this->db->insert('courses', ['code' => 'IPA', 'name' => 'IPA']);
        $id = $this->service->create($this->top, $this->question(), $this->user);
        $this->service->delete($otherCourse, [$id]);
        self::assertNotNull($this->db->one('SELECT id FROM questions WHERE id = ?', [$id]));
    }

    public function test_delete_for_course_removes_all_files(): void
    {
        $sub = $this->categories->create($this->course, $this->top, 'Sub');
        $this->service->create($sub, $this->question('<p>x</p>', [$this->png('a.png')]), $this->user);
        $this->service->deleteForCourse($this->course);
        self::assertSame(0, (int) $this->db->value('SELECT count(*) FROM questions'));
        self::assertSame(0, (int) $this->db->value('SELECT count(*) FROM files'));
        self::assertSame([], glob($this->root . '/files/*/*/*') ?: []);
    }

    public function test_move_within_course(): void
    {
        $sub = $this->categories->create($this->course, $this->top, 'Sub');
        $id = $this->service->create($this->top, $this->question(), $this->user);
        $this->service->move($this->course, [$id], $sub);
        self::assertSame($sub, $this->service->load($id)['category_id']);
    }

    public function test_move_to_category_of_other_course_is_rejected(): void
    {
        $otherCourse = $this->db->insert('courses', ['code' => 'IPA', 'name' => 'IPA']);
        $foreign = $this->categories->ensureDefault($otherCourse);
        $id = $this->service->create($this->top, $this->question(), $this->user);
        $this->expectException(\DomainException::class);
        $this->service->move($this->course, [$id], $foreign);
    }

    public function test_repository_paginates_with_subcategories_and_search(): void
    {
        $sub = $this->categories->create($this->course, $this->top, 'Sub');
        $a = $this->service->create($this->top, $this->question(), $this->user);
        $q = $this->question('<p>Ibukota Indonesia?</p>');
        $q['name'] = 'Geografi';
        $b = $this->service->create($sub, $q, $this->user);

        $only = $this->repo->paginate($this->course, ['category_id' => $this->top, 'sub' => false, 'q' => ''], 1);
        self::assertSame([$a], array_map(fn ($r) => (int) $r['id'], $only['items']));
        $all = $this->repo->paginate($this->course, ['category_id' => $this->top, 'sub' => true, 'q' => ''], 1);
        self::assertSame(2, $all['total']);
        $found = $this->repo->paginate($this->course, ['category_id' => $this->top, 'sub' => true, 'q' => 'ibukota'], 1);
        self::assertSame([$b], array_map(fn ($r) => (int) $r['id'], $found['items']));
        self::assertSame('multichoice', $found['items'][0]['qtype']);
        self::assertNotNull($this->repo->findInCourse($this->course, $b));
        $otherCourse = $this->db->insert('courses', ['code' => 'IPA', 'name' => 'IPA']);
        self::assertNull($this->repo->findInCourse($otherCourse, $b));
    }
}
