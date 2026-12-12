<?php
declare(strict_types=1);

namespace Tests\Integration\Material;

use Psr\Http\Message\ResponseInterface;
use Tests\Support\FileFixtures as F;
use Tests\Support\HttpTestCase;

final class ScormRuntimeTest extends HttpTestCase
{
    private int $course;
    private int $section;
    private array $teacher;
    private array $student;

    protected function setUp(): void
    {
        parent::setUp();
        $this->course = $this->db->insert('courses', ['code' => 'IPA', 'name' => 'IPA']);
        $this->section = $this->db->insert('sections', ['course_id' => $this->course, 'title' => 'Bab 1', 'position' => 0]);
        $this->teacher = $this->createUser('teacher');
        $this->student = $this->createUser('student', ['name' => 'Siti Aminah']);
        $this->db->exec("INSERT INTO course_members (course_id, user_id, role) VALUES (?, ?, 'teacher'), (?, ?, 'student')",
            [$this->course, $this->teacher['id'], $this->course, $this->student['id']]);
    }

    protected function tearDown(): void
    {
        F::cleanup();
        parent::tearDown();
    }

    private function package(string $version = '1.2', ?string $launchHtml = null): int
    {
        $this->actingAs($this->teacher);
        $zip = $launchHtml === null ? F::scorm($version) : F::scorm($version, $launchHtml);
        $r = $this->request('POST', "/kelas/{$this->course}/topik/{$this->section}/materi/baru",
            ['kind' => 'scorm', 'title' => 'Simulasi', 'description' => '', 'visible' => '1'], [], ['file' => $this->uploaded($zip, 'paket.zip')]);
        self::assertSame(302, $r->getStatusCode(), $this->body($r));
        return (int) $this->db->value('SELECT max(id) FROM materials');
    }

    private function launchUrl(int $mid, array $as): string
    {
        $this->actingAs($as);
        $page = $this->body($this->get("/kelas/{$this->course}/materi/$mid"));
        self::assertMatchesRegularExpression('#src="(/konten/[^"]+)"#', $page);
        preg_match('#src="(/konten/[^"]+)"#', $page, $mm);
        return html_entity_decode($mm[1]);
    }

    private function commit(int $mid, array $cmi, bool $finish = false): ResponseInterface
    {
        $this->actingAs($this->student);
        return $this->postJson("/kelas/{$this->course}/materi/$mid/scorm", ['cmi' => $cmi, 'finish' => $finish],
            ['X-CSRF-Token' => $this->csrfToken()]);
    }

    private function track(int $mid): array
    {
        return $this->db->one('SELECT * FROM scorm_tracks WHERE material_id = ? AND user_id = ?', [$mid, $this->student['id']]) ?? [];
    }

    public function test_student_launch_injects_api_before_package_scripts_and_no_store(): void
    {
        $mid = $this->package('1.2', '<!DOCTYPE html><html><head><title>SCO</title><script src="paket.js"></script></head><body></body></html>');
        $url = $this->launchUrl($mid, $this->student);
        self::assertStringContainsString('scorm=', $url);
        $r = $this->get($url);
        self::assertSame(200, $r->getStatusCode());
        self::assertStringContainsString('no-store', $r->getHeaderLine('Cache-Control'));
        self::assertSame('sandbox allow-scripts allow-forms allow-popups allow-modals', $r->getHeaderLine('Content-Security-Policy'));
        self::assertSame('text/html; charset=utf-8', $r->getHeaderLine('Content-Type'));
        $body = $this->body($r);
        $boot = strpos($body, 'window.LMS_SCORM');
        $api = strpos($body, '/assets/scorm-api.js');
        $pkg = strpos($body, '<script src="paket.js"');
        self::assertNotFalse($boot);
        self::assertNotFalse($api);
        self::assertLessThan($pkg, $boot);
        self::assertLessThan($pkg, $api);
        self::assertGreaterThan(strpos($body, '<head>'), $boot);
        self::assertStringContainsString('"mode":"normal"', $body);
        self::assertStringContainsString('"version":"1.2"', $body);
        self::assertStringContainsString('"cmi.core.student_name":"Siti Aminah"', $body);
        self::assertStringContainsString('"cmi.core.entry":"ab-initio"', $body);
    }

