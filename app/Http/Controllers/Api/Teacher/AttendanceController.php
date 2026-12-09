<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Teacher;

use App\Enums\AttendanceStatus;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\Teacher\Attendance\StoreTeacherAttendanceRequest;
use App\Http\Requests\Api\Teacher\Attendance\StoreTeacherAttendanceRosterRequest;
use App\Http\Requests\Api\Teacher\Attendance\UpdateTeacherAttendanceRequest;
use App\Http\Resources\Admin\AttendanceResource;
use App\Http\Resources\Admin\AttendanceSessionResource;
use App\Http\Resources\Admin\AttendanceStudentLookupResource;
use App\Models\Attendance;
use App\Models\ScheduledCourse;
use App\Models\Teacher;
use App\Models\User;
use App\Services\AttendanceService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;

class AttendanceController extends Controller
{
    public function __construct(
        private readonly AttendanceService $attendances,
    ) {}

    /**
     * Lista las sesiones vigentes del docente autenticado para una fecha.
     */
    public function sessions(Request $request): JsonResponse
    {
        $teacher = $this->requireTeacher($request);
        $nowInPeru = Carbon::now('America/Lima');

        $validated = $request->validate([
            'date' => ['nullable', 'date_format:Y-m-d'],
            'status' => ['nullable', 'string', Rule::in(['all', 'en_curso', 'hoy'])],
            'search' => ['nullable', 'string', 'max:120'],
        ]);

        $targetDate = isset($validated['date']) ? (string) $validated['date'] : $nowInPeru->toDateString();
        $statusFilter = isset($validated['status']) ? (string) $validated['status'] : 'all';
        $search = isset($validated['search']) ? trim((string) $validated['search']) : '';

        $sessions = array_values(
            $this->attendances
                ->querySessionsForDate($targetDate, null, $search, $teacher->id)
                ->map(fn (ScheduledCourse $scheduledCourse): array => (new AttendanceSessionResource($scheduledCourse, $targetDate, $nowInPeru))->toArray($request))
                ->all()
        );

        $sorted = $this->attendances->filterAndSortSessionPayloads($sessions, $statusFilter);

        return response()->json([
            'date' => $targetDate,
            'data' => $sorted,
        ]);
    }

    /**
     * Obtiene el detalle de una sesión asignada al docente y su nómina para una fecha.
     */
    public function roster(Request $request, ScheduledCourse $scheduledCourse): JsonResponse
    {
        $teacher = $this->requireTeacher($request);
        $this->authorizeCourseOwnership($teacher, $scheduledCourse);

        $nowInPeru = Carbon::now('America/Lima');

        $validated = $request->validate([
            'date' => ['nullable', 'date_format:Y-m-d'],
        ]);

        $targetDate = isset($validated['date']) ? (string) $validated['date'] : $nowInPeru->toDateString();
        $loaded = $this->attendances->findSessionRoster($scheduledCourse->id, $targetDate);

        return response()->json([
            'date' => $targetDate,
            'data' => (new AttendanceSessionResource($loaded, $targetDate, $nowInPeru))->toArray($request),
        ]);
    }

    /**
     * Busca un estudiante por documento (solo lectura) para registrar asistencias cruzadas en sesiones del docente.
     */
    public function searchByDni(Request $request): JsonResponse
    {
        $this->requireTeacher($request);
        $nowInPeru = Carbon::now('America/Lima');

        $validated = $request->validate([
            'document' => ['required', 'string', 'min:6', 'max:20'],
            'date' => ['nullable', 'date_format:Y-m-d'],
        ]);

        $document = trim((string) $validated['document']);
        $targetDate = isset($validated['date']) ? (string) $validated['date'] : $nowInPeru->toDateString();
        $student = $this->attendances->findStudentByDocument($document, $targetDate);

        if ($student === null) {
            return response()->json([
                'found' => false,
                'date' => $targetDate,
                'data' => null,
            ]);
        }

        return response()->json([
            'found' => true,
            'date' => $targetDate,
            'data' => (new AttendanceStudentLookupResource($student))->toArray($request),
        ]);
    }

