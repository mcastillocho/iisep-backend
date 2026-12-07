<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Admin;

use App\Enums\EnrollmentStatus;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\Admin\ScheduledCourse\StoreScheduledCourseRequest;
use App\Http\Requests\Api\Admin\ScheduledCourse\UpdateScheduledCourseRequest;
use App\Http\Resources\Admin\ScheduledCourseResource;
use App\Models\ScheduledCourse;
use App\Models\Staff;
use App\Services\ScheduledCourseService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;

class ScheduledCourseController extends Controller
{
    public function __construct(
        private readonly ScheduledCourseService $scheduledCourses,
    ) {}

    /**
     * Lista cursos aperturados con filtros por sede, curso, docente, estado y paginación opcional.
     */
    public function index(Request $request): JsonResponse
    {
        $staff = $this->requireStaff($request);
        $todayInPeru = Carbon::now('America/Lima')->toDateString();

        $validated = $request->validate([
            'branch_id' => ['nullable', 'integer', Rule::exists('branches', 'id')->whereNull('deleted_at')->where('is_active', true)],
            'course_id' => ['nullable', 'integer', Rule::exists('courses', 'id')->whereNull('deleted_at')],
            'teacher_id' => ['nullable', 'integer', Rule::exists('teachers', 'id')->whereNull('deleted_at')],
            'status' => ['nullable', 'string', Rule::in(['vigente', 'programado', 'finalizado'])],
            'search' => ['nullable', 'string', 'max:120'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $requestedBranchId = isset($validated['branch_id']) ? (int) $validated['branch_id'] : null;

        if (! $staff->isAdmin()) {
            if ($staff->branch_id === null) {
                return response()->json(['data' => []]);
            }
            if ($requestedBranchId !== null && $requestedBranchId !== $staff->branch_id) {
                abort(403, 'No tienes permisos para consultar aperturas de otra sede.');
            }
            $branchFilterId = $staff->branch_id;
        } else {
            $branchFilterId = $requestedBranchId;
        }

        $query = $this->applyBaseRelations(ScheduledCourse::query())
            ->whereHas('branch', fn (Builder $q) => $q->where('is_active', true))
            ->whereHas('course');

        if ($branchFilterId !== null) {
            $query->where('branch_id', $branchFilterId);
        }

        if (isset($validated['course_id'])) {
            $query->where('course_id', (int) $validated['course_id']);
        }

        if (isset($validated['teacher_id'])) {
            $query->where('teacher_id', (int) $validated['teacher_id']);
        }

        if (isset($validated['status'])) {
            match ((string) $validated['status']) {
                'vigente' => $query->whereDate('start_date', '<=', $todayInPeru)->whereDate('end_date', '>=', $todayInPeru),
                'programado' => $query->whereDate('start_date', '>', $todayInPeru),
                'finalizado' => $query->whereDate('end_date', '<', $todayInPeru),
                default => null,
            };
        }

        $search = isset($validated['search']) ? trim((string) $validated['search']) : '';
        if ($search !== '') {
            $like = '%'.mb_strtolower($search).'%';
            $query->where(function (Builder $q) use ($like): void {
                $q->whereHas('course', fn (Builder $c) => $c->whereRaw('LOWER(name) LIKE ?', [$like]))
                    ->orWhereHas('teacher.user', function (Builder $u) use ($like): void {
                        $u->whereRaw('LOWER(first_name) LIKE ?', [$like])
                            ->orWhereRaw('LOWER(paternal_surname) LIKE ?', [$like]);
                    })
                    ->orWhereHas('schedules.classroom', fn (Builder $r) => $r->whereRaw('LOWER(name) LIKE ?', [$like]));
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
     * Devuelve el detalle de un curso aperturado.
     */
    public function show(Request $request, ScheduledCourse $scheduledCourse): JsonResponse
    {
        $staff = $this->requireStaff($request);
        abort_if(
            ! $staff->isAdmin() && $staff->branch_id !== $scheduledCourse->branch_id,
            403,
            'No tienes permisos para consultar aperturas de otra sede.'
        );

        $loaded = $this->applyBaseRelations(
            ScheduledCourse::query()->whereKey($scheduledCourse->id)
        )->firstOrFail();

        return response()->json([
            'data' => (new ScheduledCourseResource($loaded))->resolve($request),
        ]);
    }

    /**
     * Apertura un nuevo curso con horarios multi-día (Admin o Coord de la sede).
     */
    public function store(StoreScheduledCourseRequest $request): JsonResponse
    {
        $validated = $request->validated();

        /** @var list<string> $days */
        $days = array_values(array_map('strval', $validated['days']));

        $scheduledCourse = $this->scheduledCourses->createOpening(
            branchId: $request->effectiveBranchId(),
            courseId: (int) $validated['course_id'],
            classroomId: (int) $validated['classroom_id'],
            teacherId: isset($validated['teacher_id']) ? (int) $validated['teacher_id'] : null,
            startDateInput: (string) $validated['start_date'],
            days: $days,
            startTimeInput: (string) $validated['start_time'],
            endTimeInput: (string) $validated['end_time'],
        );

        $loaded = $this->applyBaseRelations(
            ScheduledCourse::query()->whereKey($scheduledCourse->id)
        )->firstOrFail();

        return response()->json([
            'message' => 'Curso aperturado exitosamente en la sede y aula asignada.',
            'data' => (new ScheduledCourseResource($loaded))->resolve($request),
        ], 201);
    }

    /**
     * Actualiza una apertura de curso y recrea sus horarios en transacción (Admin o Coord sede).
     */
    public function update(UpdateScheduledCourseRequest $request, ScheduledCourse $scheduledCourse): JsonResponse
    {
        $validated = $request->validated();

        /** @var list<string> $days */
        $days = array_values(array_map('strval', $validated['days']));

        $this->scheduledCourses->updateOpening(
            scheduledCourse: $scheduledCourse,
            targetBranchId: $request->targetBranchId(),
            targetCourseId: (int) $validated['course_id'],
            targetClassroomId: (int) $validated['classroom_id'],
            teacherId: isset($validated['teacher_id']) ? (int) $validated['teacher_id'] : null,
            startDateInput: (string) $validated['start_date'],
            days: $days,
            startTimeInput: (string) $validated['start_time'],
            endTimeInput: (string) $validated['end_time'],
        );

        $loaded = $this->applyBaseRelations(
            ScheduledCourse::query()->whereKey($scheduledCourse->id)
        )->firstOrFail();

        return response()->json([
            'message' => 'Apertura de curso y horario actualizados correctamente.',
            'data' => (new ScheduledCourseResource($loaded))->resolve($request),
        ]);
    }

    /**
     * Elimina lógicamente una apertura si no tiene matrículas ni asistencias (Admin o Coord sede).
     */
    public function destroy(Request $request, ScheduledCourse $scheduledCourse): JsonResponse
    {
        $staff = $this->requireStaff($request);
        abort_if(
            ! $staff->isAdmin() && ! $staff->isCoordinador($scheduledCourse->branch_id),
            403,
            'Solo Coordinación de la sede o Dirección General pueden eliminar cursos aperturados.'
        );

        $this->scheduledCourses->deleteOpening($scheduledCourse);

        return response()->json([
            'message' => 'Curso aperturado eliminado correctamente.',
        ]);
    }

    /**
     * @param  Builder<ScheduledCourse>  $query
     * @return Builder<ScheduledCourse>
     */
    private function applyBaseRelations(Builder $query): Builder
    {
        return $query
            ->select(['id', 'branch_id', 'course_id', 'teacher_id', 'start_date', 'end_date'])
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
    }

    private function requireStaff(Request $request): Staff
    {
        $staff = $request->user()?->staff;
        abort_if(! $staff instanceof Staff, 403, 'Acceso restringido al personal administrativo.');

        return $staff;
    }
}