    public function test_asset_inside_package_is_served_without_injection(): void
    {
        $mid = $this->package();
        $url = $this->launchUrl($mid, $this->student);
        $css = preg_replace('#index_lms\.html\?.*$#', 'aset/gaya.css', $url);
        $r = $this->get($css);
        self::assertSame(200, $r->getStatusCode());
        self::assertSame('text/css; charset=utf-8', $r->getHeaderLine('Content-Type'));
    }

    public function test_launch_without_head_still_injects_first(): void
    {
        $mid = $this->package('1.2', '<html><script>x()</script></html>');
        $body = $this->body($this->get($this->launchUrl($mid, $this->student)));
        self::assertLessThan(strpos($body, '<script>x()'), strpos($body, 'window.LMS_SCORM'));
        self::assertLessThan(strpos($body, '<script>x()'), strpos($body, '/assets/scorm-api.js'));
    }

    public function test_student_name_is_escaped_in_boot_json(): void
    {
        $this->db->exec('UPDATE users SET name = ? WHERE id = ?', ['</script><script>alert(1)</script>', $this->student['id']]);
        $this->student['name'] = '</script><script>alert(1)</script>';
        $mid = $this->package();
        $body = $this->body($this->get($this->launchUrl($mid, $this->student)));
        self::assertStringNotContainsString('</script><script>alert(1)', $body);
        self::assertStringContainsString('\\u003C\\/script\\u003E', $body);
    }

    public function test_tampered_or_foreign_launch_token_is_403(): void
    {
        $a = $this->package();
        $b = $this->package();
        $urlA = $this->launchUrl($a, $this->student);
        $urlB = $this->launchUrl($b, $this->student);
        $tampered = preg_replace('/scorm=([^&]+)/', 'scorm=$1x', $urlA);
        self::assertSame(403, $this->get($tampered)->getStatusCode());
        preg_match('/scorm=([^&]+)/', $urlA, $ta);
        $foreign = preg_replace('/scorm=([^&]+)/', 'scorm=' . $ta[1], $urlB);
        self::assertSame(403, $this->get($foreign)->getStatusCode());
    }

    public function test_teacher_launch_is_preview(): void
    {
        $mid = $this->package();
        $body = $this->body($this->get($this->launchUrl($mid, $this->teacher)));
        self::assertStringContainsString('"mode":"preview"', $body);
    }

    public function test_commit_saves_status_score_location_and_suspend_data(): void
    {
        $mid = $this->package();
        $r = $this->commit($mid, ['cmi.core.lesson_status' => 'passed', 'cmi.core.score.raw' => '80',
            'cmi.core.lesson_location' => 'p3', 'cmi.suspend_data' => 'abc']);
        self::assertSame(200, $r->getStatusCode(), $this->body($r));
        $json = json_decode($this->body($r), true);
        self::assertSame('passed', $json['status']);
        self::assertEquals(80, $json['grade']);
        $t = $this->track($mid);
        self::assertSame('passed', $t['status']);
        self::assertEquals(80, $t['best_grade']);
        self::assertEquals(80, $t['score_raw']);
        self::assertSame('p3', $t['location']);
        self::assertSame('abc', $t['suspend_data']);

        $body = $this->body($this->get($this->launchUrl($mid, $this->student)));
        self::assertStringContainsString('"cmi.core.entry":"resume"', $body);
        self::assertStringContainsString('"cmi.core.lesson_location":"p3"', $body);
        self::assertStringContainsString('"cmi.suspend_data":"abc"', $body);
    }

