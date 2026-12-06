<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Admin;

use App\Enums\EnrollmentStatus;
use App\Http\Controllers\Controller;
use App\Http\Resources\Admin\EnrollmentContextResource;
use App\Models\Branch;
use App\Models\Career;
use App\Models\Classroom;
use App\Models\Course;
use App\Models\ScheduledCourse;
use App\Models\Staff;
use App\Models\Student;
use App\Models\Teacher;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;

class EnrollmentContextController extends Controller
{
    /**
     * Devuelve en un solo JSON el contexto exacto necesario para la pantalla de Matrículas o Aperturas.
     *
     * Query params:
     * - tab: 'inscripciones' | 'aperturas' (default: 'inscripciones')
     * - scope: 'all' | 'dynamic' (default: 'all')
     * - branch_id: filtro opcional de sede (respetando el alcance territorial del staff)
     */
    public function __invoke(Request $request): JsonResponse
    {
        $staff = $this->requireStaff($request);

        $validated = $request->validate([
            'tab' => ['nullable', 'string', Rule::in(['inscripciones', 'aperturas'])],
            'scope' => ['nullable', 'string', Rule::in(['all', 'dynamic'])],
            'branch_id' => ['nullable', 'integer', Rule::exists('branches', 'id')->whereNull('deleted_at')->where('is_active', true)],
        ]);

        $tab = (string) ($validated['tab'] ?? 'inscripciones');
        $scope = (string) ($validated['scope'] ?? 'all');
        $requestedBranchId = isset($validated['branch_id']) ? (int) $validated['branch_id'] : null;
        $todayInPeru = Carbon::now('America/Lima')->toDateString();

        if (! $staff->isAdmin()) {
            if ($staff->branch_id === null) {
                $resource = new EnrollmentContextResource(
                    tab: $tab,
                    scope: $scope,
                    todayInPeru: $todayInPeru,
                    scheduledCourses: new Collection,
                    branches: $scope === 'all' ? new Collection : null,
                    careers: ($scope === 'all' && $tab === 'inscripciones') ? new Collection : null,
                    classrooms: ($scope === 'all' && $tab === 'aperturas') ? new Collection : null,
                    teachers: ($scope === 'all' && $tab === 'aperturas') ? new Collection : null,
                    courses: $scope === 'all' ? new Collection : null,
                    students: $tab === 'inscripciones' ? new Collection : null,
                );

                return response()->json($resource->resolve($request));
            }

            if ($requestedBranchId !== null && $requestedBranchId !== $staff->branch_id) {
                abort(403, 'No tienes permisos para consultar datos de otra sede.');
            }

            $branchFilterId = $staff->branch_id;
        } else {
            $branchFilterId = $requestedBranchId;
        }

        $resource = new EnrollmentContextResource(
            tab: $tab,
            scope: $scope,
            todayInPeru: $todayInPeru,
            scheduledCourses: $this->queryScheduledCourses($branchFilterId),
            branches: $scope === 'all' ? $this->queryBranches($branchFilterId) : null,
            careers: ($scope === 'all' && $tab === 'inscripciones') ? $this->queryCareers() : null,
            classrooms: ($scope === 'all' && $tab === 'aperturas') ? $this->queryClassrooms($branchFilterId) : null,
            teachers: ($scope === 'all' && $tab === 'aperturas') ? $this->queryTeachers() : null,
            courses: $scope === 'all' ? $this->queryCourses() : null,
            students: $tab === 'inscripciones' ? $this->queryStudents($branchFilterId) : null,
        );

        return response()->json($resource->resolve($request));
    }

    /**
     * @return Collection<int, Branch>
     */
    private function queryBranches(?int $branchFilterId): Collection
    {
        $query = Branch::query()
            ->select(['id', 'name', 'code', 'address', 'phone'])
            ->where('is_active', true)
            ->orderBy('id');

        if ($branchFilterId !== null) {
            $query->where('id', $branchFilterId);
        }

        return $query->get();
    }

    /**
     * @return Collection<int, Career>
     */
    private function queryCareers(): Collection
    {
        return Career::query()
            ->select(['id', 'name', 'description'])
            ->orderBy('id')
            ->get();
    }

    /**
     * @return Collection<int, Classroom>
     */
    private function queryClassrooms(?int $branchFilterId): Collection
    {
        $query = Classroom::query()
            ->select(['id', 'branch_id', 'name', 'capacity'])
            ->whereHas('branch', fn (Builder $q) => $q->where('is_active', true))
            ->with(['branch:id,name'])
            ->orderBy('id');

        if ($branchFilterId !== null) {
            $query->where('branch_id', $branchFilterId);
        }

        return $query->get();
    }