    /**
     * Registra o actualiza (upsert) una asistencia individual en un curso asignado al docente.
     */
    public function store(StoreTeacherAttendanceRequest $request): JsonResponse
    {
        $teacher = $this->requireTeacher($request);
        /** @var User $user */
        $user = $request->user();
        $nowInPeru = Carbon::now('America/Lima');
        $validated = $request->validated();

        $scheduledCourse = ScheduledCourse::query()
            ->select(['id', 'branch_id', 'teacher_id'])
            ->findOrFail((int) $validated['scheduled_course_id']);

        $this->authorizeCourseOwnership($teacher, $scheduledCourse);

        [$attendance, $wasCreated] = $this->attendances->recordSingle(
            scheduledCourse: $scheduledCourse,
            studentId: (int) $validated['student_id'],
            targetDate: isset($validated['date']) ? (string) $validated['date'] : $nowInPeru->toDateString(),
            status: AttendanceStatus::from((string) $validated['status']),
            originScheduledCourseId: isset($validated['origin_scheduled_course_id']) ? (int) $validated['origin_scheduled_course_id'] : null,
            notes: $validated['notes'] ?? null,
            actor: $user,
            nowInPeru: $nowInPeru,
        );

        return response()->json([
            'message' => $wasCreated
                ? 'Asistencia registrada correctamente.'
                : 'Asistencia actualizada correctamente.',
            'data' => (new AttendanceResource($attendance))->toArray($request),
        ], $wasCreated ? 201 : 200);
    }

    /**
     * Guarda en lote la nómina de asistencia de una sesión asignada al docente.
     */
    public function storeRoster(StoreTeacherAttendanceRosterRequest $request): JsonResponse
    {
        $teacher = $this->requireTeacher($request);
        /** @var User $user */
        $user = $request->user();
        $nowInPeru = Carbon::now('America/Lima');
        $validated = $request->validated();

        $scheduledCourse = ScheduledCourse::query()
            ->select(['id', 'branch_id', 'teacher_id'])
            ->findOrFail((int) $validated['scheduled_course_id']);

        $this->authorizeCourseOwnership($teacher, $scheduledCourse);

        /** @var list<array{student_id: int|string, status: string, origin_scheduled_course_id?: int|string|null, notes?: string|null}> $entries */
        $entries = $validated['entries'];

        $savedAttendances = $this->attendances->recordRoster(
            scheduledCourse: $scheduledCourse,
            targetDate: isset($validated['date']) ? (string) $validated['date'] : $nowInPeru->toDateString(),
            entries: $entries,
            actor: $user,
            nowInPeru: $nowInPeru,
        );

        return response()->json([
            'message' => 'Nómina de asistencia guardada correctamente.',
            'saved_count' => $savedAttendances->count(),
            'data' => AttendanceResource::collection($savedAttendances)->resolve($request),
        ]);
    }

    /**
     * Actualiza estado o notas de una asistencia perteneciente a un curso del docente.
     */
    public function update(UpdateTeacherAttendanceRequest $request, Attendance $attendance): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $validated = $request->validated();

        $updated = $this->attendances->updateAttendance(
            attendance: $attendance,
            status: AttendanceStatus::from((string) $validated['status']),
            hasNotes: array_key_exists('notes', $validated),
            notes: $validated['notes'] ?? null,
            actor: $user,
            nowInPeru: Carbon::now('America/Lima'),
        );

        return response()->json([
            'message' => 'Asistencia actualizada correctamente.',
            'data' => (new AttendanceResource($updated))->toArray($request),
        ]);
    }

    private function requireTeacher(Request $request): Teacher
    {
        $teacher = $request->user()?->teacher;
        abort_if(! $teacher instanceof Teacher, 403, 'Acceso restringido al personal docente.');

        return $teacher;
    }

    private function authorizeCourseOwnership(Teacher $teacher, ScheduledCourse $scheduledCourse): void
    {
        abort_if(
            $scheduledCourse->teacher_id !== $teacher->id,
            403,
            'No tienes permisos para gestionar asistencias de cursos asignados a otro docente.'
        );
    }
}
