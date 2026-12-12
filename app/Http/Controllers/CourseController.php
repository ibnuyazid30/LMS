<?php
declare(strict_types=1);

namespace App\Http\Controllers;

use App\Domain\Course\CohortRepository;
use App\Domain\Course\CourseItemRepository;
use App\Domain\Course\CourseRepository;
use App\Domain\Course\EnrolmentService;
use App\Domain\Course\SectionRepository;
use App\Domain\User\UserRepository;
use App\Http\CourseGuard;
use App\Http\Session\SessionStore;
use App\Http\View;
use App\Infra\Audit;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

final class CourseController extends Controller
{
    public function __construct(
        private View $view,
        private CourseGuard $guard,
        private CourseRepository $courses,
        private CohortRepository $cohorts,
        private SectionRepository $sections,
        private EnrolmentService $enrolment,
        private UserRepository $users,
        private SessionStore $session,
        private Audit $audit,
        private CourseItemRepository $items,
    ) {
    }

    public function show(Request $request, Response $response, array $args): Response
    {
        [$course, $role] = $this->guard->view($request, (int) $args['id']);
        $canManage = $role !== 'student';
        return $this->view->render($response, 'course/show.twig', [
            'course' => $course,
            'role' => $role,
            'canManage' => $canManage,
            'sections' => $this->sections->forCourse((int) $course['id'], $canManage),
            'items' => $this->items->bySection((int) $course['id'], $canManage),
        ]);
    }

    public function members(Request $request, Response $response, array $args): Response
    {
        $course = $this->guard->manage($request, (int) $args['id']);
        return $this->view->render($response, 'course/members.twig', [
            'course' => $course,
            'members' => $this->courses->members((int) $course['id']),
            'attached' => $this->courses->cohorts((int) $course['id']),
            'allCohorts' => $this->cohorts->all(),
        ]);
    }

    public function enrol(Request $request, Response $response, array $args): Response
    {
        $course = $this->guard->manage($request, (int) $args['id']);
        $in = $this->input($request);
        $back = "/kelas/{$course['id']}/anggota";
        $user = $this->users->findByUsername($this->str($in, 'username'));
        if ($user === null) {
            $this->session->flash('error', sprintf('Pengguna "%s" tidak ditemukan.', $this->str($in, 'username')));
            return $this->redirect($response, $back);
        }
        try {
            $this->enrolment->enrol((int) $course['id'], (int) $user['id'], (string) ($in['role'] ?? 'student'));
            $this->session->flash('success', sprintf('%s ditambahkan ke kelas.', $user['name']));
        } catch (\DomainException $e) {
            $this->session->flash('error', $e->getMessage());
        }
        return $this->redirect($response, $back);
    }

    public function unenrol(Request $request, Response $response, array $args): Response
    {
        $course = $this->guard->manage($request, (int) $args['id']);
        $userId = (int) $args['uid'];
        $member = $this->courses->members((int) $course['id']);
        $target = array_values(array_filter($member, fn ($m) => (int) $m['id'] === $userId))[0] ?? null;
        $this->notFoundUnless($target, $request);
        if ($target['role'] === 'teacher' && $this->courses->teacherCount((int) $course['id']) <= 1) {
            $this->session->flash('error', 'Kelas harus memiliki minimal satu guru.');
        } else {
            $this->enrolment->unenrol((int) $course['id'], $userId);
            $this->audit->log((int) $this->user($request)['id'], 'course.unenrol', 'course', (int) $course['id'], ['user_id' => $userId]);
            $this->session->flash('success', sprintf('%s dikeluarkan dari kelas.', $target['name']));
        }
        return $this->redirect($response, "/kelas/{$course['id']}/anggota");
    }

    public function attachCohort(Request $request, Response $response, array $args): Response
    {
        $course = $this->guard->manage($request, (int) $args['id']);
        $cohort = $this->cohorts->find((int) ($this->input($request)['cohort_id'] ?? 0));
        $this->notFoundUnless($cohort, $request);
        $added = $this->enrolment->attachCohort((int) $course['id'], (int) $cohort['id']);
        $this->session->flash('success', sprintf('Rombel %s dihubungkan; %d siswa di-enrol.', $cohort['name'], $added));
        return $this->redirect($response, "/kelas/{$course['id']}/anggota");
    }

    public function detachCohort(Request $request, Response $response, array $args): Response
    {
        $course = $this->guard->manage($request, (int) $args['id']);
        $this->notFoundUnless($this->enrolment->isCohortAttached((int) $course['id'], (int) $args['cid']), $request);
        $this->enrolment->detachCohort((int) $course['id'], (int) $args['cid']);
        $this->audit->log((int) $this->user($request)['id'], 'course.detach_cohort', 'course', (int) $course['id'], ['cohort_id' => (int) $args['cid']]);
        $this->session->flash('success', 'Rombel dilepas dari kelas.');
        return $this->redirect($response, "/kelas/{$course['id']}/anggota");
    }
}
