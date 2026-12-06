<?php
declare(strict_types=1);

namespace Tests\Integration\Question;

use App\Domain\Question\CategoryRepository;
use App\Domain\Question\Moodle\MoodleXmlReader;
use App\Domain\Question\QuestionService;
use App\Worker\Worker;
use Tests\Support\HttpTestCase;

final class QuestionBankHttpTest extends HttpTestCase
{
    private int $course;
    private int $top;
    private array $teacher;
    private array $student;

    protected function setUp(): void
    {
        parent::setUp();
        $this->course = $this->db->insert('courses', ['code' => 'MTK', 'name' => 'Matematika']);
        $this->teacher = $this->createUser('teacher');
        $this->student = $this->createUser('student');
        $this->db->exec("INSERT INTO course_members (course_id, user_id, role) VALUES (?, ?, 'teacher'), (?, ?, 'student')",
            [$this->course, $this->teacher['id'], $this->course, $this->student['id']]);
        $this->top = $this->app->getContainer()->get(CategoryRepository::class)->ensureDefault($this->course);
        $this->actingAs($this->teacher);
    }

    private function base(): string
    {
        return "/kelas/{$this->course}/bank-soal";
    }

    private function lastQuestionId(): int
    {
        return (int) $this->db->value('SELECT max(id) FROM questions');
    }

