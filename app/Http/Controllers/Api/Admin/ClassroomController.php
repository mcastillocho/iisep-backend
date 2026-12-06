<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Http\Resources\Admin\ClassroomResource;
use App\Models\Classroom;
use App\Models\CourseSchedule;
use App\Models\Staff;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class ClassroomController extends Controller
{
    /**
     * Lista aulas activas con sede y conteo de horarios (filtros por sede, búsqueda y paginación opcional).
     */
    public function index(Request $request): JsonResponse
    {
        $staff = $this->requireStaff($request);

        $validated = $request->validate([
            'branch_id' => ['nullable', 'integer', Rule::exists('branches', 'id')->whereNull('deleted_at')->where('is_active', true)],
            'search' => ['nullable', 'string', 'max:120'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $requestedBranchId = isset($validated['branch_id']) ? (int) $validated['branch_id'] : null;

        if (! $staff->isAdmin()) {
            if ($staff->branch_id === null) {
                return response()->json(['data' => []]);
            }

            if ($requestedBranchId !== null && $requestedBranchId !== $staff->branch_id) {
                abort(403, 'No tienes permisos para consultar aulas de otra sede.');
            }

            $branchFilterId = $staff->branch_id;
        } else {
            $branchFilterId = $requestedBranchId;
        }

        $query = Classroom::query()
            ->select(['id', 'branch_id', 'name', 'capacity'])
            ->whereHas('branch', fn (Builder $q) => $q->where('is_active', true))
            ->with(['branch:id,name'])
            ->withCount('courseSchedules');

        if ($branchFilterId !== null) {
            $query->where('branch_id', $branchFilterId);
        }

        $search = isset($validated['search']) ? trim((string) $validated['search']) : '';
        if ($search !== '') {
            $like = '%'.mb_strtolower($search).'%';
            $query->whereRaw('LOWER(name) LIKE ?', [$like]);
        }

        $query->orderBy('branch_id')->orderBy('id');

        if (isset($validated['per_page'])) {
            $paginator = $query->paginate((int) $validated['per_page']);

            return response()->json([
                'data' => ClassroomResource::collection($paginator->items())->resolve($request),
                'meta' => [
                    'current_page' => $paginator->currentPage(),
                    'last_page' => $paginator->lastPage(),
                    'per_page' => $paginator->perPage(),
                    'total' => $paginator->total(),
                ],
            ]);
        }

        return response()->json([
            'data' => ClassroomResource::collection($query->get())->resolve($request),
        ]);
    }

    /**
     * Devuelve el detalle de un aula específica.
     */
    public function show(Request $request, Classroom $classroom): JsonResponse
    {
        $staff = $this->requireStaff($request);
        $this->authorizeBranchAccess($staff, $classroom->branch_id);

        $loaded = Classroom::query()
            ->select(['id', 'branch_id', 'name', 'capacity'])
            ->whereKey($classroom->id)
            ->with(['branch:id,name'])
            ->withCount('courseSchedules')
            ->firstOrFail();

        return response()->json([
            'data' => (new ClassroomResource($loaded))->resolve($request),
        ]);
    }

    /**
     * Devuelve los horarios programados de un aula específica bajo demanda.
     */
    public function schedules(Request $request, Classroom $classroom): JsonResponse
    {
        $staff = $this->requireStaff($request);
        $this->authorizeBranchAccess($staff, $classroom->branch_id);

        $todayInPeru = Carbon::now('America/Lima')->toDateString();

        $schedules = $classroom->courseSchedules()
            ->select(['id', 'scheduled_course_id', 'classroom_id', 'day_of_week', 'start_time', 'end_time'])
            ->whereHas('scheduledCourse', fn (Builder $q) => $q->whereHas('course'))
            ->with([
                'scheduledCourse:id,course_id,teacher_id,start_date,end_date',
                'scheduledCourse.course:id,name',
                'scheduledCourse.teacher:id,user_id',
                'scheduledCourse.teacher.user:id,first_name,paternal_surname,maternal_surname',
            ])
            ->orderBy('day_of_week')
            ->orderBy('start_time')
            ->get()
            ->map(function (CourseSchedule $schedule) use ($todayInPeru): array {
                $sc = $schedule->scheduledCourse;
                $startDate = $sc !== null ? $sc->start_date->format('Y-m-d') : null;
                $endDate = $sc !== null ? $sc->end_date->format('Y-m-d') : null;

                $status = 'en_curso';
                if ($startDate !== null && $startDate > $todayInPeru) {
                    $status = 'programado';
                } elseif ($endDate !== null && $endDate < $todayInPeru) {
                    $status = 'finalizado';
                }

                return [
                    'id' => $schedule->id,
                    'scheduled_course_id' => $schedule->scheduled_course_id,
                    'course_name' => $sc !== null ? $sc->course->name : 'Curso',
                    'teacher_name' => $sc?->teacher?->user->full_name ?? 'Docente por asignar',
                    'day_of_week' => $schedule->day_of_week->label(),
                    'start_time' => substr((string) $schedule->start_time, 0, 5),
                    'end_time' => substr((string) $schedule->end_time, 0, 5),
                    'start_date' => $startDate,
                    'end_date' => $endDate,
                    'status' => $status,
                ];
            })
            ->values()
            ->all();

        return response()->json([
            'classroom_id' => $classroom->id,
            'classroom_name' => $classroom->name,
            'schedules' => $schedules,
        ]);
    }

    /**
     * Registra una nueva aula (Admin General o Coordinador de su sede).
     */
    public function store(Request $request): JsonResponse
    {
        $staff = $this->requireStaff($request);
        $targetBranchId = $request->filled('branch_id')
            ? (int) $request->input('branch_id')
            : ($staff->branch_id ?? 0);

        abort_if(
            ! $staff->isAdmin() && ! $staff->isCoordinador($targetBranchId),
            403,
            'Acceso denegado. Solo la Dirección General y la Coordinación de Sede pueden registrar aulas.'
        );

        $effectiveBranchId = $staff->isAdmin() ? $targetBranchId : (int) $staff->branch_id;

        $validated = $request->validate([
            'name' => [
                'required',
                'string',
                'max:255',
                Rule::unique('classrooms', 'name')
                    ->where('branch_id', $effectiveBranchId)
                    ->whereNull('deleted_at'),
            ],
            'branch_id' => [
                Rule::requiredIf($staff->isAdmin()),
                'nullable',
                'integer',
                Rule::exists('branches', 'id')->whereNull('deleted_at')->where('is_active', true),
            ],
            'capacity' => ['required', 'integer', 'min:1', 'max:500'],
        ], [
            'name.required' => 'El nombre del aula es obligatorio.',
            'name.unique' => 'Ya existe un aula registrada con ese nombre en esta sede.',
            'branch_id.required' => 'La sede es obligatoria.',
            'capacity.required' => 'La capacidad es obligatoria.',
            'capacity.min' => 'La capacidad mínima es de 1 estudiante.',
        ]);

        $classroom = Classroom::query()->create([
            'name' => trim((string) $validated['name']),
            'branch_id' => $effectiveBranchId,
            'capacity' => (int) $validated['capacity'],
        ]);

        $classroom->load(['branch:id,name'])->loadCount('courseSchedules');

        return response()->json([
            'message' => "Aula \"{$classroom->name}\" registrada con éxito.",
            'data' => (new ClassroomResource($classroom))->resolve($request),
        ], 201);
    }

    /**
     * Actualiza un aula (Admin: name/capacity/branch_id; Coord: name/capacity; Secre: solo capacity).
     */
    public function update(Request $request, Classroom $classroom): JsonResponse
    {
        $staff = $this->requireStaff($request);
        $canEdit = $staff->isAdmin()
            || $staff->isCoordinador($classroom->branch_id)
            || $staff->isSecretaria($classroom->branch_id);

        abort_if(! $canEdit, 403, 'Acceso denegado. No tienes permisos para modificar esta aula.');

        // Secretaría solo puede editar la capacidad/aforo
        if ($staff->isSecretaria()) {
            $validated = $request->validate([
                'capacity' => ['required', 'integer', 'min:1', 'max:500'],
            ], [
                'capacity.required' => 'El aforo o capacidad es obligatorio.',
                'capacity.min' => 'El aforo mínimo es de 1 estudiante.',
            ]);

            $classroom->update([
                'capacity' => (int) $validated['capacity'],
            ]);

            $classroom->load(['branch:id,name'])->loadCount('courseSchedules');

            return response()->json([
                'message' => "Capacidad del aula \"{$classroom->name}\" actualizada a {$classroom->capacity} espacios.",
                'data' => (new ClassroomResource($classroom))->resolve($request),
            ]);
        }

        $targetBranchId = ($staff->isAdmin() && $request->filled('branch_id'))
            ? (int) $request->input('branch_id')
            : $classroom->branch_id;

        $validated = $request->validate([
            'name' => [
                'required',
                'string',
                'max:255',
                Rule::unique('classrooms', 'name')
                    ->where('branch_id', $targetBranchId)
                    ->whereNull('deleted_at')
                    ->ignore($classroom->id),
            ],
            'capacity' => ['required', 'integer', 'min:1', 'max:500'],
            'branch_id' => ['sometimes', 'integer', Rule::exists('branches', 'id')->whereNull('deleted_at')->where('is_active', true)],
        ], [
            'name.required' => 'El nombre del aula es obligatorio.',
            'name.unique' => 'Ya existe otra aula registrada con ese nombre en esta sede.',
            'capacity.required' => 'La capacidad es obligatoria.',
            'capacity.min' => 'La capacidad mínima es de 1 estudiante.',
        ]);

        $updateData = [
            'name' => trim((string) $validated['name']),
            'capacity' => (int) $validated['capacity'],
        ];

        if ($staff->isAdmin() && isset($validated['branch_id']) && (int) $validated['branch_id'] !== $classroom->branch_id) {
            if ($classroom->courseSchedules()->exists()) {
                throw ValidationException::withMessages([
                    'branch_id' => "No es posible transferir el aula \"{$classroom->name}\" a otra sede porque tiene horarios o cursos asociados.",
                ]);
            }

            $updateData['branch_id'] = (int) $validated['branch_id'];
        }

        $classroom->update($updateData);
        $classroom->load(['branch:id,name'])->loadCount('courseSchedules');

        return response()->json([
            'message' => "Aula \"{$classroom->name}\" actualizada con éxito.",
            'data' => (new ClassroomResource($classroom))->resolve($request),
        ]);
    }

    /**
     * Elimina lógicamente un aula si no tiene horarios asociados (Admin o Coordinador de sede).
     */
    public function destroy(Request $request, Classroom $classroom): JsonResponse
    {
        $staff = $this->requireStaff($request);
        abort_if(
            ! $staff->isAdmin() && ! $staff->isCoordinador($classroom->branch_id),
            403,
            'Acceso denegado. No tienes permisos para eliminar esta aula.'
        );

        if ($classroom->courseSchedules()->exists()) {
            throw ValidationException::withMessages([
                'classroom' => "No es posible eliminar el aula \"{$classroom->name}\" porque tiene clases u horarios programados.",
            ]);
        }

        $classroomName = $classroom->name;
        $classroom->delete();

        return response()->json([
            'message' => "Aula \"{$classroomName}\" eliminada con éxito.",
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
            'Acceso denegado. No tienes permisos para consultar aulas de otra sede.'
        );
    }
}
