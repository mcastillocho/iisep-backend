<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Guardian;

use App\Enums\AttendanceStatus;
use App\Enums\EnrollmentStatus;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\Guardian\StoreGuardianEnrollmentRequest;
use App\Http\Requests\Api\Guardian\UpdateGuardianEnrollmentRequest;
use App\Http\Resources\Portal\GuardianWardResource;
use App\Http\Resources\Portal\PortalAttendanceResource;
use App\Http\Resources\Portal\PortalEnrollmentResource;
use App\Models\Enrollment;
use App\Models\ScheduledCourse;
use App\Models\Student;
use App\Models\User;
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
     * Lista todos los estudiantes representados por el usuario autenticado como apoderado.
     */
    public function students(Request $request): JsonResponse
    {
        $user = $this->requireGuardian($request);

        $wards = Student::query()
            ->select(['id', 'user_id', 'guardian_id'])
            ->where(function (Builder $q) use ($user): void {
                $q->where('guardian_id', $user->id)
                    ->orWhereHas('enrollments', fn (Builder $enr) => $enr->where('guardian_id', $user->id));
            })
            ->whereHas('user')
            ->with([
                'user:id,first_name,paternal_surname,maternal_surname,document_type,document,birth_date,email,phone',
                'studentCareers' => fn ($q) => $q->select(['id', 'student_id', 'career_id', 'branch_id', 'admission_date', 'status'])
                    ->orderByDesc('admission_date'),
                'studentCareers.career:id,name',
                'studentCareers.branch:id,name',
            ])
            ->withCount([
                'enrollments as active_enrollments_count' => fn (Builder $q) => $q->where('status', EnrollmentStatus::ACTIVO->value),
                'enrollments as pre_enrollments_count' => fn (Builder $q) => $q->where('status', EnrollmentStatus::PREINSCRITO->value),
            ])
            ->orderBy('id')
            ->get();

        return response()->json([
            'data' => array_values(
                $wards->map(static fn (Student $ward): array => (new GuardianWardResource($ward, $user->id))->toArray($request))->all()
            ),
        ]);
    }

    /**
     * Devuelve el detalle de un estudiante representado junto con sus cursos/matrículas y resumen de asistencias.
     */
    public function showStudent(Request $request, Student $student): JsonResponse
    {
        $user = $this->requireGuardian($request);
        $this->authorizeWardView($user, $student);

        $isPrimaryGuardian = $student->guardian_id === $user->id;

        $loadedWard = Student::query()
            ->select(['id', 'user_id', 'guardian_id'])
            ->whereKey($student->id)
            ->with([
                'user:id,first_name,paternal_surname,maternal_surname,document_type,document,birth_date,email,phone',
                'studentCareers' => fn ($q) => $q->select(['id', 'student_id', 'career_id', 'branch_id', 'admission_date', 'status'])
                    ->orderByDesc('admission_date'),
                'studentCareers.career:id,name',
                'studentCareers.branch:id,name',
            ])
            ->withCount([
                'enrollments as active_enrollments_count' => fn (Builder $q) => $q->where('status', EnrollmentStatus::ACTIVO->value),
                'enrollments as pre_enrollments_count' => fn (Builder $q) => $q->where('status', EnrollmentStatus::PREINSCRITO->value),
            ])
            ->firstOrFail();

        $enrollmentsQuery = $this->baseEnrollmentQuery($student->id)
            ->orderByDesc('enrollment_date')
            ->orderByDesc('id');

        if (! $isPrimaryGuardian) {
            $enrollmentsQuery->where('guardian_id', $user->id);
        }

        $summariesByCourse = $this->attendances->summarizeByStudentCourses($student->id);

        $enrollmentsPayload = array_values(
            $enrollmentsQuery->get()->map(static fn (Enrollment $enrollment): array => (new PortalEnrollmentResource(
                resource: $enrollment,
                canManage: $isPrimaryGuardian || $enrollment->guardian_id === $user->id,
                attendanceSummary: $summariesByCourse[$enrollment->scheduled_course_id] ?? self::emptyAttendanceSummary(),
            ))->toArray($request))->all()
        );

        return response()->json([
            'data' => (new GuardianWardResource($loadedWard, $user->id, $enrollmentsPayload))->resolve($request),
        ]);
    }

    /**
     * Devuelve el historial de asistencias de un estudiante representado con resumen agregado y filtros.
     */
    public function studentAttendances(Request $request, Student $student): JsonResponse
    {
        $user = $this->requireGuardian($request);
        $this->authorizeWardView($user, $student);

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

        // Si el usuario solo fue apoderado de matrículas específicas, limitar la vista a esos cursos
        if ($student->guardian_id !== $user->id) {
            $allowedCourseIds = $student->enrollments()
                ->where('guardian_id', $user->id)
                ->pluck('scheduled_course_id')
                ->map(static fn ($id): int => (int) $id)
                ->all();

            $query->where(function (Builder $q) use ($allowedCourseIds): void {
                $q->whereIn('scheduled_course_id', $allowedCourseIds)
                    ->orWhereIn('origin_scheduled_course_id', $allowedCourseIds);
            });
        }

        $summary = $this->attendances->summarizeAttendanceQuery($query);

        if (isset($validated['per_page'])) {
            $paginator = $query->paginate((int) $validated['per_page']);

            return response()->json([
                'student_id' => $student->id,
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
            'student_id' => $student->id,
            'summary' => $summary,
            'data' => PortalAttendanceResource::collection($query->get())->resolve($request),
        ]);
    }

    /**
     * Preinscribe a un estudiante representado en un curso aperturado disponible (estado `preinscrito`).
     */
    public function storeEnrollment(StoreGuardianEnrollmentRequest $request, Student $student): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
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
            guardianId: $user->id,
            notes: $validated['notes'] ?? null,
            todayInPeru: $todayInPeru,
        );

        $loaded = $this->baseEnrollmentQuery($student->id)
            ->whereKey($enrollment->id)
            ->firstOrFail();

        return response()->json([
            'message' => $wasReactivated
                ? 'Preinscripción del representado reactivada correctamente.'
                : 'Preinscripción del representado registrada correctamente.',
            'data' => (new PortalEnrollmentResource(
                resource: $loaded,
                canManage: true,
                attendanceSummary: self::emptyAttendanceSummary(),
            ))->resolve($request),
        ], $wasReactivated ? 200 : 201);
    }

    /**
     * Modifica la preinscripción de un representado (cambio de curso aperturado y/o anotaciones).
     */
    public function updateEnrollment(UpdateGuardianEnrollmentRequest $request, Enrollment $enrollment): JsonResponse
    {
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

        $loaded = $this->baseEnrollmentQuery($updated->student_id)
            ->whereKey($updated->id)
            ->firstOrFail();

        return response()->json([
            'message' => 'Preinscripción del representado actualizada correctamente.',
            'data' => (new PortalEnrollmentResource(
                resource: $loaded,
                canManage: true,
                attendanceSummary: self::emptyAttendanceSummary(),
            ))->resolve($request),
        ]);
    }

    /**
     * Anula la preinscripción de un representado (transición a `anulado` liberando la vacante).
     */
    public function cancelEnrollment(Request $request, Enrollment $enrollment): JsonResponse
    {
        $user = $this->requireGuardian($request);
        $studentGuardianId = $enrollment->student()->withTrashed()->value('guardian_id');

        $hasAuthority = $enrollment->guardian_id === $user->id
            || ($studentGuardianId !== null && (int) $studentGuardianId === $user->id);

        abort_if(
            ! $hasAuthority,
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

        $loaded = $this->baseEnrollmentQuery($cancelled->student_id)
            ->whereKey($cancelled->id)
            ->firstOrFail();

        return response()->json([
            'message' => 'Preinscripción del representado anulada correctamente.',
            'data' => (new PortalEnrollmentResource(
                resource: $loaded,
                canManage: false,
                attendanceSummary: self::emptyAttendanceSummary(),
            ))->resolve($request),
        ]);
    }

    private function requireGuardian(Request $request): User
    {
        $user = $request->user();
        abort_if(! $user instanceof User || ! $user->isGuardian(), 403, 'Acceso restringido a apoderados con estudiantes vinculados.');

        return $user;
    }

    private function authorizeWardView(User $user, Student $student): void
    {
        $isPrimary = $student->guardian_id === $user->id;
        $hasEnrollmentLink = $isPrimary || $student->enrollments()->where('guardian_id', $user->id)->exists();

        abort_if(
            ! $hasEnrollmentLink,
            403,
            'No tienes permisos para consultar información de un estudiante que no representas.'
        );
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