    /** @return array<string,array{0:string,1:array<string,mixed>,2:list<string>}> tipe, input form, teks yang wajib tampil di pratinjau */
    public static function types(): array
    {
        return [
            'pilihan ganda' => ['multichoice', [
                'questiontext' => 'Berapa 2 + 2?', 'single' => '1',
                'answer' => [['text' => 'Empat', 'fraction' => '100', 'feedback' => ''], ['text' => 'Lima', 'fraction' => '0', 'feedback' => 'Coba hitung lagi']],
            ], ['Berapa 2 + 2?', 'Empat', '100%', 'Coba hitung lagi']],
            'benar salah' => ['truefalse', ['questiontext' => 'Bumi itu datar.', 'correct' => 'false'], ['Bumi itu datar.', 'Kunci: Salah']],
            'isian singkat' => ['shortanswer', [
                'questiontext' => 'Ibukota Indonesia?', 'answer' => [['text' => 'Jakarta', 'fraction' => '100', 'feedback' => '']],
            ], ['Ibukota Indonesia?', 'Jakarta']],
            'numerik' => ['numerical', [
                'questiontext' => 'Nilai pi (2 desimal)?', 'answer' => [['text' => '3,14', 'tolerance' => '0,01', 'fraction' => '100', 'feedback' => '']],
                'unit' => [['unit' => 'cm', 'multiplier' => '1']],
            ], ['Nilai pi', '3.14', '± 0.01', 'cm']],
            'menjodohkan' => ['matching', [
                'questiontext' => 'Jodohkan hewan dan suaranya.',
                'sub' => [['text' => 'Kucing', 'answer' => 'Mengeong'], ['text' => 'Anjing', 'answer' => 'Menggonggong'], ['text' => '', 'answer' => 'Berkokok']],
            ], ['Kucing', 'Mengeong', 'Berkokok']],
            'esai' => ['essay', ['questiontext' => 'Jelaskan fotosintesis.', 'graderinfo' => 'Kunci: klorofil dan cahaya', 'responseformat' => 'editor', 'responsefieldlines' => '10'],
                ['Jelaskan fotosintesis.', 'Kunci: klorofil dan cahaya']],
            'deskripsi' => ['description', ['questiontext' => 'Bacalah teks berikut.'], ['Bacalah teks berikut.']],
            'cloze' => ['cloze', ['questiontext' => 'Ibukota Jawa Barat adalah {1:SHORTANSWER:=Bandung~%50%Bandoeng}.'], ['Ibukota Jawa Barat adalah', 'Bandung', 'Bandoeng', '50%']],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('types')]
    public function test_teacher_creates_each_type_and_previews_it(string $type, array $form, array $expect): void
    {
        $r = $this->get($this->base() . "/soal/baru?tipe=$type&kategori={$this->top}");
        self::assertSame(200, $r->getStatusCode());
        $r = $this->post($this->base() . "/soal/baru?tipe=$type&kategori={$this->top}", ['name' => "Soal $type", 'category_id' => $this->top] + $form);
        self::assertSame(302, $r->getStatusCode(), $this->body($r));
        $id = $this->lastQuestionId();
        self::assertSame($type, $this->db->value('SELECT qtype FROM question_versions WHERE question_id = ?', [$id]));
        $html = $this->body($this->get($this->base() . "/soal/$id"));
        foreach ($expect as $text) {
            self::assertStringContainsString($text, $html);
        }
        self::assertStringContainsString("Soal $type", $this->body($this->get($this->base())));
    }

    public function test_invalid_form_returns_422_with_messages(): void
    {
        $r = $this->post($this->base() . "/soal/baru?tipe=multichoice", [
            'name' => '', 'category_id' => $this->top, 'questiontext' => '', 'single' => '1',
            'answer' => [['text' => 'A', 'fraction' => '50']],
        ]);
        self::assertSame(422, $r->getStatusCode());
        $html = $this->body($r);
        self::assertStringContainsString('Nama soal wajib diisi', $html);
        self::assertStringContainsString('Isi minimal dua pilihan jawaban', $html);
        self::assertSame(0, (int) $this->db->value('SELECT count(*) FROM questions'));
    }

    public function test_more_rows_rerenders_without_saving(): void
    {
        $r = $this->post($this->base() . "/soal/baru?tipe=multichoice", [
            'name' => 'Draf', 'category_id' => $this->top, 'questiontext' => 'Teks draf', 'more' => '1',
            'answer' => [['text' => 'A', 'fraction' => '100'], ['text' => 'B', 'fraction' => '0']],
        ]);
        self::assertSame(200, $r->getStatusCode());
        $html = $this->body($r);
        self::assertStringContainsString('Teks draf', $html);
        self::assertStringContainsString('name="answer[4][text]"', $html);
        self::assertSame(0, (int) $this->db->value('SELECT count(*) FROM questions'));
    }

    public function test_edit_creates_new_version_and_keeps_hints(): void
    {
        $this->post($this->base() . "/soal/baru?tipe=shortanswer", [
            'name' => 'Ibukota', 'category_id' => $this->top, 'questiontext' => 'Ibukota?', 'answer' => [['text' => 'Jakarta', 'fraction' => '100']],
        ]);
        $id = $this->lastQuestionId();
        $this->db->exec("UPDATE question_versions SET data = jsonb_set(data, '{hints}', '[{\"text\":\"Petunjuk\",\"format\":\"html\",\"shownumcorrect\":false,\"clearwrong\":false}]') WHERE question_id = ?", [$id]);
        $edit = $this->body($this->get($this->base() . "/soal/$id/ubah"));
        self::assertStringContainsString('Jakarta', $edit);
        $r = $this->post($this->base() . "/soal/$id/ubah", [
            'name' => 'Ibukota RI', 'category_id' => $this->top, 'questiontext' => 'Ibukota Indonesia?', 'answer' => [['text' => 'Jakarta', 'fraction' => '100']],
        ]);
        self::assertSame(302, $r->getStatusCode(), $this->body($r));
        $q = $this->app->getContainer()->get(QuestionService::class)->load($id);
        self::assertSame(2, $q['version']);
        self::assertSame('Ibukota RI', $q['name']);
        self::assertSame('Petunjuk', $q['data']['hints'][0]['text']);
    }

    public function test_edit_keeps_question_images(): void
    {
        $q = \App\Domain\Question\QuestionTypes::get('description')->defaults();
        $q['name'] = 'Bergambar';
        $q['questiontext'] = '<p><img src="@@PLUGINFILE@@/a.png" alt="a"></p>';
        $q['files'] = [['area' => 'questiontext', 'name' => 'a.png', 'content' => base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==')]];
        $id = $this->app->getContainer()->get(QuestionService::class)->create($this->top, $q, (int) $this->teacher['id']);
        $this->post($this->base() . "/soal/$id/ubah", ['name' => 'Bergambar 2', 'category_id' => $this->top, 'questiontext' => '<p><img src="@@PLUGINFILE@@/a.png" alt="a"></p>']);
        $loaded = $this->app->getContainer()->get(QuestionService::class)->load($id);
        self::assertSame(2, $loaded['version']);
        self::assertCount(1, $loaded['files']);
        $html = $this->body($this->get($this->base() . "/soal/$id"));
        self::assertStringContainsString($this->base() . "/file/{$loaded['version_id']}/questiontext/a.png", $html);
    }

    public function test_category_crud(): void
    {
        $r = $this->post($this->base() . '/kategori', ['name' => 'Aljabar', 'parent_id' => $this->top, 'info' => '']);
        self::assertSame(302, $r->getStatusCode());
        $cid = (int) $this->db->value("SELECT id FROM question_categories WHERE name = 'Aljabar'");
        self::assertStringContainsString('Aljabar', $this->body($this->get($this->base())));
        $this->post($this->base() . "/kategori/$cid", ['name' => 'Aljabar Linear', 'parent_id' => $this->top, 'info' => 'x']);
        self::assertSame('Aljabar Linear', $this->db->value('SELECT name FROM question_categories WHERE id = ?', [$cid]));
        $this->post($this->base() . "/kategori/$cid/hapus");
        self::assertNull($this->db->one('SELECT id FROM question_categories WHERE id = ?', [$cid]));
        $r = $this->post($this->base() . '/kategori', ['name' => '', 'parent_id' => $this->top]);
        self::assertSame(302, $r->getStatusCode());
        self::assertSame(1, (int) $this->db->value('SELECT count(*) FROM question_categories WHERE course_id = ?', [$this->course]));
    }

    private function makeQuestions(int $n): array
    {
        $ids = [];
        for ($i = 0; $i < $n; $i++) {
            $this->post($this->base() . "/soal/baru?tipe=description", ['name' => "D$i", 'category_id' => $this->top, 'questiontext' => "Teks $i"]);
            $ids[] = $this->lastQuestionId();
        }
        return $ids;
    }

    public function test_bulk_move_and_delete(): void
    {
        [$a, $b, $c] = $this->makeQuestions(3);
        $this->post($this->base() . '/kategori', ['name' => 'Arsip', 'parent_id' => $this->top]);
        $arsip = (int) $this->db->value("SELECT id FROM question_categories WHERE name = 'Arsip'");
        $r = $this->post($this->base() . '/soal/pindah', ['ids' => [$a, $b], 'target' => $arsip]);
        self::assertSame(302, $r->getStatusCode());
        self::assertSame(2, (int) $this->db->value('SELECT count(*) FROM questions WHERE category_id = ?', [$arsip]));
        $this->post($this->base() . '/soal/hapus', ['ids' => [$a, $c]]);
        self::assertSame([$b], array_map('intval', array_column($this->db->all('SELECT id FROM questions'), 'id')));
        $this->post($this->base() . "/soal/$b/hapus");
        self::assertSame(0, (int) $this->db->value('SELECT count(*) FROM questions'));
    }

    public function test_upload_xml_runs_job_and_shows_report(): void
    {
        $r = $this->request('POST', $this->base() . '/impor', ['category_id' => $this->top], [],
            ['file' => $this->uploaded(dirname(__DIR__, 2) . '/fixtures/moodle/moodle4-export.xml', 'soal.xml')]);
        self::assertSame(302, $r->getStatusCode(), $this->body($r));
        $jobId = (int) $this->db->value("SELECT id FROM jobs WHERE type = 'import_questions' ORDER BY id DESC LIMIT 1");
        self::assertSame($this->base() . "/impor/$jobId", $r->getHeaderLine('Location'));
        self::assertStringContainsString('Menunggu', $this->body($this->get($this->base() . "/impor/$jobId")));
        $this->app->getContainer()->get(Worker::class)->runOnce(1);
        $html = $this->body($this->get($this->base() . "/impor/$jobId"));
        self::assertStringContainsString('Selesai', $html);
        self::assertStringContainsString('calculatedsimple', $html);
        self::assertStringContainsString('belum didukung', $html);
        self::assertSame(8, (int) $this->db->value('SELECT count(*) FROM questions'));
        self::assertStringContainsString('soal.xml', $this->body($this->get($this->base() . '/impor')));
    }

    public function test_upload_rejects_non_xml(): void
    {
        $f = tempnam(sys_get_temp_dir(), 'x');
        file_put_contents($f, "\x89PNG\r\n\x1a\n" . str_repeat("\0", 32));
        $r = $this->request('POST', $this->base() . '/impor', ['category_id' => $this->top], [], ['file' => $this->uploaded($f, 'soal.xml')]);
        unlink($f);
        self::assertSame(422, $r->getStatusCode());
        self::assertStringContainsString('Moodle XML', $this->body($r));
        self::assertSame(0, (int) $this->db->value('SELECT count(*) FROM jobs'));
    }

    public function test_export_downloads_valid_xml(): void
    {
        $this->makeQuestions(2);
        $r = $this->get($this->base() . "/ekspor?kategori={$this->top}&sub=1");
        self::assertSame(200, $r->getStatusCode());
        self::assertStringContainsString('attachment', $r->getHeaderLine('Content-Disposition'));
        self::assertStringContainsString('.xml', $r->getHeaderLine('Content-Disposition'));
        $f = tempnam(sys_get_temp_dir(), 'exp');
        file_put_contents($f, $this->body($r));
        $reader = new MoodleXmlReader();
        $reader->validate($f);
        $questions = array_filter(iterator_to_array($reader->read($f), false), fn ($i) => $i['kind'] === 'question');
        unlink($f);
        self::assertCount(2, $questions);
    }

    private function questionWithImage(): array
    {
        $q = \App\Domain\Question\QuestionTypes::get('description')->defaults();
        $q['name'] = 'Gambar';
        $q['questiontext'] = '<p><img src="@@PLUGINFILE@@/a.png" alt="a"></p>';
        $q['files'] = [
            ['area' => 'questiontext', 'name' => 'a.png', 'content' => base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==')],
            ['area' => 'questiontext', 'name' => 'x.svg', 'content' => '<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>'],
        ];
        $id = $this->app->getContainer()->get(QuestionService::class)->create($this->top, $q, (int) $this->teacher['id']);
        return [$id, $this->app->getContainer()->get(QuestionService::class)->load($id)['version_id']];
    }

    public function test_question_file_is_served_with_sandbox_csp(): void
    {
        [, $vid] = $this->questionWithImage();
        $r = $this->get($this->base() . "/file/$vid/questiontext/a.png");
        self::assertSame(200, $r->getStatusCode());
        self::assertSame('image/png', $r->getHeaderLine('Content-Type'));
        self::assertStringContainsString('sandbox', $r->getHeaderLine('Content-Security-Policy'));
        self::assertStringStartsWith('inline', $r->getHeaderLine('Content-Disposition'));
        $svg = $this->get($this->base() . "/file/$vid/questiontext/x.svg");
        self::assertStringStartsWith('attachment', $svg->getHeaderLine('Content-Disposition'), 'file non-gambar raster diunduh, tidak dirender');
        self::assertSame(404, $this->get($this->base() . "/file/$vid/questiontext/tidak-ada.png")->getStatusCode());
    }

    public function test_student_is_forbidden(): void
    {
        $this->actingAs($this->student);
        self::assertSame(403, $this->get($this->base())->getStatusCode());
        self::assertSame(403, $this->get($this->base() . '/soal/baru?tipe=essay')->getStatusCode());
        self::assertSame(403, $this->post($this->base() . '/kategori', ['name' => 'X', 'parent_id' => $this->top])->getStatusCode());
    }

    public function test_teacher_of_other_course_is_forbidden(): void
    {
        [$qid, $vid] = $this->questionWithImage();
        $this->post($this->base() . '/kategori', ['name' => 'Aljabar', 'parent_id' => $this->top]);
        $cid = (int) $this->db->value("SELECT id FROM question_categories WHERE name = 'Aljabar'");
        $jobId = $this->db->insert('jobs', ['type' => 'import_questions', 'created_by' => $this->teacher['id'], 'payload' => ['course_id' => $this->course]]);

        $this->actingAs($this->createUser('teacher'));
        foreach (['', "/soal/$qid", "/soal/$qid/ubah", "/impor/$jobId", "/file/$vid/questiontext/a.png", "/ekspor?kategori={$this->top}"] as $path) {
            self::assertSame(403, $this->get($this->base() . $path)->getStatusCode(), $path);
        }
        self::assertSame(403, $this->post($this->base() . "/kategori/$cid", ['name' => 'Hack', 'parent_id' => $this->top])->getStatusCode());
        self::assertSame(403, $this->post($this->base() . "/kategori/$cid/hapus")->getStatusCode());
        self::assertSame(403, $this->post($this->base() . "/soal/$qid/hapus")->getStatusCode());
        self::assertSame(403, $this->post($this->base() . '/soal/hapus', ['ids' => [$qid]])->getStatusCode());
        self::assertSame(2, (int) $this->db->value('SELECT count(*) FROM question_categories'));
        self::assertSame(1, (int) $this->db->value('SELECT count(*) FROM questions'));
    }

    public function test_ids_of_other_course_in_own_course_url_are_not_found(): void
    {
        [$qid, $vid] = $this->questionWithImage();
        $this->post($this->base() . '/kategori', ['name' => 'Aljabar', 'parent_id' => $this->top]);
        $cid = (int) $this->db->value("SELECT id FROM question_categories WHERE name = 'Aljabar'");
        $jobId = $this->db->insert('jobs', ['type' => 'import_questions', 'created_by' => $this->teacher['id'], 'payload' => ['course_id' => $this->course]]);

        $other = $this->db->insert('courses', ['code' => 'IPA', 'name' => 'IPA']);
        $otherTeacher = $this->createUser('teacher');
        $this->db->exec("INSERT INTO course_members (course_id, user_id, role) VALUES (?, ?, 'teacher')", [$other, $otherTeacher['id']]);
        $this->actingAs($otherTeacher);
        $base = "/kelas/$other/bank-soal";
        foreach (["/soal/$qid", "/soal/$qid/ubah", "/impor/$jobId", "/file/$vid/questiontext/a.png", "?kategori=$cid", "/ekspor?kategori=$cid",
                     "/soal/baru?tipe=essay&kategori=$cid"] as $path) {
            self::assertSame(404, $this->get($base . $path)->getStatusCode(), $path);
        }
        self::assertSame(404, $this->post($base . "/kategori/$cid", ['name' => 'Hack', 'parent_id' => $cid])->getStatusCode());
        self::assertSame(404, $this->post($base . "/soal/$qid/hapus")->getStatusCode());
        // Aksi massal mengabaikan id kelas lain.
        $this->post($base . '/soal/hapus', ['ids' => [$qid]]);
        $otherTop = $this->app->getContainer()->get(CategoryRepository::class)->ensureDefault($other);
        $this->post($base . '/soal/pindah', ['ids' => [$qid], 'target' => $otherTop]);
        self::assertSame($this->top, (int) $this->db->value('SELECT category_id FROM questions WHERE id = ?', [$qid]));
        $r = $this->post($base . '/soal/baru?tipe=description', ['name' => 'X', 'category_id' => $cid, 'questiontext' => 'x']);
        self::assertSame(404, $r->getStatusCode());
        self::assertSame(1, (int) $this->db->value('SELECT count(*) FROM questions'));
    }

    public function test_course_page_links_to_bank(): void
    {
        self::assertStringContainsString($this->base(), $this->body($this->get("/kelas/{$this->course}")));
        $this->actingAs($this->student);
        self::assertStringNotContainsString($this->base(), $this->body($this->get("/kelas/{$this->course}")));
    }
}
