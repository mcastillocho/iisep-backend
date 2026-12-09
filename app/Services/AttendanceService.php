<?php

declare(strict_types=1);

namespace App\Services;

use App\Enums\AttendanceStatus;
use App\Enums\EnrollmentStatus;
use App\Models\Attendance;
use App\Models\Enrollment;
use App\Models\ScheduledCourse;
use App\Models\Student;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class AttendanceService
{
    public function __construct(
        private readonly UserAccountService $userAccounts,
    ) {}

    /**
     * Obtiene las sesiones vigentes en una fecha, filtrables por sede, búsqueda y docente (reutilizable en /api/docente).
     *
     * @return Collection<int, ScheduledCourse>
     */
    public function querySessionsForDate(
        string $targetDate,
        ?int $branchFilterId = null,
        string $search = '',
        ?int $teacherId = null,
    ): Collection {
        $query = $this->applySessionRelations(ScheduledCourse::query(), $targetDate)
            ->whereDate('start_date', '<=', $targetDate)
            ->whereDate('end_date', '>=', $targetDate)
            ->whereHas('branch', fn (Builder $q) => $q->where('is_active', true))
            ->whereHas('course');

        if ($branchFilterId !== null) {
            $query->where('branch_id', $branchFilterId);
        }

        if ($teacherId !== null) {
            $query->where('teacher_id', $teacherId);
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

        return $query->get();
    }

    /**
     * Carga una sesión específica con su nómina y asistencias para una fecha.
     */
    public function findSessionRoster(int $scheduledCourseId, string $targetDate): ScheduledCourse
    {
        return $this->applySessionRelations(
            ScheduledCourse::query()->whereKey($scheduledCourseId),
            $targetDate
        )->firstOrFail();
    }

    /**
     * Busca un estudiante por documento con sus matrículas activas y asistencias del día.
     */
    public function findStudentByDocument(string $document, string $targetDate): ?Student
    {
        return Student::query()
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
    }

    /**
     * Registra o actualiza (upsert) una asistencia individual validando matrícula regular o asistencia cruzada.
     *
     * @return array{0: Attendance, 1: bool}
     */
    public function recordSingle(
        ScheduledCourse $scheduledCourse,
        int $studentId,
        string $targetDate,
        AttendanceStatus $status,
        ?int $originScheduledCourseId,
        mixed $notes,
        User $actor,
        Carbon $nowInPeru,
    ): array {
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

        $cleanNotes = $this->userAccounts->normalizeNullableString($notes);

        /** @var array{0: Attendance, 1: bool} $result */
        $result = DB::transaction(function () use (
            $scheduledCourse,
            $studentId,
            $targetDate,
            $status,
            $resolvedOriginId,
            $cleanNotes,
            $nowInPeru,
            $actor
        ): array {
            $existing = Attendance::query()
                ->where('scheduled_course_id', $scheduledCourse->id)
                ->where('student_id', $studentId)
                ->whereDate('date', $targetDate)
                ->first();

            if ($existing !== null) {
                $registeredAt = $status->isPresent()
                    ? ($existing->registered_at ?? $nowInPeru)
                    : null;

                $existing->update([
                    'status' => $status,
                    'registered_at' => $registeredAt,
                    'registered_by' => $actor->id,
                    'origin_scheduled_course_id' => $resolvedOriginId,
                    'notes' => $cleanNotes,
                ]);

                return [$existing, false];
            }

            $created = Attendance::query()->create([
                'scheduled_course_id' => $scheduledCourse->id,
                'student_id' => $studentId,
                'date' => $targetDate,
                'status' => $status,
                'registered_at' => $status->isPresent() ? $nowInPeru : null,
                'registered_by' => $actor->id,
                'origin_scheduled_course_id' => $resolvedOriginId,
                'notes' => $cleanNotes,
            ]);

            return [$created, true];
        });

        $this->loadAttendanceRelations($result[0]);

        return $result;
    }

    /**
     * Guarda en lote la nómina de asistencia validando asistencias cruzadas sin consultas N+1.
     *
     * @param  list<array{student_id: int|string, status: string, origin_scheduled_course_id?: int|string|null, notes?: string|null}>  $entries
     * @return Collection<int, Attendance>
     */
    public function recordRoster(
        ScheduledCourse $scheduledCourse,
        string $targetDate,
        array $entries,
        User $actor,
        Carbon $nowInPeru,
    ): Collection {
        $enrolledIds = Enrollment::query()
            ->where('scheduled_course_id', $scheduledCourse->id)
            ->whereIn('status', [EnrollmentStatus::ACTIVO->value, EnrollmentStatus::PREINSCRITO->value])
            ->pluck('student_id')
            ->map(fn ($id): int => (int) $id)
            ->all();

        $enrolledSet = array_fill_keys($enrolledIds, true);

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
            $actor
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
                $notes = $this->userAccounts->normalizeNullableString($entry['notes'] ?? null);

                $existing = $existingByStudent[$studentId] ?? null;

                if ($existing !== null) {
                    $registeredAt = $statusEnum->isPresent()
                        ? ($existing->registered_at ?? $nowInPeru)
                        : null;

                    $existing->update([
                        'status' => $statusEnum,
                        'registered_at' => $registeredAt,
                        'registered_by' => $actor->id,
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
                        'registered_by' => $actor->id,
                        'origin_scheduled_course_id' => $resolvedOriginId,
                        'notes' => $notes,
                    ]);

                    $ids[] = $created->id;
                }
            }

            return $ids;
        });

        return Attendance::query()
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
    }

    /**
     * Actualiza estado y notas opcionales de una asistencia existente.
     */
    public function updateAttendance(
        Attendance $attendance,
        AttendanceStatus $status,
        bool $hasNotes,
        mixed $notes,
        User $actor,
        Carbon $nowInPeru,
    ): Attendance {
        $payload = [
            'status' => $status,
            'registered_at' => $status->isPresent()
                ? ($attendance->registered_at ?? $nowInPeru)
                : null,
            'registered_by' => $actor->id,
        ];

        if ($hasNotes) {
            $payload['notes'] = $this->userAccounts->normalizeNullableString($notes);
        }

        $attendance->update($payload);
        $this->loadAttendanceRelations($attendance);

        return $attendance;
    }

    /**
     * Filtra (all|en_curso|hoy) y ordena payloads serializados de sesiones para admin y docente.
     *
     * @param  list<array<string, mixed>>  $sessions
     * @return list<array<string, mixed>>
     */
    public function filterAndSortSessionPayloads(array $sessions, string $statusFilter = 'all'): array
    {
        if ($statusFilter === 'en_curso') {
            $sessions = array_values(array_filter(
                $sessions,
                static fn (array $item): bool => (bool) ($item['is_currently_active'] ?? false)
            ));
        } elseif ($statusFilter === 'hoy') {
            $sessions = array_values(array_filter(
                $sessions,
                static fn (array $item): bool => (bool) ($item['is_today'] ?? false)
            ));
        }

        usort($sessions, static function (array $a, array $b): int {
            $activeCmp = ((int) ($b['is_currently_active'] ?? false)) <=> ((int) ($a['is_currently_active'] ?? false));
            if ($activeCmp !== 0) {
                return $activeCmp;
            }

            $todayCmp = ((int) ($b['is_today'] ?? false)) <=> ((int) ($a['is_today'] ?? false));
            if ($todayCmp !== 0) {
                return $todayCmp;
            }

            $timeA = (string) ($a['start_time'] ?? '99:99');
            $timeB = (string) ($b['start_time'] ?? '99:99');
            $timeCmp = strcmp($timeA, $timeB);
            if ($timeCmp !== 0) {
                return $timeCmp;
            }

            return ((int) ($a['id'] ?? 0)) <=> ((int) ($b['id'] ?? 0));
        });

        return $sessions;
    }

    /**
     * Resumen acumulado de asistencias por estudiante para un curso aperturado (sin consultas N+1).
     *
     * @return array<int, array{total: int, presente: int, tardanza: int, falta: int, justificado: int}>
     */
    public function summarizeByCourseStudents(int $scheduledCourseId): array
    {
        $rows = Attendance::query()
            ->selectRaw('student_id, status, COUNT(*) as aggregate_count')
            ->where('scheduled_course_id', $scheduledCourseId)
            ->groupBy('student_id', 'status')
            ->get();

        /** @var array<int, array{total: int, presente: int, tardanza: int, falta: int, justificado: int}> $summaries */
        $summaries = [];

        foreach ($rows as $row) {
            $studentId = (int) $row->student_id;
            if (! isset($summaries[$studentId])) {
                $summaries[$studentId] = [
                    'total' => 0,
                    'presente' => 0,
                    'tardanza' => 0,
                    'falta' => 0,
                    'justificado' => 0,
                ];
            }

            $statusKey = $row->status->value;
            $count = (int) $row->getAttribute('aggregate_count');

            $summaries[$studentId][$statusKey] += $count;
            $summaries[$studentId]['total'] += $count;
        }

        return $summaries;
    }

    /**
     * Resumen acumulado de asistencias de un estudiante agrupado por curso aperturado (sin N+1).
     *
     * @return array<int, array{total: int, presente: int, tardanza: int, falta: int, justificado: int}>
     */
    public function summarizeByStudentCourses(int $studentId): array
    {
        $rows = Attendance::query()
            ->selectRaw('scheduled_course_id, status, COUNT(*) as aggregate_count')
            ->where('student_id', $studentId)
            ->groupBy('scheduled_course_id', 'status')
            ->get();

        /** @var array<int, array{total: int, presente: int, tardanza: int, falta: int, justificado: int}> $summaries */
        $summaries = [];

        foreach ($rows as $row) {
            $courseId = (int) $row->scheduled_course_id;
            if (! isset($summaries[$courseId])) {
                $summaries[$courseId] = [
                    'total' => 0,
                    'presente' => 0,
                    'tardanza' => 0,
                    'falta' => 0,
                    'justificado' => 0,
                ];
            }

            $statusKey = $row->status->value;
            $count = (int) $row->getAttribute('aggregate_count');

            $summaries[$courseId][$statusKey] += $count;
            $summaries[$courseId]['total'] += $count;
        }

        return $summaries;
    }

    /**
     * Construye la consulta filtrada del historial de asistencias de un estudiante (reutilizable en estudiante y apoderado).
     *
     * @return Builder<Attendance>
     */
    public function queryStudentAttendances(
        int $studentId,
        ?int $scheduledCourseId = null,
        ?string $status = null,
        ?string $from = null,
        ?string $to = null,
    ): Builder {
        $query = Attendance::query()
            ->select([
                'id',
                'scheduled_course_id',
                'student_id',
                'date',
                'status',
                'registered_at',
                'notes',
                'origin_scheduled_course_id',
            ])
            ->where('student_id', $studentId)
            ->with([
                'scheduledCourse' => fn ($q) => $q->withTrashed()->select(['id', 'branch_id', 'course_id']),
                'scheduledCourse.branch' => fn ($q) => $q->withTrashed()->select(['id', 'name']),
                'scheduledCourse.course' => fn ($q) => $q->withTrashed()->select(['id', 'name']),
                'originScheduledCourse' => fn ($q) => $q->withTrashed()->select(['id', 'course_id']),
                'originScheduledCourse.course' => fn ($q) => $q->withTrashed()->select(['id', 'name']),
            ]);

        if ($scheduledCourseId !== null) {
            $query->where(function (Builder $q) use ($scheduledCourseId): void {
                $q->where('scheduled_course_id', $scheduledCourseId)
                    ->orWhere('origin_scheduled_course_id', $scheduledCourseId);
            });
        }

        if ($status !== null) {
            $query->where('status', $status);
        }

        if ($from !== null) {
            $query->whereDate('date', '>=', $from);
        }

        if ($to !== null) {
            $query->whereDate('date', '<=', $to);
        }

        return $query->orderByDesc('date')->orderByDesc('id');
    }

    /**
     * Resumen agregado de estados sobre una consulta filtrada de asistencias.
     *
     * @param  Builder<Attendance>  $query
     * @return array{total: int, presente: int, tardanza: int, falta: int, justificado: int}
     */
    public function summarizeAttendanceQuery(Builder $query): array
    {
        $summary = [
            'total' => 0,
            'presente' => 0,
            'tardanza' => 0,
            'falta' => 0,
            'justificado' => 0,
        ];

        $rows = (clone $query)
            ->setEagerLoads([])
            ->reorder()
            ->select([])
            ->selectRaw('status, COUNT(*) as aggregate_count')
            ->groupBy('status')
            ->get();

        foreach ($rows as $row) {
            $statusKey = $row->status->value;
            $count = (int) $row->getAttribute('aggregate_count');

            $summary[$statusKey] += $count;
            $summary['total'] += $count;
        }

        return $summary;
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
}
