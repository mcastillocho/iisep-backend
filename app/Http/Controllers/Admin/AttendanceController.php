<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Enums\AttendanceStatus;
use App\Enums\EnrollmentStatus;
use App\Http\Controllers\Controller;
use App\Http\Resources\Admin\AttendanceResource;
use App\Http\Resources\Admin\AttendanceSessionResource;
use App\Http\Resources\Admin\AttendanceStudentLookupResource;
use App\Models\Attendance;
use App\Models\Branch;
use App\Models\Enrollment;
use App\Models\ScheduledCourse;
use App\Models\Staff;
use App\Models\Student;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class AttendanceController extends Controller
{
    /**
     * Renderiza la página principal del módulo de Asistencias.
     */
    public function page(Request $request): Response
    {
        $staff = $this->requireStaff($request);

        $branchQuery = Branch::query()
            ->select(['id', 'name', 'code'])
            ->where('is_active', true)
            ->orderBy('id');

        if (! $staff->isAdmin()) {
            if ($staff->branch_id === null) {
                $branchQuery->whereRaw('1 = 0');
            } else {
                $branchQuery->where('id', $staff->branch_id);
            }
        }

        $branches = $branchQuery->get()->map(fn (Branch $branch): array => [
            'id' => $branch->id,
            'name' => $branch->name,
            'code' => $branch->code,
        ])->values()->all();

        return Inertia::render('Admin/Asistencias', [
            'branches' => $branches,
        ]);
    }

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

        $query = $this->applySessionRelations(ScheduledCourse::query(), $targetDate)
            ->whereDate('start_date', '<=', $targetDate)
            ->whereDate('end_date', '>=', $targetDate)
            ->whereHas('branch', fn (Builder $q) => $q->where('is_active', true))
            ->whereHas('course');

        if ($branchFilterId !== null) {
            $query->where('branch_id', $branchFilterId);
        }

        if ($search !== '') {
            $like = '%'.mb_strtolower($search).'%';
            $query->where(function (Builder $q) use ($like): void {
                $q->whereHas('course', function (Builder $courseQuery) use ($like): void {
                    $courseQuery->whereRaw('LOWER(name) LIKE ?', [$like])
                        ->orWhereHas('module', fn (Builder $mod) => $mod->whereRaw('LOWER(name) LIKE ?', [$like]));
                })
                    ->orWhereHas('teacher.user', function (Builder $userQuery) use ($like): void {
                        $userQuery->whereRaw('LOWER(first_name) LIKE ?', [$like])
                            ->orWhereRaw('LOWER(paternal_surname) LIKE ?', [$like])
                            ->orWhereRaw('LOWER(COALESCE(maternal_surname, \'\')) LIKE ?', [$like]);
                    })
                    ->orWhereHas('schedules.classroom', fn (Builder $room) => $room->whereRaw('LOWER(name) LIKE ?', [$like]));
            });
        }

        $sessions = $query->get()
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

        $loaded = $this->applySessionRelations(
            ScheduledCourse::query()->whereKey($scheduledCourse->id),
            $targetDate
        )->firstOrFail();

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

        $student = Student::query()
            ->select(['id', 'user_id'])
            ->whereHas('user', fn (Builder $q) => $q->where('document', $document))
            ->with([
                'user:id,first_name,paternal_surname,maternal_surname,document,document_type',
                'enrollments' => function ($q): void {
                    $q->select(['id', 'scheduled_course_id', 'student_id', 'status'])
                        ->whereIn('status', [EnrollmentStatus::ACTIVO->value, EnrollmentStatus::PREINSCRITO->value])
                        ->whereHas('scheduledCourse', function (Builder $sc): void {
                            $sc->whereHas('course')
                                ->whereHas('branch', fn (Builder $b) => $b->where('is_active', true));
                        })
                        ->orderBy('id');
                },
                'enrollments.scheduledCourse:id,branch_id,course_id',
                'enrollments.scheduledCourse.branch:id,name',
                'enrollments.scheduledCourse.course:id,module_id,name',
                'enrollments.scheduledCourse.course.module:id,name',
                'enrollments.scheduledCourse.course.module.careers' => function ($q): void {
                    $q->select(['careers.id', 'careers.name']);
                },
                'attendances' => function ($q) use ($targetDate): void {
                    $q->select([
                        'id',
                        'scheduled_course_id',
                        'student_id',
                        'date',
                        'status',
                        'registered_at',
                        'registered_by',
                        'notes',
                        'origin_scheduled_course_id',
                    ])
                        ->whereDate('date', $targetDate)
                        ->orderBy('id');
                },
                'attendances.originScheduledCourse:id,course_id',
                'attendances.originScheduledCourse.course:id,name',
            ])
            ->first();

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
    public function store(Request $request): JsonResponse
    {
        $staff = $this->requireStaff($request);
        /** @var User $user */
        $user = $request->user();
        $nowInPeru = Carbon::now('America/Lima');
        $todayInPeru = $nowInPeru->toDateString();

        $validated = $request->validate([
            'scheduled_course_id' => ['required', 'integer', Rule::exists('scheduled_courses', 'id')->whereNull('deleted_at')],
            'student_id' => ['required', 'integer', Rule::exists('students', 'id')->whereNull('deleted_at')],
            'date' => ['nullable', 'date_format:Y-m-d', 'before_or_equal:'.$todayInPeru],
            'status' => ['required', Rule::enum(AttendanceStatus::class)],
            'origin_scheduled_course_id' => ['nullable', 'integer', Rule::exists('scheduled_courses', 'id')->whereNull('deleted_at')],
            'notes' => ['nullable', 'string', 'max:500'],
        ]);

        $scheduledCourseId = (int) $validated['scheduled_course_id'];
        $studentId = (int) $validated['student_id'];
        $targetDate = isset($validated['date']) ? (string) $validated['date'] : $todayInPeru;
        $statusEnum = AttendanceStatus::from((string) $validated['status']);
        $originScheduledCourseId = isset($validated['origin_scheduled_course_id'])
            ? (int) $validated['origin_scheduled_course_id']
            : null;
        $notes = $this->normalizeNotes($validated['notes'] ?? null);

        $scheduledCourse = ScheduledCourse::query()
            ->select(['id', 'branch_id'])
            ->findOrFail($scheduledCourseId);

        $this->authorizeBranchAccess($staff, $scheduledCourse->branch_id);

        $isEnrolledInTarget = Enrollment::query()
            ->where('scheduled_course_id', $scheduledCourse->id)
            ->where('student_id', $studentId)
            ->whereIn('status', [EnrollmentStatus::ACTIVO->value, EnrollmentStatus::PREINSCRITO->value])
            ->exists();

        $resolvedOriginId = null;

        if (! $isEnrolledInTarget) {
            if ($originScheduledCourseId === null || $originScheduledCourseId === $scheduledCourse->id) {
                throw ValidationException::withMessages([
                    'origin_scheduled_course_id' => 'El estudiante no está matriculado en esta sesión. Selecciona un curso de origen válido para asistencia cruzada.',
                ]);
            }

            $isEnrolledInOrigin = Enrollment::query()
                ->where('scheduled_course_id', $originScheduledCourseId)
                ->where('student_id', $studentId)
                ->whereIn('status', [EnrollmentStatus::ACTIVO->value, EnrollmentStatus::PREINSCRITO->value])
                ->exists();

            if (! $isEnrolledInOrigin) {
                throw ValidationException::withMessages([
                    'origin_scheduled_course_id' => 'El estudiante no cuenta con una matrícula vigente en el curso de origen indicado.',
                ]);
            }

            $resolvedOriginId = $originScheduledCourseId;
        }

        /** @var array{0: Attendance, 1: bool} $result */
        $result = DB::transaction(function () use (
            $scheduledCourse,
            $studentId,
            $targetDate,
            $statusEnum,
            $resolvedOriginId,
            $notes,
            $nowInPeru,
            $user
        ): array {
            $existing = Attendance::query()
                ->where('scheduled_course_id', $scheduledCourse->id)
                ->where('student_id', $studentId)
                ->whereDate('date', $targetDate)
                ->first();

            if ($existing !== null) {
                $registeredAt = $statusEnum->isPresent()
                    ? ($existing->registered_at ?? $nowInPeru)
                    : null;

                $existing->update([
                    'status' => $statusEnum,
                    'registered_at' => $registeredAt,
                    'registered_by' => $user->id,
                    'origin_scheduled_course_id' => $resolvedOriginId,
                    'notes' => $notes,
                ]);

                return [$existing, false];
            }

            $created = Attendance::query()->create([
                'scheduled_course_id' => $scheduledCourse->id,
                'student_id' => $studentId,
                'date' => $targetDate,
                'status' => $statusEnum,
                'registered_at' => $statusEnum->isPresent() ? $nowInPeru : null,
                'registered_by' => $user->id,
                'origin_scheduled_course_id' => $resolvedOriginId,
                'notes' => $notes,
            ]);

            return [$created, true];
        });

        [$attendance, $wasCreated] = $result;

        $this->loadAttendanceRelations($attendance);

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
    public function storeRoster(Request $request): JsonResponse
    {
        $staff = $this->requireStaff($request);
        /** @var User $user */
        $user = $request->user();
        $nowInPeru = Carbon::now('America/Lima');
        $todayInPeru = $nowInPeru->toDateString();

        $validated = $request->validate([
            'scheduled_course_id' => ['required', 'integer', Rule::exists('scheduled_courses', 'id')->whereNull('deleted_at')],
            'date' => ['nullable', 'date_format:Y-m-d', 'before_or_equal:'.$todayInPeru],
            'entries' => ['required', 'array', 'min:1'],
            'entries.*.student_id' => ['required', 'integer', 'distinct', Rule::exists('students', 'id')->whereNull('deleted_at')],
            'entries.*.status' => ['required', Rule::enum(AttendanceStatus::class)],
            'entries.*.origin_scheduled_course_id' => ['nullable', 'integer', Rule::exists('scheduled_courses', 'id')->whereNull('deleted_at')],
            'entries.*.notes' => ['nullable', 'string', 'max:500'],
        ]);

        $scheduledCourseId = (int) $validated['scheduled_course_id'];
        $targetDate = isset($validated['date']) ? (string) $validated['date'] : $todayInPeru;

        $scheduledCourse = ScheduledCourse::query()
            ->select(['id', 'branch_id'])
            ->findOrFail($scheduledCourseId);

        $this->authorizeBranchAccess($staff, $scheduledCourse->branch_id);

        /** @var list<array{student_id: int|string, status: string, origin_scheduled_course_id?: int|string|null, notes?: string|null}> $entries */
        $entries = $validated['entries'];

        $enrolledIds = Enrollment::query()
            ->where('scheduled_course_id', $scheduledCourse->id)
            ->whereIn('status', [EnrollmentStatus::ACTIVO->value, EnrollmentStatus::PREINSCRITO->value])
            ->pluck('student_id')
            ->map(fn ($id): int => (int) $id)
            ->all();

        $enrolledSet = array_fill_keys($enrolledIds, true);

        // Validar asistencia cruzada en lote sin consultas N+1
        $crossCandidates = [];
        $errors = [];

        foreach ($entries as $index => $entry) {
            $studentId = (int) $entry['student_id'];
            if (isset($enrolledSet[$studentId])) {
                continue;
            }

            $originId = isset($entry['origin_scheduled_course_id'])
                ? (int) $entry['origin_scheduled_course_id']
                : null;

            if ($originId === null || $originId === $scheduledCourse->id) {
                $errors["entries.{$index}.origin_scheduled_course_id"] = 'El estudiante no está matriculado en esta sesión. Selecciona un curso de origen válido para asistencia cruzada.';

                continue;
            }

            $crossCandidates[$index] = [
                'student_id' => $studentId,
                'origin_id' => $originId,
            ];
        }

        if ($crossCandidates !== []) {
            $candidateStudentIds = array_values(array_unique(array_column($crossCandidates, 'student_id')));
            $candidateOriginIds = array_values(array_unique(array_column($crossCandidates, 'origin_id')));

            $validPairs = Enrollment::query()
                ->select(['student_id', 'scheduled_course_id'])
                ->whereIn('student_id', $candidateStudentIds)
                ->whereIn('scheduled_course_id', $candidateOriginIds)
                ->whereIn('status', [EnrollmentStatus::ACTIVO->value, EnrollmentStatus::PREINSCRITO->value])
                ->get()
                ->mapWithKeys(fn (Enrollment $enr): array => ["{$enr->student_id}:{$enr->scheduled_course_id}" => true])
                ->all();

            foreach ($crossCandidates as $index => $candidate) {
                $pairKey = "{$candidate['student_id']}:{$candidate['origin_id']}";
                if (! isset($validPairs[$pairKey])) {
                    $errors["entries.{$index}.origin_scheduled_course_id"] = 'El estudiante no cuenta con una matrícula vigente en el curso de origen indicado.';
                }
            }
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        /** @var list<int> $savedIds */
        $savedIds = DB::transaction(function () use (
            $scheduledCourse,
            $targetDate,
            $entries,
            $enrolledSet,
            $nowInPeru,
            $user
        ): array {
            /** @var array<int, Attendance> $existingByStudent */
            $existingByStudent = Attendance::query()
                ->where('scheduled_course_id', $scheduledCourse->id)
                ->whereDate('date', $targetDate)
                ->get()
                ->keyBy('student_id')
                ->all();

            $ids = [];

            foreach ($entries as $entry) {
                $studentId = (int) $entry['student_id'];
                $statusEnum = AttendanceStatus::from((string) $entry['status']);
                $resolvedOriginId = isset($enrolledSet[$studentId])
                    ? null
                    : (isset($entry['origin_scheduled_course_id']) ? (int) $entry['origin_scheduled_course_id'] : null);
                $notes = $this->normalizeNotes($entry['notes'] ?? null);

                $existing = $existingByStudent[$studentId] ?? null;

                if ($existing !== null) {
                    $registeredAt = $statusEnum->isPresent()
                        ? ($existing->registered_at ?? $nowInPeru)
                        : null;

                    $existing->update([
                        'status' => $statusEnum,
                        'registered_at' => $registeredAt,
                        'registered_by' => $user->id,
                        'origin_scheduled_course_id' => $resolvedOriginId,
                        'notes' => $notes,
                    ]);

                    $ids[] = $existing->id;
                } else {
                    $created = Attendance::query()->create([
                        'scheduled_course_id' => $scheduledCourse->id,
                        'student_id' => $studentId,
                        'date' => $targetDate,
                        'status' => $statusEnum,
                        'registered_at' => $statusEnum->isPresent() ? $nowInPeru : null,
                        'registered_by' => $user->id,
                        'origin_scheduled_course_id' => $resolvedOriginId,
                        'notes' => $notes,
                    ]);

                    $ids[] = $created->id;
                }
            }

            return $ids;
        });

        $savedAttendances = Attendance::query()
            ->select([
                'id',
                'scheduled_course_id',
                'student_id',
                'date',
                'status',
                'registered_at',
                'registered_by',
                'notes',
                'origin_scheduled_course_id',
            ])
            ->whereIn('id', $savedIds)
            ->with([
                'student:id,user_id',
                'student.user:id,first_name,paternal_surname,maternal_surname,document',
                'originScheduledCourse:id,course_id',
                'originScheduledCourse.course:id,name',
            ])
            ->orderBy('id')
            ->get();

        return response()->json([
            'message' => 'Nómina de asistencia guardada correctamente.',
            'saved_count' => $savedAttendances->count(),
            'data' => AttendanceResource::collection($savedAttendances)->resolve($request),
        ]);
    }

    /**
     * Actualiza el estado o notas de un registro de asistencia existente.
     */
    public function update(Request $request, Attendance $attendance): JsonResponse
    {
        $staff = $this->requireStaff($request);
        /** @var User $user */
        $user = $request->user();

        $scheduledCourse = $attendance->scheduledCourse()
            ->withTrashed()
            ->select(['id', 'branch_id'])
            ->first();

        abort_if($scheduledCourse === null, 404);
        $this->authorizeBranchAccess($staff, $scheduledCourse->branch_id);

        $validated = $request->validate([
            'status' => ['required', Rule::enum(AttendanceStatus::class)],
            'notes' => ['sometimes', 'nullable', 'string', 'max:500'],
        ]);

        $statusEnum = AttendanceStatus::from((string) $validated['status']);
        $nowInPeru = Carbon::now('America/Lima');

        $payload = [
            'status' => $statusEnum,
            'registered_at' => $statusEnum->isPresent()
                ? ($attendance->registered_at ?? $nowInPeru)
                : null,
            'registered_by' => $user->id,
        ];

        if (array_key_exists('notes', $validated)) {
            $payload['notes'] = $this->normalizeNotes($validated['notes']);
        }

        $attendance->update($payload);

        $this->loadAttendanceRelations($attendance);

        return response()->json([
            'message' => 'Asistencia actualizada correctamente.',
            'data' => (new AttendanceResource($attendance))->toArray($request),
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

    /**
     * @param  Builder<ScheduledCourse>  $query
     * @return Builder<ScheduledCourse>
     */
    private function applySessionRelations(Builder $query, string $targetDate): Builder
    {
        return $query
            ->select(['id', 'branch_id', 'course_id', 'teacher_id', 'start_date', 'end_date'])
            ->with([
                'branch:id,name',
                'course:id,module_id,name',
                'course.module:id,name',
                'course.module.careers' => function ($q): void {
                    $q->select(['careers.id', 'careers.name']);
                },
                'teacher:id,user_id',
                'teacher.user:id,first_name,paternal_surname,maternal_surname',
                'schedules' => function ($q): void {
                    $q->select(['id', 'scheduled_course_id', 'classroom_id', 'day_of_week', 'start_time', 'end_time'])
                        ->orderBy('day_of_week')
                        ->orderBy('start_time');
                },
                'schedules.classroom:id,name',
                'enrollments' => function ($q): void {
                    $q->select(['id', 'scheduled_course_id', 'student_id', 'status'])
                        ->whereIn('status', [EnrollmentStatus::ACTIVO->value, EnrollmentStatus::PREINSCRITO->value])
                        ->whereHas('student')
                        ->orderBy('id');
                },
                'enrollments.student:id,user_id',
                'enrollments.student.user:id,first_name,paternal_surname,maternal_surname,document',
                'attendances' => function ($q) use ($targetDate): void {
                    $q->select([
                        'id',
                        'scheduled_course_id',
                        'student_id',
                        'date',
                        'status',
                        'registered_at',
                        'registered_by',
                        'notes',
                        'origin_scheduled_course_id',
                    ])
                        ->whereDate('date', $targetDate)
                        ->whereHas('student')
                        ->orderBy('id');
                },
                'attendances.student:id,user_id',
                'attendances.student.user:id,first_name,paternal_surname,maternal_surname,document',
                'attendances.originScheduledCourse:id,course_id',
                'attendances.originScheduledCourse.course:id,module_id,name',
                'attendances.originScheduledCourse.course.module:id,name',
                'attendances.originScheduledCourse.course.module.careers' => function ($q): void {
                    $q->select(['careers.id', 'careers.name']);
                },
            ]);
    }

    private function loadAttendanceRelations(Attendance $attendance): void
    {
        $attendance->load([
            'student:id,user_id',
            'student.user:id,first_name,paternal_surname,maternal_surname,document',
            'originScheduledCourse:id,course_id',
            'originScheduledCourse.course:id,name',
        ]);
    }

    private function normalizeNotes(mixed $notes): ?string
    {
        if ($notes === null) {
            return null;
        }

        $trimmed = trim((string) $notes);

        return $trimmed === '' ? null : $trimmed;
    }
}
