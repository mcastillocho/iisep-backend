<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Admin;

use App\Enums\AttendanceStatus;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\Admin\Attendance\StoreAttendanceRequest;
use App\Http\Requests\Api\Admin\Attendance\StoreAttendanceRosterRequest;
use App\Http\Requests\Api\Admin\Attendance\UpdateAttendanceRequest;
use App\Http\Resources\Admin\AttendanceResource;
use App\Http\Resources\Admin\AttendanceSessionResource;
use App\Http\Resources\Admin\AttendanceStudentLookupResource;
use App\Models\Attendance;
use App\Models\ScheduledCourse;
use App\Models\Staff;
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
     * Lista las sesiones vigentes para una fecha con su resumen y nómina ligera.
     */
    public function sessions(Request $request): JsonResponse
    {
        $staff = $this->requireStaff($request);
        $nowInPeru = Carbon::now('America/Lima');

        $validated = $request->validate([
            'date' => ['nullable', 'date_format:Y-m-d'],
            'branch_id' => ['nullable', 'integer', Rule::exists('branches', 'id')->whereNull('deleted_at')->where('is_active', true)],
            'status' => ['nullable', 'string', Rule::in(['all', 'en_curso', 'hoy'])],
            'search' => ['nullable', 'string', 'max:120'],
        ]);

        $targetDate = isset($validated['date']) ? (string) $validated['date'] : $nowInPeru->toDateString();
        $statusFilter = isset($validated['status']) ? (string) $validated['status'] : 'all';
        $search = isset($validated['search']) ? trim((string) $validated['search']) : '';
        $requestedBranchId = isset($validated['branch_id']) ? (int) $validated['branch_id'] : null;

        if (! $staff->isAdmin()) {
            if ($staff->branch_id === null) {
                return response()->json([
                    'date' => $targetDate,
                    'data' => [],
                ]);
            }

            if ($requestedBranchId !== null && $requestedBranchId !== $staff->branch_id) {
                abort(403, 'No tienes permisos para consultar sesiones de otra sede.');
            }

            $branchFilterId = $staff->branch_id;
        } else {
            $branchFilterId = $requestedBranchId;
        }

        $sessions = $this->attendances
            ->querySessionsForDate($targetDate, $branchFilterId, $search)
            ->map(fn (ScheduledCourse $scheduledCourse): array => (new AttendanceSessionResource($scheduledCourse, $targetDate, $nowInPeru))->toArray($request));

        if ($statusFilter === 'en_curso') {
            $sessions = $sessions->filter(fn (array $item): bool => (bool) $item['is_currently_active']);
        } elseif ($statusFilter === 'hoy') {
            $sessions = $sessions->filter(fn (array $item): bool => (bool) $item['is_today']);
        }

        $sorted = $sessions
            ->sort(function (array $a, array $b): int {
                $activeCmp = ((int) $b['is_currently_active']) <=> ((int) $a['is_currently_active']);
                if ($activeCmp !== 0) {
                    return $activeCmp;
                }

                $todayCmp = ((int) $b['is_today']) <=> ((int) $a['is_today']);
                if ($todayCmp !== 0) {
                    return $todayCmp;
                }

                $timeA = $a['start_time'] ?? '99:99';
                $timeB = $b['start_time'] ?? '99:99';
                $timeCmp = strcmp((string) $timeA, (string) $timeB);
                if ($timeCmp !== 0) {
                    return $timeCmp;
                }

                return ((int) $a['id']) <=> ((int) $b['id']);
            })
            ->values()
            ->all();

        return response()->json([
            'date' => $targetDate,
            'data' => $sorted,
        ]);
    }

    /**
     * Obtiene el detalle de una sesión y su nómina de estudiantes para una fecha.
     */
    public function roster(Request $request, ScheduledCourse $scheduledCourse): JsonResponse
    {
        $staff = $this->requireStaff($request);
        $this->authorizeBranchAccess($staff, $scheduledCourse->branch_id);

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
     * Busca un estudiante por documento (solo lectura) con sus matrículas vigentes y asistencias del día.
     */
    public function searchByDni(Request $request): JsonResponse
    {
        $this->requireStaff($request);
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
     * Registra o actualiza (upsert) la asistencia de un estudiante en una sesión para una fecha <= hoy.
     */
    public function store(StoreAttendanceRequest $request): JsonResponse
    {
        $staff = $this->requireStaff($request);
        /** @var User $user */
        $user = $request->user();
        $nowInPeru = Carbon::now('America/Lima');
        $validated = $request->validated();

        $scheduledCourse = ScheduledCourse::query()
            ->select(['id', 'branch_id'])
            ->findOrFail((int) $validated['scheduled_course_id']);

        $this->authorizeBranchAccess($staff, $scheduledCourse->branch_id);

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
     * Guarda en lote la nómina de asistencia de una sesión para una fecha <= hoy.
     */
    public function storeRoster(StoreAttendanceRosterRequest $request): JsonResponse
    {
        $staff = $this->requireStaff($request);
        /** @var User $user */
        $user = $request->user();
        $nowInPeru = Carbon::now('America/Lima');
        $validated = $request->validated();

        $scheduledCourse = ScheduledCourse::query()
            ->select(['id', 'branch_id'])
            ->findOrFail((int) $validated['scheduled_course_id']);

        $this->authorizeBranchAccess($staff, $scheduledCourse->branch_id);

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
     * Actualiza el estado o notas de un registro de asistencia existente.
     */
    public function update(UpdateAttendanceRequest $request, Attendance $attendance): JsonResponse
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

    private function requireStaff(Request $request): Staff
    {
        $staff = $request->user()?->staff;
        abort_if(! $staff instanceof Staff, 403, 'Acceso restringido al personal administrativo.');

        return $staff;
    }

    private function authorizeBranchAccess(Staff $staff, int $branchId): void
    {
        abort_if(
            ! $staff->isAdmin() && $staff->branch_id !== $branchId,
            403,
            'No tienes permisos para gestionar asistencias de otra sede.'
        );
    }
}
