<?php
declare(strict_types=1);

namespace App\Http\Controllers;

use App\Domain\Grade\ManualGradeImporter;
use App\Domain\Grade\ManualGrades;
use App\Domain\Grade\Number;
use App\Http\CourseGuard;
use App\Http\Session\SessionStore;
use App\Http\View;
use App\Infra\Audit;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Psr\Http\Message\UploadedFileInterface;
use Slim\Psr7\Stream;

/** Kolom nilai manual di buku nilai: buat, ubah, hapus, dan isi nilai per siswa. */
final class ManualGradeController extends Controller
{
    public function __construct(
        private View $view,
        private CourseGuard $guard,
        private ManualGrades $manual,
        private ManualGradeImporter $importer,
        private SessionStore $session,
        private Audit $audit,
    ) {
    }

    public function create(Request $request, Response $response, array $args): Response
    {
        $course = $this->guard->manage($request, (int) $args['id']);
        return $this->form($response, $course, null, ['title' => '', 'max_grade' => '100'], null);
    }

    public function store(Request $request, Response $response, array $args): Response
    {
        $course = $this->guard->manage($request, (int) $args['id']);
        $in = $this->input($request);
        $form = ['title' => mb_substr($this->str($in, 'title'), 0, 1000), 'max_grade' => $this->str($in, 'max_grade')];
        try {
            $id = $this->manual->create((int) $course['id'], $form['title'], $this->max($form['max_grade']));
        } catch (\DomainException $e) {
            return $this->form($response, $course, null, $form, $e->getMessage(), 422);
        }
        $this->session->flash('success', 'Kolom nilai dibuat. Isi nilainya di bawah, atau impor dari file.');
        return $this->redirect($response, "/kelas/{$course['id']}/nilai/kolom/$id");
    }

    public function edit(Request $request, Response $response, array $args): Response
    {
        [$course, $item] = $this->load($request, $args);
        return $this->form($response, $course, $item, ['title' => $item['title'], 'max_grade' => Number::short($item['max_grade'])], null);
    }

    public function update(Request $request, Response $response, array $args): Response
    {
        [$course, $item] = $this->load($request, $args);
        $in = $this->input($request);
        $form = ['title' => mb_substr($this->str($in, 'title'), 0, 1000), 'max_grade' => $this->str($in, 'max_grade')];
        try {
            $this->manual->update($item['id'], $form['title'], $this->max($form['max_grade']));
        } catch (\DomainException $e) {
            return $this->form($response, $course, $item, $form, $e->getMessage(), 422);
        }
        $this->session->flash('success', 'Kolom nilai disimpan.');
        return $this->redirect($response, "/kelas/{$course['id']}/nilai/kolom/{$item['id']}");
    }

    public function delete(Request $request, Response $response, array $args): Response
    {
        [$course, $item] = $this->load($request, $args);
        $this->manual->delete((int) $course['id'], $item['id']);
        $this->audit->log((int) $this->user($request)['id'], 'gradebook.manual_delete', 'course', (int) $course['id'], ['title' => $item['title']]);
        $this->session->flash('success', 'Kolom nilai dihapus.');
        return $this->redirect($response, "/kelas/{$course['id']}/nilai");
    }

    public function show(Request $request, Response $response, array $args): Response
    {
        [$course, $item] = $this->load($request, $args);
        $grades = $this->manual->grades($item['id']);
        $values = array_map(static fn (float $g) => Number::short($g), $grades);
        return $this->sheet($response, $course, $item, $values, [], 200);
    }

    public function save(Request $request, Response $response, array $args): Response
    {
        [$course, $item] = $this->load($request, $args);
        $raw = $this->input($request)['grades'] ?? [];
        $raw = is_array($raw) ? $raw : [];
        $grades = [];
        $values = [];
        $errors = [];
        foreach ($raw as $uid => $v) {
            $v = is_scalar($v) ? (string) $v : 'x';
            $values[(int) $uid] = $v;
            try {
                $grades[(int) $uid] = Number::parse($v);
            } catch (\DomainException $e) {
                $errors[(int) $uid] = 'Bukan angka.';
            }
        }
        if ($errors === []) {
            try {
                $n = $this->manual->save($item, $grades, (int) $this->user($request)['id']);
                $this->session->flash('success', "Nilai disimpan ($n siswa).");
                return $this->redirect($response, "/kelas/{$course['id']}/nilai/kolom/{$item['id']}");
            } catch (\DomainException $e) {
                $errors['_'] = $e->getMessage();
            }
        }
        return $this->sheet($response, $course, $item, $values, $errors, 422);
    }

