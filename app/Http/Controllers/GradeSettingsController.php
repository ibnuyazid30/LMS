<?php
declare(strict_types=1);

namespace App\Http\Controllers;

use App\Domain\Grade\GradeSettings;
use App\Domain\Grade\Number;
use App\Domain\Quiz\Gradebook;
use App\Http\CourseGuard;
use App\Http\Session\SessionStore;
use App\Http\View;
use App\Infra\Audit;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

/** Pengaturan nilai akhir kelas: bobot kolom, KKM, aturan nilai kosong, dan tampil ke siswa. */
final class GradeSettingsController extends Controller
{
    public function __construct(
        private View $view,
        private CourseGuard $guard,
        private Gradebook $gradebook,
        private GradeSettings $settings,
        private SessionStore $session,
        private Audit $audit,
    ) {
    }

    public function edit(Request $request, Response $response, array $args): Response
    {
        $course = $this->guard->manage($request, (int) $args['id']);
        $s = $this->settings->get((int) $course['id']);
        $columns = $this->gradebook->columnsFor((int) $course['id']);
        $form = ['kkm' => Number::short($s['kkm']), 'empty_as_zero' => $s['empty_as_zero'], 'show_final' => $s['show_final'],
            'weights' => array_column($columns, 'weight_label', 'key')];
        return $this->render($response, $course, $columns, $form, []);
    }

    public function update(Request $request, Response $response, array $args): Response
    {
        $course = $this->guard->manage($request, (int) $args['id']);
        $courseId = (int) $course['id'];
        $in = $this->input($request);
        $columns = $this->gradebook->columnsFor($courseId);
        $raw = is_array($in['weights'] ?? null) ? $in['weights'] : [];
        $errors = [];
        $weights = [];
        foreach ($columns as $c) {
            $v = $raw[$c['key']] ?? '';
            try {
                $w = Number::parse(is_scalar($v) ? (string) $v : 'x');
            } catch (\DomainException) {
                $errors['weights'][$c['key']] = 'Bobot harus berupa angka.';
                continue;
            }
            if ($w === null) {
                continue; // kosong = bobot bawaan 1
            }
            if ($w < 0 || $w > GradeSettings::MAX_WEIGHT) {
                $errors['weights'][$c['key']] = 'Bobot harus antara 0 dan 1000.';
                continue;
            }
            $weights[$c['key']] = $w;
        }
        try {
            $kkm = Number::parse($this->str($in, 'kkm'));
        } catch (\DomainException) {
            $kkm = -1.0;
        }
        if ($kkm === null || $kkm < 0 || $kkm > 100) {
            $errors['kkm'] = 'KKM harus angka 0–100.';
        }
        $form = ['kkm' => $this->str($in, 'kkm'), 'empty_as_zero' => !empty($in['empty_as_zero']), 'show_final' => !empty($in['show_final']),
            'weights' => array_map(static fn ($v) => is_scalar($v) ? (string) $v : '', $raw)];
        if ($errors !== []) {
            return $this->render($response, $course, $columns, $form, $errors, 422);
        }
        $this->settings->saveWeights($courseId, $weights, array_column($columns, 'key'));
        $this->settings->save($courseId, ['kkm' => (float) $kkm, 'empty_as_zero' => $form['empty_as_zero'], 'show_final' => $form['show_final']]);
        $this->audit->log((int) $this->user($request)['id'], 'gradebook.settings', 'course', $courseId,
            ['kkm' => $kkm, 'weights' => $weights, 'empty_as_zero' => $form['empty_as_zero'], 'show_final' => $form['show_final']]);
        $this->session->flash('success', 'Pengaturan nilai akhir disimpan.');
        return $this->redirect($response, "/kelas/$courseId/nilai");
    }

    private function render(Response $response, array $course, array $columns, array $form, array $errors, int $status = 200): Response
    {
        return $this->view->render($response, 'gradebook/settings.twig', [
            'course' => $course, 'columns' => $columns, 'form' => $form, 'errors' => $errors,
        ], $status);
    }
}
