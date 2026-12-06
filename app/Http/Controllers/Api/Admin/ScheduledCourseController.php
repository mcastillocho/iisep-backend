<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Admin;

use App\Enums\DayOfWeek;
use App\Enums\EnrollmentStatus;
use App\Http\Controllers\Controller;
use App\Http\Resources\Admin\ScheduledCourseResource;
use App\Models\Classroom;
use App\Models\Course;
use App\Models\CourseSchedule;
use App\Models\ScheduledCourse;
use App\Models\Staff;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class ScheduledCourseController extends Controller
{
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
            'No tienes permisos para consultar esta apertura de otra sede.'
        );

        $loaded = $this->applyBaseRelations(
            ScheduledCourse::query()->whereKey($scheduledCourse->id)
        )->firstOrFail();

        return response()->json([
            'data' => (new ScheduledCourseResource($loaded))->resolve($request),
        ]);
    }

    /**
     * Registra una nueva apertura de curso y sus horarios en transacción (Admin o Coord de sede).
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
            'Solo Coordinación de la sede o Dirección General pueden aperturar cursos.'
        );

        $effectiveBranchId = $staff->isAdmin() ? $targetBranchId : (int) $staff->branch_id;

        $validated = $request->validate([
            'course_id' => ['required', 'integer', Rule::exists('courses', 'id')->whereNull('deleted_at')],
            'branch_id' => [
                Rule::requiredIf($staff->isAdmin()),
                'nullable',
                'integer',
                Rule::exists('branches', 'id')->whereNull('deleted_at')->where('is_active', true),
            ],
            'classroom_id' => ['required', 'integer', Rule::exists('classrooms', 'id')->where('branch_id', $effectiveBranchId)->whereNull('deleted_at')],
            'teacher_id' => ['nullable', 'integer', Rule::exists('teachers', 'id')->whereNull('deleted_at')],
            'start_date' => ['required', 'date_format:Y-m-d'],
            'days' => ['required', 'array', 'min:1', 'max:7'],
            'days.*' => ['required', 'distinct', Rule::enum(DayOfWeek::class)],
            'start_time' => ['required', 'string', 'regex:/^([01]\d|2[0-3]):[0-5]\d(:[0-5]\d)?$/'],
            'end_time' => ['required', 'string', 'regex:/^([01]\d|2[0-3]):[0-5]\d(:[0-5]\d)?$/'],
        ], [
            'classroom_id.exists' => 'El aula seleccionada no existe o no pertenece a la sede indicada.',
            'days.min' => 'Debe seleccionar al menos 1 día de clase por semana.',
            'days.*.distinct' => 'No se pueden repetir días de la semana en el mismo horario.',
            'start_time.regex' => 'La hora de inicio debe tener formato válido HH:MM (ej. 08:00).',
            'end_time.regex' => 'La hora de finalización debe tener formato válido HH:MM (ej. 10:00).',
        ]);

        $startTime = $this->normalizeTime((string) $validated['start_time']);
        $endTime = $this->normalizeTime((string) $validated['end_time']);

        if ($startTime >= $endTime) {
            throw ValidationException::withMessages([
                'end_time' => 'La hora de finalización debe ser posterior a la hora de inicio.',
            ]);
        }

        $course = Course::query()->select(['id', 'duration_in_weeks'])->findOrFail((int) $validated['course_id']);
        $durationWeeks = (int) ($course->duration_in_weeks ?: 4);
        $startDate = Carbon::parse((string) $validated['start_date'], 'America/Lima')->toDateString();
        $calculatedEndDate = Carbon::parse($startDate, 'America/Lima')->addWeeks($durationWeeks)->toDateString();

        /** @var list<string> $days */
        $days = array_values(array_map('strval', $validated['days']));
        $classroomId = (int) $validated['classroom_id'];
        $teacherId = isset($validated['teacher_id']) ? (int) $validated['teacher_id'] : null;

        $this->assertNoScheduleConflicts($classroomId, $teacherId, $days, $startTime, $endTime, $startDate, $calculatedEndDate, null);

        /** @var ScheduledCourse $scheduledCourse */
        $scheduledCourse = DB::transaction(function () use (
            $effectiveBranchId,
            $course,
            $teacherId,
            $classroomId,
            $startDate,
            $calculatedEndDate,
            $days,
            $startTime,
            $endTime
        ): ScheduledCourse {
            $created = ScheduledCourse::query()->create([
                'branch_id' => $effectiveBranchId,
                'course_id' => $course->id,
                'teacher_id' => $teacherId,
                'start_date' => $startDate,
                'end_date' => $calculatedEndDate,
            ]);

            foreach ($days as $dayVal) {
                CourseSchedule::query()->create([
                    'scheduled_course_id' => $created->id,
                    'classroom_id' => $classroomId,
                    'day_of_week' => DayOfWeek::from($dayVal),
                    'start_time' => $startTime,
                    'end_time' => $endTime,
                ]);
            }

            return $created;
        });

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
    public function update(Request $request, ScheduledCourse $scheduledCourse): JsonResponse
    {
        $staff = $this->requireStaff($request);
        $targetBranchId = $request->filled('branch_id')
            ? (int) $request->input('branch_id')
            : $scheduledCourse->branch_id;

        abort_if(
            ! $staff->isAdmin() && (! $staff->isCoordinador($scheduledCourse->branch_id) || ! $staff->isCoordinador($targetBranchId)),
            403,
            'Solo Coordinación de la sede o Dirección General pueden modificar cursos aperturados.'
        );

        $validated = $request->validate([
            'course_id' => ['required', 'integer', Rule::exists('courses', 'id')->whereNull('deleted_at')],
            'branch_id' => ['sometimes', 'integer', Rule::exists('branches', 'id')->whereNull('deleted_at')->where('is_active', true)],
            'classroom_id' => ['required', 'integer', Rule::exists('classrooms', 'id')->where('branch_id', $targetBranchId)->whereNull('deleted_at')],
            'teacher_id' => ['nullable', 'integer', Rule::exists('teachers', 'id')->whereNull('deleted_at')],
            'start_date' => ['required', 'date_format:Y-m-d'],
            'days' => ['required', 'array', 'min:1', 'max:7'],
            'days.*' => ['required', 'distinct', Rule::enum(DayOfWeek::class)],
            'start_time' => ['required', 'string', 'regex:/^([01]\d|2[0-3]):[0-5]\d(:[0-5]\d)?$/'],
            'end_time' => ['required', 'string', 'regex:/^([01]\d|2[0-3]):[0-5]\d(:[0-5]\d)?$/'],
        ], [
            'classroom_id.exists' => 'El aula seleccionada no existe o no pertenece a la sede indicada.',
            'days.min' => 'Debe seleccionar al menos 1 día de clase por semana.',
            'days.*.distinct' => 'No se pueden repetir días de la semana en el mismo horario.',
        ]);

        $startTime = $this->normalizeTime((string) $validated['start_time']);
        $endTime = $this->normalizeTime((string) $validated['end_time']);

        if ($startTime >= $endTime) {
            throw ValidationException::withMessages([
                'end_time' => 'La hora de finalización debe ser posterior a la hora de inicio.',
            ]);
        }

        $targetCourseId = (int) $validated['course_id'];
        $targetClassroomId = (int) $validated['classroom_id'];

        if ($scheduledCourse->enrollments()->exists()) {
            if ($targetBranchId !== $scheduledCourse->branch_id) {
                throw ValidationException::withMessages([
                    'branch_id' => 'No es posible cambiar la sede de un curso aperturado que ya cuenta con alumnos matriculados.',
                ]);
            }

            if ($targetCourseId !== $scheduledCourse->course_id) {
                throw ValidationException::withMessages([
                    'course_id' => 'No es posible cambiar el curso de una apertura que ya cuenta con alumnos matriculados.',
                ]);
            }

            $newClassroom = Classroom::query()->select(['id', 'name', 'capacity'])->findOrFail($targetClassroomId);
            $activeEnrollmentsCount = $scheduledCourse->enrollments()
                ->whereIn('status', [EnrollmentStatus::ACTIVO->value, EnrollmentStatus::PREINSCRITO->value])
                ->count();

            if ($newClassroom->capacity !== null && $activeEnrollmentsCount > $newClassroom->capacity) {
                throw ValidationException::withMessages([
                    'classroom_id' => "El aula \"{$newClassroom->name}\" tiene aforo para {$newClassroom->capacity} alumnos, pero esta apertura ya cuenta con {$activeEnrollmentsCount} matrículas vigentes.",
                ]);
            }
        }

        $course = Course::query()->select(['id', 'duration_in_weeks'])->findOrFail($targetCourseId);
        $durationWeeks = (int) ($course->duration_in_weeks ?: 4);
        $startDate = Carbon::parse((string) $validated['start_date'], 'America/Lima')->toDateString();
        $calculatedEndDate = Carbon::parse($startDate, 'America/Lima')->addWeeks($durationWeeks)->toDateString();

        /** @var list<string> $days */
        $days = array_values(array_map('strval', $validated['days']));
        $teacherId = isset($validated['teacher_id']) ? (int) $validated['teacher_id'] : null;

        $this->assertNoScheduleConflicts($targetClassroomId, $teacherId, $days, $startTime, $endTime, $startDate, $calculatedEndDate, $scheduledCourse->id);

        DB::transaction(function () use (
            $scheduledCourse,
            $targetBranchId,
            $targetCourseId,
            $targetClassroomId,
            $teacherId,
            $startDate,
            $calculatedEndDate,
            $days,
            $startTime,
            $endTime
        ): void {
            $scheduledCourse->update([
                'branch_id' => $targetBranchId,
                'course_id' => $targetCourseId,
                'teacher_id' => $teacherId,
                'start_date' => $startDate,
                'end_date' => $calculatedEndDate,
            ]);

            $scheduledCourse->schedules()->forceDelete();

            foreach ($days as $dayVal) {
                CourseSchedule::query()->create([
                    'scheduled_course_id' => $scheduledCourse->id,
                    'classroom_id' => $targetClassroomId,
                    'day_of_week' => DayOfWeek::from($dayVal),
                    'start_time' => $startTime,
                    'end_time' => $endTime,
                ]);
            }
        });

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

        if ($scheduledCourse->enrollments()->exists()) {
            throw ValidationException::withMessages([
                'scheduled_course' => 'No es posible eliminar este curso aperturado porque ya cuenta con alumnos matriculados.',
            ]);
        }

        if ($scheduledCourse->attendances()->exists() || $scheduledCourse->originAttendances()->exists()) {
            throw ValidationException::withMessages([
                'scheduled_course' => 'No es posible eliminar este curso aperturado porque tiene registros de asistencia asociados.',
            ]);
        }

        DB::transaction(function () use ($scheduledCourse): void {
            $scheduledCourse->schedules()->delete();
            $scheduledCourse->delete();
        });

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

    /**
     * @param  list<string>  $days
     */
    private function assertNoScheduleConflicts(
        int $classroomId,
        ?int $teacherId,
        array $days,
        string $startTime,
        string $endTime,
        string $startDate,
        string $endDate,
        ?int $ignoreScheduledCourseId
    ): void {
        $classroomConflict = CourseSchedule::query()
            ->select(['id', 'scheduled_course_id', 'classroom_id', 'day_of_week', 'start_time', 'end_time'])
            ->where('classroom_id', $classroomId)
            ->whereIn('day_of_week', $days)
            ->where('start_time', '<', $endTime)
            ->where('end_time', '>', $startTime)
            ->whereHas('scheduledCourse', function (Builder $q) use ($startDate, $endDate, $ignoreScheduledCourseId): void {
                $q->whereDate('start_date', '<=', $endDate)
                    ->whereDate('end_date', '>=', $startDate);

                if ($ignoreScheduledCourseId !== null) {
                    $q->whereKeyNot($ignoreScheduledCourseId);
                }
            })
            ->with(['scheduledCourse:id,course_id', 'scheduledCourse.course:id,name'])
            ->first();

        if ($classroomConflict !== null) {
            $conflictCourse = $classroomConflict->scheduledCourse->course->name;
            $conflictDay = $classroomConflict->day_of_week->label();
            $cStart = substr((string) $classroomConflict->start_time, 0, 5);
            $cEnd = substr((string) $classroomConflict->end_time, 0, 5);

            throw ValidationException::withMessages([
                'classroom_id' => "Cruce de horario en el aula: ya está ocupada por \"{$conflictCourse}\" el día {$conflictDay} ({$cStart} - {$cEnd}).",
            ]);
        }

        if ($teacherId !== null) {
            $teacherConflict = CourseSchedule::query()
                ->select(['id', 'scheduled_course_id', 'classroom_id', 'day_of_week', 'start_time', 'end_time'])
                ->whereIn('day_of_week', $days)
                ->where('start_time', '<', $endTime)
                ->where('end_time', '>', $startTime)
                ->whereHas('scheduledCourse', function (Builder $q) use ($teacherId, $startDate, $endDate, $ignoreScheduledCourseId): void {
                    $q->where('teacher_id', $teacherId)
                        ->whereDate('start_date', '<=', $endDate)
                        ->whereDate('end_date', '>=', $startDate);

                    if ($ignoreScheduledCourseId !== null) {
                        $q->whereKeyNot($ignoreScheduledCourseId);
                    }
                })
                ->with(['scheduledCourse:id,course_id', 'scheduledCourse.course:id,name'])
                ->first();

            if ($teacherConflict !== null) {
                $conflictCourse = $teacherConflict->scheduledCourse->course->name;
                $conflictDay = $teacherConflict->day_of_week->label();
                $cStart = substr((string) $teacherConflict->start_time, 0, 5);
                $cEnd = substr((string) $teacherConflict->end_time, 0, 5);

                throw ValidationException::withMessages([
                    'teacher_id' => "Cruce de horario del docente: ya dicta \"{$conflictCourse}\" el día {$conflictDay} ({$cStart} - {$cEnd}).",
                ]);
            }
        }
    }

    private function normalizeTime(string $time): string
    {
        return strlen($time) === 5 ? $time.':00' : $time;
    }

    private function requireStaff(Request $request): Staff
    {
        $staff = $request->user()?->staff;
        abort_if(! $staff instanceof Staff, 403, 'Acceso restringido al personal administrativo.');

        return $staff;
    }
}
