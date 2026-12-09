<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Teacher;

use App\Enums\EnrollmentStatus;
use App\Http\Controllers\Controller;
use App\Http\Resources\Admin\ScheduledCourseResource;
use App\Http\Resources\Teacher\TeacherCourseDetailResource;
use App\Models\ScheduledCourse;
use App\Models\Teacher;
use App\Services\AttendanceService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;

class CourseController extends Controller
{
    public function __construct(
        private readonly AttendanceService $attendances,
    ) {}

    /**
     * Lista únicamente los cursos aperturados asignados al docente autenticado.
     */
    public function index(Request $request): JsonResponse
    {
        $teacher = $this->requireTeacher($request);
        $todayInPeru = Carbon::now('America/Lima')->toDateString();

        $validated = $request->validate([
            'status' => ['nullable', 'string', Rule::in(['all', 'vigente', 'programado', 'finalizado'])],
            'search' => ['nullable', 'string', 'max:120'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $statusFilter = isset($validated['status']) ? (string) $validated['status'] : 'all';
        $search = isset($validated['search']) ? trim((string) $validated['search']) : '';

        $query = ScheduledCourse::query()
            ->select(['id', 'branch_id', 'course_id', 'teacher_id', 'start_date', 'end_date'])
            ->where('teacher_id', $teacher->id)
            ->whereHas('branch', fn (Builder $b) => $b->where('is_active', true))
            ->whereHas('course')
            ->with([
                'branch:id,name',
                'course:id,module_id,name,is_workshop',
                'course.module:id,name',
                'teacher:id,user_id',
                'teacher.user:id,first_name,paternal_surname,maternal_surname',
                'schedules' => fn ($q) => $q->select(['id', 'scheduled_course_id', 'classroom_id', 'day_of_week', 'start_time', 'end_time'])
                    ->orderBy('day_of_week')
                    ->orderBy('start_time'),
                'schedules.classroom:id,name,capacity',
            ])
            ->withCount([
                'enrollments' => fn (Builder $q) => $q->whereIn('status', [
                    EnrollmentStatus::ACTIVO->value,
                    EnrollmentStatus::PREINSCRITO->value,
                ]),
            ]);

        if ($statusFilter === 'vigente') {
            $query->whereDate('start_date', '<=', $todayInPeru)
                ->whereDate('end_date', '>=', $todayInPeru);
        } elseif ($statusFilter === 'programado') {
            $query->whereDate('start_date', '>', $todayInPeru);
        } elseif ($statusFilter === 'finalizado') {
            $query->whereDate('end_date', '<', $todayInPeru);
        }

        if ($search !== '') {
            $like = '%'.mb_strtolower($search).'%';
            $query->where(function (Builder $q) use ($like): void {
                $q->whereHas('course', function (Builder $courseQuery) use ($like): void {
                    $courseQuery->whereRaw('LOWER(name) LIKE ?', [$like])
                        ->orWhereHas('module', fn (Builder $mod) => $mod->whereRaw('LOWER(name) LIKE ?', [$like]));
                })
                    ->orWhereHas('branch', fn (Builder $branch) => $branch->whereRaw('LOWER(name) LIKE ?', [$like]))
                    ->orWhereHas('schedules.classroom', fn (Builder $room) => $room->whereRaw('LOWER(name) LIKE ?', [$like]));
            });
        }

        $query->orderByDesc('start_date')->orderByDesc('id');

        if (isset($validated['per_page'])) {
            $paginator = $query->paginate((int) $validated['per_page']);

            return response()->json([
                'data' => ScheduledCourseResource::collection($paginator->items())->resolve($request),
                'meta' => [
                    'current_page' => $paginator->currentPage(),
                    'last_page' => $paginator->lastPage(),
                    'per_page' => $paginator->perPage(),
                    'total' => $paginator->total(),
                ],
            ]);
        }

        return response()->json([
            'data' => ScheduledCourseResource::collection($query->get())->resolve($request),
        ]);
    }

    /**
     * Devuelve el detalle de un curso del docente junto con su nómina de estudiantes y resumen acumulado de asistencia.
     */
    public function show(Request $request, ScheduledCourse $scheduledCourse): JsonResponse
    {
        $teacher = $this->requireTeacher($request);
        abort_if(
            $scheduledCourse->teacher_id !== $teacher->id,
            403,
            'No tienes permisos para consultar cursos asignados a otro docente.'
        );

        $todayInPeru = Carbon::now('America/Lima')->toDateString();

        $loaded = ScheduledCourse::query()
            ->select(['id', 'branch_id', 'course_id', 'teacher_id', 'start_date', 'end_date'])
            ->whereKey($scheduledCourse->id)
            ->with([
                'branch:id,name',
                'course:id,module_id,name,is_workshop',
                'course.module:id,name',
                'teacher:id,user_id',
                'teacher.user:id,first_name,paternal_surname,maternal_surname',
                'schedules' => fn ($q) => $q->select(['id', 'scheduled_course_id', 'classroom_id', 'day_of_week', 'start_time', 'end_time'])
                    ->orderBy('day_of_week')
                    ->orderBy('start_time'),
                'schedules.classroom:id,name,capacity',
                'enrollments' => fn ($q) => $q->select(['id', 'scheduled_course_id', 'student_id', 'enrollment_date', 'status'])
                    ->whereIn('status', [EnrollmentStatus::ACTIVO->value, EnrollmentStatus::PREINSCRITO->value])
                    ->whereHas('student')
                    ->orderBy('id'),
                'enrollments.student:id,user_id',
                'enrollments.student.user:id,first_name,paternal_surname,maternal_surname,document,email,phone',
            ])
            ->withCount([
                'enrollments' => fn (Builder $q) => $q->whereIn('status', [
                    EnrollmentStatus::ACTIVO->value,
                    EnrollmentStatus::PREINSCRITO->value,
                ]),
            ])
            ->firstOrFail();

        $attendanceSummaries = $this->attendances->summarizeByCourseStudents($scheduledCourse->id);

        return response()->json([
            'data' => (new TeacherCourseDetailResource($loaded, $attendanceSummaries, $todayInPeru))->resolve($request),
        ]);
    }

    private function requireTeacher(Request $request): Teacher
    {
        $teacher = $request->user()?->teacher;
        abort_if(! $teacher instanceof Teacher, 403, 'Acceso restringido al personal docente.');

        return $teacher;
    }
}