    /** Impor nilai dari CSV/XLSX: semua baris benar atau tidak ada yang disimpan. */
    public function import(Request $request, Response $response, array $args): Response
    {
        [$course, $item] = $this->load($request, $args);
        $file = $request->getUploadedFiles()['file'] ?? null;
        if (!$file instanceof UploadedFileInterface || $file->getError() !== UPLOAD_ERR_OK) {
            $result = ['saved' => 0, 'errors' => [$file instanceof UploadedFileInterface && $file->getError() !== UPLOAD_ERR_NO_FILE
                ? 'Unggahan gagal atau file terlalu besar.' : 'Pilih file untuk diimpor.']];
        } else {
            $tmp = tempnam(sys_get_temp_dir(), 'lmsnilai');
            @unlink($tmp);
            $file->moveTo($tmp);
            try {
                $result = $this->importer->import($item, $tmp, (string) $file->getClientFilename(), (int) $this->user($request)['id']);
            } finally {
                @unlink($tmp);
            }
        }
        if ($result['errors'] !== []) {
            $values = array_map(static fn (float $g) => Number::short($g), $this->manual->grades($item['id']));
            return $this->sheet($response, $course, $item, $values, [], 422, $result['errors']);
        }
        $this->audit->log((int) $this->user($request)['id'], 'gradebook.manual_import', 'course', (int) $course['id'],
            ['item_id' => $item['id'], 'title' => $item['title'], 'saved' => $result['saved'], 'file' => (string) $file->getClientFilename()]);
        $this->session->flash('success', "{$result['saved']} nilai diimpor.");
        return $this->redirect($response, "/kelas/{$course['id']}/nilai/kolom/{$item['id']}");
    }

    public function template(Request $request, Response $response, array $args): Response
    {
        [$course, $item] = $this->load($request, $args);
        $format = (string) ($request->getQueryParams()['format'] ?? 'xlsx');
        $this->notFoundUnless(in_array($format, ManualGradeImporter::FORMATS, true), $request);
        $out = fopen('php://temp/maxmemory:2097152', 'w+b');
        $this->importer->template($item, $format, $out);
        rewind($out);
        $slug = trim((string) preg_replace('/[^A-Za-z0-9_-]+/', '-', $item['title']), '-') ?: 'kolom';
        return $response->withBody(new Stream($out))
            ->withHeader('Content-Type', $format === 'csv' ? 'text/csv; charset=utf-8' : 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet')
            ->withHeader('Content-Disposition', 'attachment; filename="templat-' . $slug . '.' . $format . '"')
            ->withHeader('Cache-Control', 'private, no-store');
    }

    /** @return array{0:array<string,mixed>,1:array{id:int,course_id:int,title:string,max_grade:float}} */
    private function load(Request $request, array $args): array
    {
        $course = $this->guard->manage($request, (int) $args['id']);
        $item = $this->manual->find((int) $course['id'], (int) $args['kid']);
        $this->notFoundUnless($item, $request);
        return [$course, $item];
    }

    private function max(string $s): float
    {
        try {
            return Number::parse($s) ?? 100.0;
        } catch (\DomainException) {
            throw new \DomainException('Nilai maksimal harus berupa angka.');
        }
    }

    private function form(Response $response, array $course, ?array $item, array $form, ?string $error, int $status = 200): Response
    {
        return $this->view->render($response, 'gradebook/manual_form.twig',
            ['course' => $course, 'item' => $item, 'form' => $form, 'error' => $error], $status);
    }

    private function sheet(Response $response, array $course, array $item, array $values, array $errors, int $status, array $importErrors = []): Response
    {
        return $this->view->render($response, 'gradebook/manual.twig', [
            'course' => $course, 'item' => $item, 'students' => $this->manual->students((int) $course['id']),
            'values' => $values, 'errors' => $errors, 'max_label' => Number::short($item['max_grade']), 'importErrors' => $importErrors,
        ], $status);
    }
}