    public function test_scorm2004_commit_uses_success_status_and_scaled_score(): void
    {
        $mid = $this->package('2004');
        $r = $this->commit($mid, ['cmi.completion_status' => 'completed', 'cmi.success_status' => 'failed',
            'cmi.score.scaled' => '0.4', 'cmi.location' => 'slide-7']);
        self::assertSame(200, $r->getStatusCode(), $this->body($r));
        $t = $this->track($mid);
        self::assertSame('failed', $t['status']);
        self::assertEquals(40, $t['best_grade']);
        self::assertSame('slide-7', $t['location']);
        $body = $this->body($this->get($this->launchUrl($mid, $this->student)));
        self::assertStringContainsString('"cmi.learner_name":"Siti Aminah"', $body);
        self::assertStringContainsString('"cmi.location":"slide-7"', $body);
    }

    public function test_best_grade_never_decreases_and_time_adds_on_finish_only(): void
    {
        $mid = $this->package();
        $this->commit($mid, ['cmi.core.score.raw' => '80', 'cmi.core.session_time' => '0000:10:00'], false);
        self::assertSame(0, (int) $this->track($mid)['total_time_sec']);
        $this->commit($mid, ['cmi.core.score.raw' => '80', 'cmi.core.session_time' => '0000:10:00'], true);
        self::assertSame(600, (int) $this->track($mid)['total_time_sec']);
        $r = $this->commit($mid, ['cmi.core.score.raw' => '50', 'cmi.core.session_time' => '0000:10:00'], true);
        self::assertEquals(80, json_decode($this->body($r), true)['grade']);
        $t = $this->track($mid);
        self::assertEquals(80, $t['best_grade']);
        self::assertSame(1200, (int) $t['total_time_sec']);
        $body = $this->body($this->get($this->launchUrl($mid, $this->student)));
        self::assertStringContainsString('"cmi.core.total_time":"0000:20:00"', $body);
        self::assertStringNotContainsString('cmi.core.session_time', $body);
    }

    public function test_commit_validation(): void
    {
        $mid = $this->package();
        self::assertSame(422, $this->commit($mid, ['cmi.suspend_data' => str_repeat('a', 65537)])->getStatusCode());
        self::assertSame(200, $this->commit($mid, ['cmi.suspend_data' => str_repeat('a', 65536)])->getStatusCode());
        self::assertSame(422, $this->commit($mid, ['foo.bar' => '1'])->getStatusCode());
        self::assertSame(422, $this->commit($mid, ['cmi.core.lesson_location' => str_repeat('a', 4097)])->getStatusCode());
        self::assertSame(422, $this->commit($mid, ['cmi.core.lesson_status' => ['nested']])->getStatusCode());
        $many = [];
        for ($i = 0; $i < 501; $i++) {
            $many["cmi.interactions.$i.id"] = "q$i";
        }
        self::assertSame(422, $this->commit($mid, $many)->getStatusCode());
        self::assertSame(65536, strlen($this->track($mid)['suspend_data']));
    }

