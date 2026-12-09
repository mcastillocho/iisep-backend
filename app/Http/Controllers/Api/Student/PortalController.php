<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Student;

use App\Enums\AttendanceStatus;
use App\Enums\EnrollmentStatus;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\Student\StoreStudentEnrollmentRequest;
use App\Http\Requests\Api\Student\UpdateStudentEnrollmentRequest;
use App\Http\Resources\Portal\PortalAttendanceResource;
use App\Http\Resources\Portal\PortalEnrollmentResource;
use App\Models\Enrollment;
use App\Models\ScheduledCourse;
use App\Models\Student;
use App\Services\AttendanceService;
use App\Services\EnrollmentService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;

class PortalController extends Controller
{
    public function __construct(
        private readonly EnrollmentService $enrollments,
        private readonly AttendanceService $attendances,
    ) {}

    /**
     * Lista los cursos/matrículas propios del estudiante autenticado con horarios y resumen de asistencias.
     */
    public function courses(Request $request): JsonResponse
    {
        $student = $this->requireStudent($request);

        $validated = $request->validate([
            'status' => ['nullable', Rule::enum(EnrollmentStatus::class)],
            'search' => ['nullable', 'string', 'max:120'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $query = $this->baseEnrollmentQuery($student->id);

        if (isset($validated['status'])) {
            $query->where('status', (string) $validated['status']);
        }

        $search = isset($validated['search']) ? trim((string) $validated['search']) : '';
        if ($search !== '') {
            $like = '%'.mb_strtolower($search).'%';
            $query->whereHas('scheduledCourse', function (Builder $sc) use ($like): void {
                $sc->whereHas('course', function (Builder $c) use ($like): void {
                    $c->whereRaw('LOWER(name) LIKE ?', [$like])
                        ->orWhereHas('module', fn (Builder $m) => $m->whereRaw('LOWER(name) LIKE ?', [$like]));
                })
                    ->orWhereHas('branch', fn (Builder $b) => $b->whereRaw('LOWER(name) LIKE ?', [$like]));
            });
        }

        $query->orderByDesc('enrollment_date')->orderByDesc('id');
        $summariesByCourse = $this->attendances->summarizeByStudentCourses($student->id);

        $mapEnrollment = static fn (Enrollment $enrollment): array => (new PortalEnrollmentResource(
            resource: $enrollment,
            canManage: $student->guardian_id === null && $enrollment->guardian_id === null,
            attendanceSummary: $summariesByCourse[$enrollment->scheduled_course_id] ?? self::emptyAttendanceSummary(),
        ))->toArray($request);

        if (isset($validated['per_page'])) {
            $paginator = $query->paginate((int) $validated['per_page']);

            return response()->json([
                'can_self_enroll' => $student->guardian_id === null,
                'data' => array_values(array_map($mapEnrollment, $paginator->items())),
                'meta' => [
                    'current_page' => $paginator->currentPage(),
                    'last_page' => $paginator->lastPage(),
                    'per_page' => $paginator->perPage(),
                    'total' => $paginator->total(),
                ],
            ]);
        }

        return response()->json([
            'can_self_enroll' => $student->guardian_id === null,
            'data' => array_values($query->get()->map($mapEnrollment)->all()),
        ]);
    }

    /**
     * Devuelve el detalle de una matrícula propia con sus horarios e historial de asistencias en ese curso.
     */
    public function showCourse(Request $request, Enrollment $enrollment): JsonResponse
    {
        $student = $this->requireStudent($request);
        abort_if(
            $enrollment->student_id !== $student->id,
            403,
            'No tienes permisos para consultar matrículas de otro estudiante.'
        );

        $loaded = $this->baseEnrollmentQuery($student->id)
            ->whereKey($enrollment->id)
            ->firstOrFail();

        $attendanceQuery = $this->attendances->queryStudentAttendances(
            studentId: $student->id,
            scheduledCourseId: $loaded->scheduled_course_id,
        );

        $summary = $this->attendances->summarizeAttendanceQuery($attendanceQuery);
        $records = $attendanceQuery->get();

        return response()->json([
            'data' => (new PortalEnrollmentResource(
                resource: $loaded,
                canManage: $student->guardian_id === null && $loaded->guardian_id === null,
                attendanceSummary: $summary,
                attendances: $records,
            ))->resolve($request),
        ]);
    }

    /**
     * Devuelve el historial global de asistencias del estudiante autenticado con resumen y filtros.
     */
    public function attendances(Request $request): JsonResponse
    {
        $student = $this->requireStudent($request);

        $validated = $request->validate([
            'scheduled_course_id' => ['nullable', 'integer'],
            'status' => ['nullable', Rule::enum(AttendanceStatus::class)],
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $query = $this->attendances->queryStudentAttendances(
            studentId: $student->id,
            scheduledCourseId: isset($validated['scheduled_course_id']) ? (int) $validated['scheduled_course_id'] : null,
            status: isset($validated['status']) ? (string) $validated['status'] : null,
            from: isset($validated['from']) ? (string) $validated['from'] : null,
            to: isset($validated['to']) ? (string) $validated['to'] : null,
        );

        $summary = $this->attendances->summarizeAttendanceQuery($query);

        if (isset($validated['per_page'])) {
            $paginator = $query->paginate((int) $validated['per_page']);

            return response()->json([
                'summary' => $summary,
                'data' => PortalAttendanceResource::collection($paginator->items())->resolve($request),
                'meta' => [
                    'current_page' => $paginator->currentPage(),
                    'last_page' => $paginator->lastPage(),
                    'per_page' => $paginator->perPage(),
                    'total' => $paginator->total(),
                ],
            ]);
        }

        return response()->json([
            'summary' => $summary,
            'data' => PortalAttendanceResource::collection($query->get())->resolve($request),
        ]);
    }

    /**
     * Registra una preinscripción propia (solo estudiantes SIN apoderado asignado).
     */
    public function storeEnrollment(StoreStudentEnrollmentRequest $request): JsonResponse
    {
        $student = $this->requireStudent($request);
        $todayInPeru = Carbon::now('America/Lima')->toDateString();
        $validated = $request->validated();

        $scheduledCourse = ScheduledCourse::query()
            ->select(['id', 'branch_id', 'course_id', 'teacher_id', 'start_date', 'end_date'])
            ->with([
                'branch:id,name,is_active',
                'course:id,module_id,name,is_workshop',
                'schedules:id,scheduled_course_id,classroom_id',
                'schedules.classroom:id,name,capacity',
            ])
            ->findOrFail((int) $validated['scheduled_course_id']);

        [$enrollment, $wasReactivated] = $this->enrollments->preEnrollForPortal(
            student: $student,
            scheduledCourse: $scheduledCourse,
            guardianId: null,
            notes: $validated['notes'] ?? null,
            todayInPeru: $todayInPeru,
        );

        $loaded = $this->baseEnrollmentQuery($student->id)
            ->whereKey($enrollment->id)
            ->firstOrFail();

        return response()->json([
            'message' => $wasReactivated
                ? 'Preinscripción reactivada correctamente.'
                : 'Preinscripción registrada correctamente.',
            'data' => (new PortalEnrollmentResource(
                resource: $loaded,
                canManage: true,
                attendanceSummary: self::emptyAttendanceSummary(),
            ))->resolve($request),
        ], $wasReactivated ? 200 : 201);
    }

    /**
     * Modifica una preinscripción propia sin apoderado (cambio de curso aperturado y/o anotaciones).
     */
    public function updateEnrollment(UpdateStudentEnrollmentRequest $request, Enrollment $enrollment): JsonResponse
    {
        $student = $this->requireStudent($request);
        $todayInPeru = Carbon::now('America/Lima')->toDateString();
        $validated = $request->validated();

        $targetScheduledCourse = null;
        if (isset($validated['scheduled_course_id'])) {
            $targetScheduledCourse = ScheduledCourse::query()
                ->select(['id', 'branch_id', 'course_id', 'teacher_id', 'start_date', 'end_date'])
                ->with([
                    'branch:id,name,is_active',
                    'course:id,module_id,name,is_workshop',
                    'schedules:id,scheduled_course_id,classroom_id',
                    'schedules.classroom:id,name,capacity',
                ])
                ->findOrFail((int) $validated['scheduled_course_id']);
        }

        $updated = $this->enrollments->updatePortalPreEnrollment(
            enrollment: $enrollment,
            targetScheduledCourse: $targetScheduledCourse,
            hasNotes: array_key_exists('notes', $validated),
            notes: $validated['notes'] ?? null,
            todayInPeru: $todayInPeru,
        );

        $loaded = $this->baseEnrollmentQuery($student->id)
            ->whereKey($updated->id)
            ->firstOrFail();

        return response()->json([
            'message' => 'Preinscripción actualizada correctamente.',
            'data' => (new PortalEnrollmentResource(
                resource: $loaded,
                canManage: true,
                attendanceSummary: self::emptyAttendanceSummary(),
            ))->resolve($request),
        ]);
    }

    /**
     * Anula una preinscripción propia sin apoderado (pasa a estado `anulado` liberando la vacante).
     */
    public function cancelEnrollment(Request $request, Enrollment $enrollment): JsonResponse
    {
        $student = $this->requireStudent($request);
        abort_if(
            $student->guardian_id !== null
                || $enrollment->student_id !== $student->id
                || $enrollment->guardian_id !== null,
            403,
            'No tienes permisos para anular esta matrícula.'
        );

        $validated = $request->validate([
            'notes' => ['sometimes', 'nullable', 'string', 'max:1000'],
        ]);

        $cancelled = $this->enrollments->cancelPortalPreEnrollment(
            enrollment: $enrollment,
            hasNotes: array_key_exists('notes', $validated),
            notes: $validated['notes'] ?? null,
        );

        $loaded = $this->baseEnrollmentQuery($student->id)
            ->whereKey($cancelled->id)
            ->firstOrFail();

        return response()->json([
            'message' => 'Preinscripción anulada correctamente.',
            'data' => (new PortalEnrollmentResource(
                resource: $loaded,
                canManage: false,
                attendanceSummary: self::emptyAttendanceSummary(),
            ))->resolve($request),
        ]);
    }

    private function requireStudent(Request $request): Student
    {
        $student = $request->user()?->student;
        abort_if(! $student instanceof Student, 403, 'Acceso restringido a estudiantes registrados.');

        return $student;
    }

    /**
     * @return Builder<Enrollment>
     */
    private function baseEnrollmentQuery(int $studentId): Builder
    {
        return Enrollment::query()
            ->select([
                'id',
                'scheduled_course_id',
                'student_id',
                'student_career_id',
                'module_id',
                'guardian_id',
                'enrollment_date',
                'status',
                'notes',
            ])
            ->where('student_id', $studentId)
            ->with([
                'scheduledCourse' => fn ($q) => $q->withTrashed()->select(['id', 'branch_id', 'course_id', 'teacher_id', 'start_date', 'end_date']),
                'scheduledCourse.branch' => fn ($q) => $q->withTrashed()->select(['id', 'name']),
                'scheduledCourse.course' => fn ($q) => $q->withTrashed()->select(['id', 'module_id', 'name', 'is_workshop']),
                'scheduledCourse.course.module' => fn ($q) => $q->withTrashed()->select(['id', 'name']),
                'scheduledCourse.teacher' => fn ($q) => $q->withTrashed()->select(['id', 'user_id']),
                'scheduledCourse.teacher.user' => fn ($q) => $q->withTrashed()->select(['id', 'first_name', 'paternal_surname', 'maternal_surname']),
                'scheduledCourse.schedules' => fn ($q) => $q->select(['id', 'scheduled_course_id', 'classroom_id', 'day_of_week', 'start_time', 'end_time'])
                    ->orderBy('day_of_week')
                    ->orderBy('start_time'),
                'scheduledCourse.schedules.classroom' => fn ($q) => $q->withTrashed()->select(['id', 'name']),
            ]);
    }

    /**
     * @return array{total: int, presente: int, tardanza: int, falta: int, justificado: int}
     */
    private static function emptyAttendanceSummary(): array
    {
        return [
            'total' => 0,
            'presente' => 0,
            'tardanza' => 0,
            'falta' => 0,
            'justificado' => 0,
        ];
    }
}