    /**
     * @return Collection<int, Teacher>
     */
    private function queryTeachers(): Collection
    {
        return Teacher::query()
            ->select(['id', 'user_id', 'specialty'])
            ->whereHas('user')
            ->with(['user:id,first_name,paternal_surname,maternal_surname'])
            ->orderBy('id')
            ->get();
    }

    /**
     * @return Collection<int, Course>
     */
    private function queryCourses(): Collection
    {
        return Course::query()
            ->select(['id', 'module_id', 'name', 'duration_in_weeks', 'is_workshop'])
            ->with([
                'module:id,name',
                'module.careers' => fn ($q) => $q->select(['careers.id', 'careers.name']),
            ])
            ->orderBy('id')
            ->get();
    }

    /**
     * @return Collection<int, ScheduledCourse>
     */
    private function queryScheduledCourses(?int $branchFilterId): Collection
    {
        $query = ScheduledCourse::query()
            ->select(['id', 'branch_id', 'course_id', 'teacher_id', 'start_date', 'end_date'])
            ->whereHas('branch', fn (Builder $q) => $q->where('is_active', true))
            ->whereHas('course')
            ->with([
                'branch:id,name',
                'course:id,module_id,name,is_workshop',
                'course.module:id,name',
                'course.module.careers' => fn ($q) => $q->select(['careers.id', 'careers.name']),
                'teacher:id,user_id',
                'teacher.user:id,first_name,paternal_surname,maternal_surname',
                'schedules' => fn ($q) => $q->select(['id', 'scheduled_course_id', 'classroom_id', 'day_of_week', 'start_time', 'end_time'])->orderBy('id'),
                'schedules.classroom:id,name,capacity',
            ])
            ->withCount([
                'enrollments' => fn (Builder $q) => $q->whereNotIn('status', [
                    EnrollmentStatus::RETIRADO->value,
                    EnrollmentStatus::ANULADO->value,
                ]),
            ])
            ->orderByDesc('start_date')
            ->orderByDesc('id');

        if ($branchFilterId !== null) {
            $query->where('branch_id', $branchFilterId);
        }

        return $query->get();
    }

    /**
     * @return Collection<int, Student>
     */
    private function queryStudents(?int $branchFilterId): Collection
    {
        $query = Student::query()
            ->select(['id', 'user_id', 'guardian_id'])
            ->whereHas('user')
            ->with([
                'user:id,first_name,paternal_surname,maternal_surname,document_type,document,birth_date,email,phone',
                'guardian:id,first_name,paternal_surname,maternal_surname,document,phone,email',
                'enrollments' => function ($q) use ($branchFilterId): void {
                    $q->select(['id', 'scheduled_course_id', 'student_id', 'enrollment_date', 'status', 'notes'])
                        ->whereHas('scheduledCourse', function (Builder $sc) use ($branchFilterId): void {
                            $sc->whereHas('course')
                                ->whereHas('branch', fn (Builder $b) => $b->where('is_active', true));

                            if ($branchFilterId !== null) {
                                $sc->where('branch_id', $branchFilterId);
                            }
                        })
                        ->orderByDesc('enrollment_date')
                        ->orderByDesc('id');
                },
                'enrollments.scheduledCourse:id,branch_id,course_id,start_date,end_date',
                'enrollments.scheduledCourse.branch:id,name',
                'enrollments.scheduledCourse.course:id,module_id,name,is_workshop',
                'enrollments.scheduledCourse.course.module:id,name',
                'enrollments.scheduledCourse.course.module.careers' => fn ($q) => $q->select(['careers.id', 'careers.name']),
                'enrollments.scheduledCourse.schedules' => fn ($q) => $q->select(['id', 'scheduled_course_id', 'classroom_id', 'day_of_week', 'start_time', 'end_time'])->orderBy('id'),
                'enrollments.scheduledCourse.schedules.classroom:id,name',
            ])
            ->orderByDesc('id');

        if ($branchFilterId !== null) {
            $query->where(function (Builder $q) use ($branchFilterId): void {
                $q->whereHas('enrollments.scheduledCourse', fn (Builder $sc) => $sc->where('branch_id', $branchFilterId))
                    ->orWhereHas('studentCareers', fn (Builder $sc) => $sc->where('branch_id', $branchFilterId))
                    ->orWhere(fn (Builder $unassigned) => $unassigned->whereDoesntHave('enrollments')->whereDoesntHave('studentCareers'));
            });
        }

        return $query->get();
    }

    private function requireStaff(Request $request): Staff
    {
        $staff = $request->user()?->staff;
        abort_if($staff === null, 403, 'Acceso restringido únicamente a personal administrativo (Staff).');

        return $staff;
    }
}