    public function test_payload_over_128kb_is_422_even_when_stream_size_is_unknown(): void
    {
        $mid = $this->package();
        $cmi = [];
        for ($i = 0; $i < 40; $i++) {
            $cmi["cmi.interactions.$i.student_response"] = str_repeat('x', 4000);
        }
        $json = json_encode(['cmi' => $cmi, 'finish' => false], JSON_THROW_ON_ERROR);
        self::assertGreaterThan(131072, strlen($json));
        // Seperti php://input di PHP-FPM: ukuran stream tidak diketahui.
        $inner = (new \Slim\Psr7\Factory\StreamFactory())->createStream($json);
        $body = new class ($inner) implements \Psr\Http\Message\StreamInterface {
            public function __construct(private \Psr\Http\Message\StreamInterface $s) {}
            public function __toString(): string { return (string) $this->s; }
            public function close(): void { $this->s->close(); }
            public function detach() { return $this->s->detach(); }
            public function getSize(): ?int { return null; }
            public function tell(): int { return $this->s->tell(); }
            public function eof(): bool { return $this->s->eof(); }
            public function isSeekable(): bool { return $this->s->isSeekable(); }
            public function seek(int $offset, int $whence = SEEK_SET): void { $this->s->seek($offset, $whence); }
            public function rewind(): void { $this->s->rewind(); }
            public function isWritable(): bool { return false; }
            public function write(string $string): int { throw new \RuntimeException('read-only'); }
            public function isReadable(): bool { return true; }
            public function read(int $length): string { return $this->s->read($length); }
            public function getContents(): string { return $this->s->getContents(); }
            public function getMetadata(?string $key = null) { return $this->s->getMetadata($key); }
        };
        $this->actingAs($this->student);
        $req = (new \Slim\Psr7\Factory\ServerRequestFactory())->createServerRequest('POST', "/kelas/{$this->course}/materi/$mid/scorm", ['REMOTE_ADDR' => '10.0.0.1'])
            ->withBody($body)->withHeader('Content-Type', 'application/json')->withHeader('X-CSRF-Token', $this->csrfToken());
        self::assertSame(422, $this->app->handle($req)->getStatusCode());
        self::assertSame([], $this->track($mid));
    }

    public function test_teacher_commit_is_403_and_non_scorm_or_foreign_material_404(): void
    {
        $mid = $this->package();
        $this->actingAs($this->teacher);
        $r = $this->postJson("/kelas/{$this->course}/materi/$mid/scorm", ['cmi' => ['cmi.core.score.raw' => '10'], 'finish' => false],
            ['X-CSRF-Token' => $this->csrfToken()]);
        self::assertSame(403, $r->getStatusCode());

        $this->actingAs($this->teacher);
        $this->request('POST', "/kelas/{$this->course}/topik/{$this->section}/materi/baru",
            ['kind' => 'document', 'title' => 'PDF', 'description' => '', 'visible' => '1'], [], ['file' => $this->uploaded(F::pdf(), 'a.pdf')]);
        $pdf = (int) $this->db->value('SELECT max(id) FROM materials');
        self::assertSame(404, $this->commit($pdf, ['cmi.core.score.raw' => '10'])->getStatusCode());

        $other = $this->db->insert('courses', ['code' => 'LAIN', 'name' => 'Lain']);
        $sec = $this->db->insert('sections', ['course_id' => $other, 'title' => 'X', 'position' => 0]);
        $this->db->exec("INSERT INTO course_members (course_id, user_id, role) VALUES (?, ?, 'teacher')", [$other, $this->teacher['id']]);
        $this->actingAs($this->teacher);
        $this->request('POST', "/kelas/$other/topik/$sec/materi/baru",
            ['kind' => 'scorm', 'title' => 'Lain', 'description' => '', 'visible' => '1'], [], ['file' => $this->uploaded(F::scorm(), 'p.zip')]);
        $foreign = (int) $this->db->value('SELECT max(id) FROM materials');
        self::assertSame(404, $this->commit($foreign, ['cmi.core.score.raw' => '10'])->getStatusCode());

        $this->db->exec('UPDATE course_items SET visible = false WHERE material_id = ?', [$mid]);
        self::assertSame(404, $this->commit($mid, ['cmi.core.score.raw' => '10'])->getStatusCode());
        self::assertSame(0, (int) $this->db->value('SELECT count(*) FROM scorm_tracks'));
    }

    public function test_student_page_shows_status_line_and_bridge(): void
    {
        $mid = $this->package();
        $this->commit($mid, ['cmi.core.lesson_status' => 'passed', 'cmi.core.score.raw' => '75']);
        $page = $this->body($this->get("/kelas/{$this->course}/materi/$mid"));
        self::assertStringContainsString('data-scorm-commit="/kelas/' . $this->course . '/materi/' . $mid . '/scorm"', $page);
        self::assertStringContainsString('Lulus', $page);
        self::assertStringContainsString('75', $page);
        self::assertStringContainsString('/assets/scorm-bridge.js', $page);
    }
}
