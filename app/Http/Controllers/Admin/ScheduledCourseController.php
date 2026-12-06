<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Enums\DayOfWeek;
use App\Enums\DocumentType;
use App\Enums\EnrollmentStatus;
use App\Enums\StudentCareerStatus;
use App\Http\Controllers\Controller;
use App\Models\Attendance;
use App\Models\Branch;
use App\Models\Career;
use App\Models\Classroom;
use App\Models\Course;
use App\Models\CourseSchedule;
use App\Models\Enrollment;
use App\Models\ScheduledCourse;
use App\Models\Staff;
use App\Models\Student;
use App\Models\StudentCareer;
use App\Models\Teacher;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

class ScheduledCourseController extends Controller
{
    /**
     * Obtiene los datos de Apertura de Cursos y Matrículas desde la base de datos PostgreSQL.
     *
     * @return array{branches: list<array<string, mixed>>, classrooms: list<array<string, mixed>>, coursesList: list<array<string, mixed>>, teachers: list<array<string, mixed>>, scheduledCourses: list<array<string, mixed>>, enrollments: list<array<string, mixed>>}
     */
    public static function getScheduledCourseData(Request $request): array
    {
        $user = $request->user();
        $staff = $user?->staff;

        // Filtrado por sede si el staff no es Director General (isAdmin)
        $branchQuery = Branch::query()->orderBy('id');
        if ($staff && ! $staff->isAdmin() && $staff->branch_id !== null) {
            $branchQuery->where('id', $staff->branch_id);
        }

        $branches = $branchQuery->get()->map(fn (Branch $b) => [
            'id' => $b->id,
            'name' => $b->name,
            'code' => $b->code ?? 'SED-'.$b->id,
            'address' => $b->address ?? '',
            'phone' => $b->phone ?? '',
        ])->values()->all();

        $allowedBranchIds = collect($branches)->pluck('id')->all();

        // Aulas de las sedes permitidas
        $classrooms = Classroom::query()
            ->with('branch:id,name')
            ->whereIn('branch_id', $allowedBranchIds)
            ->orderBy('name')
            ->get()
            ->map(fn (Classroom $c) => [
                'id' => $c->id,
                'branch_id' => $c->branch_id,
                'branch_name' => $c->branch->name,
                'name' => $c->name,
                'capacity' => $c->capacity,
            ])->values()->all();

        // Catálogo de carreras técnicas
        $careers = Career::query()
            ->orderBy('name')
            ->get()
            ->map(fn (Career $car) => [
                'id' => $car->id,
                'name' => $car->name,
                'description' => $car->description,
            ])->values()->all();

        // Catálogo de cursos disponibles para aperturar
        $coursesList = Course::query()
            ->with('module.careers')
            ->orderBy('name')
            ->get()
            ->map(fn (Course $c) => [
                'id' => $c->id,
                'name' => $c->name,
                'duration_in_weeks' => $c->duration_in_weeks ?? 4,
                'career_id' => $c->module?->careers?->first()?->id,
                'career_name' => $c->module?->careers?->first()?->name,
                'module_id' => $c->module_id,
                'module_name' => $c->module?->name,
                'is_workshop' => (bool) $c->is_workshop,
            ])->values()->all();

        // Lista de docentes
        $teachers = Teacher::query()
            ->with('user')
            ->get()
            ->map(fn (Teacher $t) => [
                'id' => $t->id,
                'full_name' => $t->full_name ?? ($t->user?->first_name.' '.$t->user?->paternal_surname),
                'specialty' => $t->specialty ?? 'Docente IISEP',
            ])->values()->all();

        // Zona horaria de Perú para determinar estados actuales
        $todayInPeru = Carbon::now('America/Lima')->toDateString();

        // Cursos aperturados reales desde PostgreSQL
        $scheduledCoursesQuery = ScheduledCourse::query()
            ->whereIn('branch_id', $allowedBranchIds)
            ->with([
                'course.module.careers',
                'branch',
                'teacher.user',
                'schedules.classroom',
            ])
            ->withCount(['enrollments as active_enrollments_count' => function ($query) {
                $query->whereIn('status', [
                    EnrollmentStatus::ACTIVO->value,
                    EnrollmentStatus::PREINSCRITO->value,
                ]);
            }])
            ->orderByDesc('start_date');

        $scheduledCourses = $scheduledCoursesQuery->get()->map(function (ScheduledCourse $sc) use ($todayInPeru) {
            $startDateStr = $sc->start_date ? $sc->start_date->format('Y-m-d') : '';
            $endDateStr = $sc->end_date ? $sc->end_date->format('Y-m-d') : '';

            // Cálculo dinámico de estado en zona horaria peruana
            $status = 'en_curso';
            if ($startDateStr > $todayInPeru) {
                $status = 'programado';
            } elseif ($endDateStr < $todayInPeru) {
                $status = 'finalizado';
            }

            // Agrupación y formateo de horarios
            $schedules = $sc->schedules;
            $firstSchedule = $schedules->first();
            $classroom = $firstSchedule?->classroom;

            $daysLabels = $schedules->map(function (CourseSchedule $sched) {
                return $sched->day_of_week->label();
            })->unique()->values()->all();

            $rawDays = $schedules->map(function (CourseSchedule $sched) {
                return $sched->day_of_week->value;
            })->unique()->values()->all();

            $dayOfWeekFormatted = self::formatDaysList($daysLabels);

            $startTime = $firstSchedule ? substr((string) $firstSchedule->start_time, 0, 5) : '18:00';
            $endTime = $firstSchedule ? substr((string) $firstSchedule->end_time, 0, 5) : '20:00';
            $timeRange = $firstSchedule ? "{$startTime} - {$endTime}" : 'Por definir';

            return [
                'id' => $sc->id,
                'course_id' => $sc->course_id,
                'course_name' => $sc->course->name ?? 'Curso No Especificado',
                'career_id' => $sc->course?->module?->careers?->first()?->id,
                'career_name' => $sc->course?->module?->careers?->first()?->name,
                'is_workshop' => (bool) ($sc->course?->is_workshop ?? false),
                'branch_id' => $sc->branch_id,
                'branch_name' => $sc->branch->name ?? 'Sede No Especificada',
                'classroom_id' => $classroom?->id ?? 0,
                'classroom_name' => $classroom?->name ?? 'Ambiente sin asignar',
                'teacher_id' => $sc->teacher_id,
                'teacher_name' => $sc->teacher ? ($sc->teacher->full_name ?? 'Docente Asignado') : 'Docente por asignar',
                'start_date' => $startDateStr,
                'end_date' => $endDateStr,
                'day_of_week' => $dayOfWeekFormatted ?: 'Por definir',
                'days' => $rawDays,
                'start_time' => $startTime,
                'end_time' => $endTime,
                'time_range' => $timeRange,
                'capacity' => $classroom?->capacity ?? 30,
                'enrolled_count' => (int) $sc->active_enrollments_count,
                'status' => $status,
            ];
        })->values()->all();

        // Matrículas reales desde PostgreSQL
        $enrollmentsQuery = Enrollment::query()
            ->whereHas('scheduledCourse', function ($query) use ($allowedBranchIds) {
                $query->whereIn('branch_id', $allowedBranchIds);
            })
            ->with([
                'student.user',
                'module:id,name',
                'scheduledCourse.course.module.careers',
                'scheduledCourse.branch',
                'scheduledCourse.schedules.classroom',
            ])
            ->orderByDesc('enrollment_date')
            ->orderByDesc('id');

        $enrollments = $enrollmentsQuery->get()->map(function (Enrollment $enr) {
            $student = $enr->student;
            $sched = $enr->scheduledCourse;
            $course = $sched?->course;
            $classroom = $sched?->schedules?->first()?->classroom;
            $career = $course?->module?->careers?->first();

            return [
                'id' => $enr->id,
                'scheduled_course_id' => $enr->scheduled_course_id,
                'student_full_name' => $student?->full_name ?? ($student?->user?->first_name.' '.$student?->user?->paternal_surname),
                'student_document' => $student?->document ?? ($student?->user?->document ?? '---'),
                'course_name' => $course?->name ?? 'Curso General',
                'module_name' => $enr->module?->name ?? $course?->module?->name,
                'career_name' => $career?->name,
                'branch_name' => $sched?->branch?->name ?? 'Sede Central',
                'classroom_name' => $classroom?->name ?? 'Aula 101',
                'enrollment_date' => $enr->enrollment_date ? $enr->enrollment_date->format('Y-m-d') : Carbon::now('America/Lima')->toDateString(),
                'status' => $enr->status->value,
                'notes' => $enr->notes,
            ];
        })->values()->all();

        // Alumnos filtrados por sede (personal de sede solo ve alumnos vinculados a su sede o recién creados sin matrícula)
        $isBranchScoped = $staff && ! $staff->isAdmin() && $staff->branch_id !== null;
        $studentsQuery = Student::query()
            ->with([
                'user',
                'guardian',
                'enrollments' => function ($q) use ($allowedBranchIds, $isBranchScoped) {
                    if ($isBranchScoped) {
                        $q->whereHas('scheduledCourse', fn ($sq) => $sq->whereIn('branch_id', $allowedBranchIds));
                    }
                    $q->orderByDesc('enrollment_date')->orderByDesc('id');
                },
                'enrollments.scheduledCourse.course.module.careers',
                'enrollments.scheduledCourse.branch',
                'enrollments.scheduledCourse.schedules.classroom',
            ])
            ->orderByDesc('id');

        if ($isBranchScoped) {
            $studentsQuery->where(function ($q) use ($allowedBranchIds): void {
                $q->whereHas('enrollments.scheduledCourse', fn ($sq) => $sq->whereIn('branch_id', $allowedBranchIds))
                    ->orWhereHas('studentCareers', fn ($scq) => $scq->whereIn('branch_id', $allowedBranchIds))
                    ->orWhere(fn ($noHist) => $noHist->whereDoesntHave('enrollments')->whereDoesntHave('studentCareers'));
            });
        }

        $students = $studentsQuery->get()->map(function (Student $student) {
            $u = $student->user;
            $g = $student->guardian;

            $studentEnrollments = $student->enrollments->map(function (Enrollment $enr) {
                $sched = $enr->scheduledCourse;
                $course = $sched?->course;
                $career = $course?->module?->careers?->first();
                $classroom = $sched?->schedules?->first()?->classroom;

                $startDateStr = $sched?->start_date ? $sched->start_date->format('Y-m-d') : '';
                $endDateStr = $sched?->end_date ? $sched->end_date->format('Y-m-d') : '';

                $schedules = $sched?->schedules ?? collect();
                $firstSchedule = $schedules->first();
                $daysLabels = $schedules->map(fn (CourseSchedule $s) => $s->day_of_week->label())->unique()->values()->all();
                $dayOfWeekFormatted = self::formatDaysList($daysLabels);
                $startTime = $firstSchedule ? substr((string) $firstSchedule->start_time, 0, 5) : '18:00';
                $endTime = $firstSchedule ? substr((string) $firstSchedule->end_time, 0, 5) : '20:00';
                $timeRange = $firstSchedule ? "{$startTime} - {$endTime}" : 'Por definir';

                return [
                    'id' => $enr->id,
                    'scheduled_course_id' => $enr->scheduled_course_id,
                    'course_id' => $course?->id,
                    'course_name' => $course?->name ?? 'Curso General',
                    'career_id' => $career?->id,
                    'career_name' => $career?->name,
                    'is_workshop' => (bool) ($course?->is_workshop ?? false),
                    'branch_id' => $sched?->branch_id,
                    'branch_name' => $sched?->branch?->name ?? 'Sede Principal',
                    'classroom_name' => $classroom?->name ?? 'Aula General',
                    'start_date' => $startDateStr,
                    'end_date' => $endDateStr,
                    'day_of_week' => $dayOfWeekFormatted ?: 'Por definir',
                    'time_range' => $timeRange,
                    'enrollment_date' => $enr->enrollment_date ? $enr->enrollment_date->format('Y-m-d') : '',
                    'status' => $enr->status->value,
                    'notes' => $enr->notes ?? null,
                ];
            })->values()->all();

            return [
                'id' => $student->id,
                'user_id' => $student->user_id,
                'document' => $u?->document ?? '',
                'document_type' => $u?->document_type?->value ?? 'DNI',
                'first_name' => $u?->first_name ?? '',
                'paternal_surname' => $u?->paternal_surname ?? '',
                'maternal_surname' => $u?->maternal_surname ?? '',
                'full_name' => $u?->full_name ?? '',
                'birth_date' => $u?->birth_date ? $u->birth_date->format('Y-m-d') : null,
                'phone' => $u?->phone ?? '',
                'email' => $u?->email ?? '',
                'guardian' => $g ? [
                    'id' => $g->id,
                    'document' => $g->document,
                    'first_name' => $g->first_name,
                    'paternal_surname' => $g->paternal_surname,
                    'maternal_surname' => $g->maternal_surname,
                    'full_name' => $g->full_name,
                    'phone' => $g->phone ?? '',
                    'email' => $g->email ?? '',
                ] : null,
                'enrollments' => $studentEnrollments,
            ];
        })->values()->all();

        return [
            'branches' => $branches,
            'classrooms' => $classrooms,
            'careers' => $careers,
            'coursesList' => $coursesList,
            'teachers' => $teachers,
            'scheduledCourses' => $scheduledCourses,
            'enrollments' => $enrollments,
            'students' => $students,
        ];
    }

    /**
     * Muestra la vista principal de Matrículas y Apertura de Cursos.
     * Solo accesible para personal administrativo (staff).
     */
    public function index(Request $request): Response
    {
        $staff = $request->user()?->staff;

        if (! $staff) {
            abort(403, 'Acceso denegado: no cuenta con perfil administrativo.');
        }

        $data = self::getScheduledCourseData($request);
        $data['initialTab'] = $request->query('tab') === 'aperturas' ? 'aperturas' : 'inscripciones';

        return Inertia::render('Admin/Matriculas', $data);
    }

    /**
     * Registra una nueva apertura de curso y aula (ScheduledCourse y CourseSchedule).
     * Autorización: Solo Coordinación de la sede correspondiente o Dirección General (Admin).
     * La Secretaría NO tiene permisos para aperturar cursos/aulas.
     */
    public function store(Request $request): RedirectResponse
    {
        $staff = $request->user()?->staff;
        if (! $staff) {
            abort(403, 'Acceso denegado: no cuenta con perfil administrativo.');
        }

        $branchId = (int) $request->input('branch_id');

        // REGLA: solo Coordinación de la sede o Director General puede crear cursos/aulas
        if (! $staff->isAdmin() && ! $staff->isCoordinador($branchId)) {
            abort(403, 'Solo el personal de Coordinación o Dirección General puede aperturar nuevos cursos y aulas.');
        }

        $validated = $request->validate([
            'course_id' => ['required', 'integer', Rule::exists('courses', 'id')->whereNull('deleted_at')],
            'branch_id' => ['required', 'integer', Rule::exists('branches', 'id')->whereNull('deleted_at')->where('is_active', true)],
            'classroom_id' => ['required', 'integer', Rule::exists('classrooms', 'id')->where('branch_id', $branchId)->whereNull('deleted_at')],
            'teacher_id' => ['nullable', 'integer', Rule::exists('teachers', 'id')->whereNull('deleted_at')],
            'start_date' => ['required', 'date'],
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

        $startTime = $this->normalizeTime($validated['start_time']);
        $endTime = $this->normalizeTime($validated['end_time']);

        if ($startTime >= $endTime) {
            return back()->withErrors([
                'end_time' => 'La hora de finalización debe ser posterior a la hora de inicio.',
            ]);
        }

        // Cálculo seguro de fecha de fin según la duración curricular oficial del curso
        $course = Course::findOrFail((int) $validated['course_id']);
        $durationWeeks = (int) ($course->duration_in_weeks ?: 4);
        $startDate = Carbon::parse($validated['start_date'], 'America/Lima')->toDateString();
        $calculatedEndDate = Carbon::parse($startDate, 'America/Lima')->addWeeks($durationWeeks)->toDateString();
        $days = array_values($validated['days']);

        if ($classroomConflict = $this->findClassroomConflict((int) $validated['classroom_id'], $days, $startTime, $endTime, $startDate, $calculatedEndDate)) {
            $conflictCourse = $classroomConflict->scheduledCourse->course->name;
            $conflictDay = $classroomConflict->day_of_week->label();

            return back()->withErrors([
                'classroom_id' => "Cruce de horario en el aula: ya está ocupada por \"{$conflictCourse}\" el día {$conflictDay} ({$this->formatShortTime($classroomConflict->start_time)} - {$this->formatShortTime($classroomConflict->end_time)}).",
            ]);
        }

        $teacherId = ! empty($validated['teacher_id']) ? (int) $validated['teacher_id'] : null;
        if ($teacherId !== null && ($teacherConflict = $this->findTeacherConflict($teacherId, $days, $startTime, $endTime, $startDate, $calculatedEndDate))) {
            $conflictCourse = $teacherConflict->scheduledCourse->course->name;
            $conflictDay = $teacherConflict->day_of_week->label();

            return back()->withErrors([
                'teacher_id' => "Cruce de horario del docente: ya dicta \"{$conflictCourse}\" el día {$conflictDay} ({$this->formatShortTime($teacherConflict->start_time)} - {$this->formatShortTime($teacherConflict->end_time)}).",
            ]);
        }

        DB::transaction(function () use ($validated, $teacherId, $startDate, $calculatedEndDate, $days, $startTime, $endTime): void {
            $scheduledCourse = ScheduledCourse::create([
                'branch_id' => (int) $validated['branch_id'],
                'course_id' => (int) $validated['course_id'],
                'teacher_id' => $teacherId,
                'start_date' => $startDate,
                'end_date' => $calculatedEndDate,
            ]);

            foreach ($days as $dayVal) {
                CourseSchedule::create([
                    'scheduled_course_id' => $scheduledCourse->id,
                    'classroom_id' => (int) $validated['classroom_id'],
                    'day_of_week' => DayOfWeek::from($dayVal),
                    'start_time' => $startTime,
                    'end_time' => $endTime,
                ]);
            }
        });

        return back()->with('success', 'Curso aperturado exitosamente en la sede y aula asignada.');
    }

    /**
     * Actualiza una apertura de curso y sus horarios.
     * Autorización: Solo Coordinación de la sede correspondiente o Dirección General (Admin).
     */
    public function update(Request $request, ScheduledCourse $scheduledCourse): RedirectResponse
    {
        $staff = $request->user()?->staff;
        if (! $staff) {
            abort(403, 'Acceso denegado: no cuenta con perfil administrativo.');
        }

        $newBranchId = (int) ($request->input('branch_id') ?: $scheduledCourse->branch_id);

        if (! $staff->isAdmin() && (! $staff->isCoordinador($scheduledCourse->branch_id) || ! $staff->isCoordinador($newBranchId))) {
            abort(403, 'Solo el personal de Coordinación o Dirección General puede modificar cursos aperturados.');
        }

        $validated = $request->validate([
            'course_id' => ['required', 'integer', Rule::exists('courses', 'id')->whereNull('deleted_at')],
            'branch_id' => ['required', 'integer', Rule::exists('branches', 'id')->whereNull('deleted_at')->where('is_active', true)],
            'classroom_id' => ['required', 'integer', Rule::exists('classrooms', 'id')->where('branch_id', $newBranchId)->whereNull('deleted_at')],
            'teacher_id' => ['nullable', 'integer', Rule::exists('teachers', 'id')->whereNull('deleted_at')],
            'start_date' => ['required', 'date'],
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

        $startTime = $this->normalizeTime($validated['start_time']);
        $endTime = $this->normalizeTime($validated['end_time']);

        if ($startTime >= $endTime) {
            return back()->withErrors([
                'end_time' => 'La hora de finalización debe ser posterior a la hora de inicio.',
            ]);
        }

        $targetBranchId = (int) $validated['branch_id'];
        $targetCourseId = (int) $validated['course_id'];
        $targetClassroomId = (int) $validated['classroom_id'];

        if ($scheduledCourse->enrollments()->exists()) {
            if ($targetBranchId !== $scheduledCourse->branch_id) {
                return back()->withErrors([
                    'branch_id' => 'No es posible cambiar la sede de un curso aperturado que ya cuenta con alumnos matriculados.',
                ]);
            }

            if ($targetCourseId !== $scheduledCourse->course_id) {
                return back()->withErrors([
                    'course_id' => 'No es posible cambiar el curso de una apertura que ya cuenta con alumnos matriculados.',
                ]);
            }

            $newClassroom = Classroom::findOrFail($targetClassroomId);
            $activeEnrollmentsCount = $scheduledCourse->enrollments()
                ->whereIn('status', [EnrollmentStatus::ACTIVO->value, EnrollmentStatus::PREINSCRITO->value])
                ->count();

            if ($newClassroom->capacity !== null && $activeEnrollmentsCount > $newClassroom->capacity) {
                return back()->withErrors([
                    'classroom_id' => "El aula \"{$newClassroom->name}\" tiene aforo para {$newClassroom->capacity} alumnos, pero esta apertura ya cuenta con {$activeEnrollmentsCount} matrículas vigentes.",
                ]);
            }
        }

        // Cálculo seguro de fecha de fin según la duración curricular oficial del curso
        $course = Course::findOrFail($targetCourseId);
        $durationWeeks = (int) ($course->duration_in_weeks ?: 4);
        $startDate = Carbon::parse($validated['start_date'], 'America/Lima')->toDateString();
        $calculatedEndDate = Carbon::parse($startDate, 'America/Lima')->addWeeks($durationWeeks)->toDateString();
        $days = array_values($validated['days']);

        if ($classroomConflict = $this->findClassroomConflict($targetClassroomId, $days, $startTime, $endTime, $startDate, $calculatedEndDate, $scheduledCourse->id)) {
            $conflictCourse = $classroomConflict->scheduledCourse->course->name;
            $conflictDay = $classroomConflict->day_of_week->label();

            return back()->withErrors([
                'classroom_id' => "Cruce de horario en el aula: ya está ocupada por \"{$conflictCourse}\" el día {$conflictDay} ({$this->formatShortTime($classroomConflict->start_time)} - {$this->formatShortTime($classroomConflict->end_time)}).",
            ]);
        }

        $teacherId = ! empty($validated['teacher_id']) ? (int) $validated['teacher_id'] : null;
        if ($teacherId !== null && ($teacherConflict = $this->findTeacherConflict($teacherId, $days, $startTime, $endTime, $startDate, $calculatedEndDate, $scheduledCourse->id))) {
            $conflictCourse = $teacherConflict->scheduledCourse->course->name;
            $conflictDay = $teacherConflict->day_of_week->label();

            return back()->withErrors([
                'teacher_id' => "Cruce de horario del docente: ya dicta \"{$conflictCourse}\" el día {$conflictDay} ({$this->formatShortTime($teacherConflict->start_time)} - {$this->formatShortTime($teacherConflict->end_time)}).",
            ]);
        }

        DB::transaction(function () use ($scheduledCourse, $targetBranchId, $targetCourseId, $targetClassroomId, $teacherId, $startDate, $calculatedEndDate, $days, $startTime, $endTime): void {
            $scheduledCourse->update([
                'branch_id' => $targetBranchId,
                'course_id' => $targetCourseId,
                'teacher_id' => $teacherId,
                'start_date' => $startDate,
                'end_date' => $calculatedEndDate,
            ]);

            $scheduledCourse->schedules()->forceDelete();

            foreach ($days as $dayVal) {
                CourseSchedule::create([
                    'scheduled_course_id' => $scheduledCourse->id,
                    'classroom_id' => $targetClassroomId,
                    'day_of_week' => DayOfWeek::from($dayVal),
                    'start_time' => $startTime,
                    'end_time' => $endTime,
                ]);
            }
        });

        return back()->with('success', 'Apertura de curso y horario actualizados correctamente.');
    }

    /**
     * Elimina una apertura de curso y sus horarios asociados.
     * Restricción: No se puede eliminar si cuenta con alumnos matriculados o registros de asistencia.
     */
    public function destroy(Request $request, ScheduledCourse $scheduledCourse): RedirectResponse
    {
        $staff = $request->user()?->staff;
        if (! $staff) {
            abort(403, 'Acceso denegado: no cuenta con perfil administrativo.');
        }

        if (! $staff->isAdmin() && ! $staff->isCoordinador($scheduledCourse->branch_id)) {
            abort(403, 'Solo el personal de Coordinación o Dirección General puede eliminar cursos aperturados.');
        }

        if ($scheduledCourse->enrollments()->exists()) {
            return back()->withErrors([
                'error' => 'No es posible eliminar el curso aperturado porque ya cuenta con estudiantes matriculados.',
            ]);
        }

        if ($scheduledCourse->attendances()->exists() || $scheduledCourse->originAttendances()->exists()) {
            return back()->withErrors([
                'error' => 'No es posible eliminar el curso aperturado porque cuenta con registros de asistencia asociados.',
            ]);
        }

        DB::transaction(function () use ($scheduledCourse): void {
            $scheduledCourse->schedules()->delete();
            $scheduledCourse->delete();
        });

        return back()->with('success', 'Apertura de curso eliminada del sistema.');
    }

    /**
     * Normaliza una hora HH:MM o HH:MM:SS a formato HH:MM:SS.
     */
    protected function normalizeTime(string $time): string
    {
        $clean = trim($time);

        return strlen($clean) === 5 ? $clean.':00' : $clean;
    }

    /**
     * Formatea una hora HH:MM:SS a HH:MM para mensajes de validación.
     */
    protected function formatShortTime(string $time): string
    {
        return substr($time, 0, 5);
    }

    /**
     * Busca si existe un cruce de horario para el aula en el rango de fechas, días y horas indicados.
     *
     * @param  list<string>  $days
     */
    protected function findClassroomConflict(
        int $classroomId,
        array $days,
        string $startTime,
        string $endTime,
        string $startDate,
        string $endDate,
        ?int $ignoreScheduledCourseId = null,
    ): ?CourseSchedule {
        return CourseSchedule::query()
            ->with(['scheduledCourse.course:id,name'])
            ->where('classroom_id', $classroomId)
            ->whereIn('day_of_week', $days)
            ->where('start_time', '<', $endTime)
            ->where('end_time', '>', $startTime)
            ->whereHas('scheduledCourse', function ($q) use ($startDate, $endDate, $ignoreScheduledCourseId): void {
                $q->whereDate('start_date', '<=', $endDate)
                    ->whereDate('end_date', '>=', $startDate);

                if ($ignoreScheduledCourseId !== null) {
                    $q->where('id', '!=', $ignoreScheduledCourseId);
                }
            })
            ->first();
    }

    /**
     * Busca si existe un cruce de horario para el docente en cualquier sede dentro del rango indicado.
     *
     * @param  list<string>  $days
     */
    protected function findTeacherConflict(
        int $teacherId,
        array $days,
        string $startTime,
        string $endTime,
        string $startDate,
        string $endDate,
        ?int $ignoreScheduledCourseId = null,
    ): ?CourseSchedule {
        return CourseSchedule::query()
            ->with(['scheduledCourse.course:id,name'])
            ->whereIn('day_of_week', $days)
            ->where('start_time', '<', $endTime)
            ->where('end_time', '>', $startTime)
            ->whereHas('scheduledCourse', function ($q) use ($teacherId, $startDate, $endDate, $ignoreScheduledCourseId): void {
                $q->where('teacher_id', $teacherId)
                    ->whereDate('start_date', '<=', $endDate)
                    ->whereDate('end_date', '>=', $startDate);

                if ($ignoreScheduledCourseId !== null) {
                    $q->where('id', '!=', $ignoreScheduledCourseId);
                }
            })
            ->first();
    }

    /**
     * Registra la matrícula de un estudiante en un curso aperturado.
     * Autorización jerárquica por sede y estado:
     * - Secretaría (Nivel 2): preinscrito, activo
     * - Coordinación (Nivel 3): + completado, convalidado, retirado
     * - Admin General (Nivel 4): todos los estados (incluido anulado)
     */
    public function storeEnrollment(Request $request): RedirectResponse
    {
        $staff = $request->user()?->staff;
        if (! $staff) {
            abort(403, 'Acceso denegado: no cuenta con perfil administrativo.');
        }

        $validated = $request->validate([
            'scheduled_course_id' => ['required', 'integer', Rule::exists('scheduled_courses', 'id')->whereNull('deleted_at')],
            'first_name' => ['nullable', 'string', 'max:255'],
            'paternal_surname' => ['nullable', 'string', 'max:255'],
            'maternal_surname' => ['nullable', 'string', 'max:255'],
            'student_full_name' => ['nullable', 'string', 'max:255'],
            'student_document' => ['required', 'string', 'max:20'],
            'document_type' => ['nullable', Rule::enum(DocumentType::class)],
            'birth_date' => ['nullable', 'date'],
            'phone' => ['nullable', 'string', 'max:30'],
            'email' => ['nullable', 'email', 'max:255'],
            // Datos del apoderado
            'has_guardian' => ['nullable', 'boolean'],
            'guardian_first_name' => ['nullable', 'string', 'max:100'],
            'guardian_paternal_surname' => ['nullable', 'string', 'max:100'],
            'guardian_maternal_surname' => ['nullable', 'string', 'max:100'],
            'guardian_document' => ['nullable', 'string', 'max:20'],
            'guardian_phone' => ['nullable', 'string', 'max:30'],
            'guardian_email' => ['nullable', 'email', 'max:255'],
            'enrollment_date' => ['nullable', 'date'],
            'status' => ['nullable', Rule::enum(EnrollmentStatus::class)],
            'notes' => ['nullable', 'string', 'max:1000'],
        ]);

        $scheduledCourse = ScheduledCourse::with(['course', 'schedules.classroom'])
            ->findOrFail((int) $validated['scheduled_course_id']);

        $status = ! empty($validated['status'])
            ? EnrollmentStatus::from($validated['status'])
            : EnrollmentStatus::ACTIVO;

        if (! $this->canAssignEnrollmentStatus($staff, $status, $scheduledCourse->branch_id)) {
            abort(403, 'No tiene autorización para registrar matrículas con ese estado en esta sede.');
        }

        $cleanDocument = trim($validated['student_document']);
        $hasGuardian = (bool) ($validated['has_guardian'] ?? false);
        $guardianDoc = $hasGuardian && ! empty($validated['guardian_document'])
            ? trim($validated['guardian_document'])
            : null;

        if ($guardianDoc !== null && $guardianDoc === $cleanDocument) {
            return back()->withErrors(['guardian_document' => 'El estudiante no puede ser su propio apoderado.']);
        }

        // Prevalidar datos del alumno nuevo antes de abrir transacción
        $existingUser = User::where('document', $cleanDocument)->first();
        $newFirstName = '';
        $newPaternal = '';
        $newMaternal = '';

        if (! $existingUser) {
            $firstName = trim((string) ($validated['first_name'] ?? ''));
            $paternal = trim((string) ($validated['paternal_surname'] ?? ''));
            $maternal = trim((string) ($validated['maternal_surname'] ?? ''));

            if ($firstName !== '' || $paternal !== '') {
                if ($firstName === '' || $paternal === '') {
                    return back()->withErrors(array_filter([
                        'first_name' => $firstName === '' ? 'El nombre del estudiante es obligatorio.' : null,
                        'paternal_surname' => $paternal === '' ? 'El apellido paterno es obligatorio.' : null,
                    ]));
                }
                $newFirstName = $firstName;
                $newPaternal = $paternal;
                $newMaternal = $maternal;
            } else {
                $fullName = trim((string) ($validated['student_full_name'] ?? ''));
                if ($fullName === '') {
                    return back()->withErrors([
                        'student_document' => 'El estudiante no está registrado. Ingrese los nombres y apellidos para darlo de alta.',
                    ]);
                }

                $parsed = self::parseStudentName($fullName);
                if (! $parsed || empty($parsed['paternal_surname']) || empty($parsed['first_name'])) {
                    return back()->withErrors([
                        'student_full_name' => 'Debe ingresar obligatoriamente al menos un apellido y un nombre del estudiante (ej: "Gómez Morales, Carlos Raúl" o "Carlos Gómez").',
                    ]);
                }

                $newFirstName = $parsed['first_name'];
                $newPaternal = $parsed['paternal_surname'];
                $newMaternal = $parsed['maternal_surname'] ?? '';
            }
        }

        // Verificar si el estudiante ya tiene una matrícula (activa o retirada/anulada) en esta apertura
        $existingEnrollment = null;
        if ($existingUser?->student) {
            $existingEnrollment = Enrollment::where('student_id', $existingUser->student->id)
                ->where('scheduled_course_id', $scheduledCourse->id)
                ->first();

            if ($existingEnrollment && ! in_array($existingEnrollment->status, [EnrollmentStatus::RETIRADO, EnrollmentStatus::ANULADO], true)) {
                return back()->withErrors([
                    'student_document' => "El estudiante {$existingUser->full_name} ya está matriculado en este curso aperturado.",
                ]);
            }
        }

        // Verificar aforo máximo del aula cuando el estado ocupa vacante física (activo o preinscrito)
        if ($this->statusOccupiesSeat($status)) {
            $classroom = $scheduledCourse->schedules->first()?->classroom;
            if ($classroom !== null && $classroom->capacity !== null) {
                $occupiedSeats = $scheduledCourse->enrollments()
                    ->whereIn('status', [EnrollmentStatus::ACTIVO->value, EnrollmentStatus::PREINSCRITO->value])
                    ->when($existingEnrollment !== null, fn ($q) => $q->where('id', '!=', $existingEnrollment->id))
                    ->count();

                if ($occupiedSeats >= $classroom->capacity) {
                    return back()->withErrors([
                        'scheduled_course_id' => "El aula \"{$classroom->name}\" ha alcanzado su aforo máximo ({$classroom->capacity} vacantes).",
                    ]);
                }
            }
        }

        $enrollmentDate = ! empty($validated['enrollment_date'])
            ? $validated['enrollment_date']
            : Carbon::now('America/Lima')->toDateString();

        $documentType = ! empty($validated['document_type'])
            ? DocumentType::from($validated['document_type'])
            : DocumentType::DNI;

        $cleanNotes = ! empty($validated['notes']) ? trim($validated['notes']) : null;

        $studentFullName = DB::transaction(function () use (
            $existingUser,
            $cleanDocument,
            $documentType,
            $newFirstName,
            $newPaternal,
            $newMaternal,
            $validated,
            $guardianDoc,
            $scheduledCourse,
            $enrollmentDate,
            $status,
            $cleanNotes,
        ): string {
            if (! $existingUser) {
                $userStudent = User::create([
                    'first_name' => $newFirstName,
                    'paternal_surname' => $newPaternal,
                    'maternal_surname' => $newMaternal !== '' ? $newMaternal : null,
                    'document' => $cleanDocument,
                    'document_type' => $documentType,
                    'birth_date' => ! empty($validated['birth_date']) ? $validated['birth_date'] : null,
                    'phone' => ! empty($validated['phone']) ? trim($validated['phone']) : null,
                    'email' => ! empty($validated['email']) ? trim($validated['email']) : null,
                    'username' => 'est_'.strtolower($cleanDocument),
                    'password' => bcrypt($cleanDocument),
                ]);
            } else {
                $userStudent = $existingUser;
                $updateData = [];
                if (! empty($validated['birth_date'])) {
                    $updateData['birth_date'] = $validated['birth_date'];
                }
                if (! empty($validated['phone'])) {
                    $updateData['phone'] = trim($validated['phone']);
                }
                if (! empty($validated['email'])) {
                    $updateData['email'] = trim($validated['email']);
                }
                if (! empty($updateData)) {
                    $userStudent->update($updateData);
                }
            }

            $student = Student::firstOrCreate([
                'user_id' => $userStudent->id,
            ]);

            // Vincular apoderado sin sobreescribir usuarios existentes ni crear fila falsa en students
            if ($guardianDoc !== null) {
                $guardianUser = User::where('document', $guardianDoc)->first();

                if (! $guardianUser) {
                    $guardianFirst = trim((string) ($validated['guardian_first_name'] ?? ''));
                    $guardianPat = trim((string) ($validated['guardian_paternal_surname'] ?? ''));
                    $guardianMat = trim((string) ($validated['guardian_maternal_surname'] ?? ''));

                    if ($guardianFirst !== '' && $guardianPat !== '') {
                        $guardianUser = User::create([
                            'first_name' => $guardianFirst,
                            'paternal_surname' => $guardianPat,
                            'maternal_surname' => $guardianMat !== '' ? $guardianMat : null,
                            'document' => $guardianDoc,
                            'document_type' => DocumentType::DNI,
                            'phone' => ! empty($validated['guardian_phone']) ? trim($validated['guardian_phone']) : null,
                            'email' => ! empty($validated['guardian_email']) ? trim($validated['guardian_email']) : null,
                            'username' => 'apod_'.strtolower($guardianDoc),
                            'password' => bcrypt($guardianDoc),
                        ]);
                    }
                }

                if ($guardianUser) {
                    $student->update(['guardian_id' => $guardianUser->id]);
                }
            }

            $resolvedStudentCareerId = null;
            if ($scheduledCourse->course->module_id !== null) {
                $resolvedStudentCareerId = StudentCareer::query()
                    ->where('student_id', $student->id)
                    ->whereIn('status', [StudentCareerStatus::ACTIVO->value, StudentCareerStatus::EN_RESERVA->value])
                    ->whereHas('career.modules', fn ($q) => $q->where('modules.id', $scheduledCourse->course->module_id))
                    ->orderByRaw('CASE WHEN branch_id = ? THEN 0 ELSE 1 END', [$scheduledCourse->branch_id])
                    ->value('id');
            }

            $prevEnrollment = Enrollment::where('student_id', $student->id)
                ->where('scheduled_course_id', $scheduledCourse->id)
                ->first();

            if ($prevEnrollment) {
                // Re-matrícula limpia tras estado retirado/anulado (evita colisión con uq_enrollment_student_course)
                $prevEnrollment->update([
                    'student_career_id' => $resolvedStudentCareerId,
                    'guardian_id' => $student->guardian_id,
                    'module_id' => $scheduledCourse->course->module_id,
                    'enrollment_date' => $enrollmentDate,
                    'status' => $status,
                    'notes' => $cleanNotes,
                ]);
            } else {
                Enrollment::create([
                    'scheduled_course_id' => $scheduledCourse->id,
                    'student_id' => $student->id,
                    'student_career_id' => $resolvedStudentCareerId,
                    'guardian_id' => $student->guardian_id,
                    'module_id' => $scheduledCourse->course->module_id,
                    'enrollment_date' => $enrollmentDate,
                    'status' => $status,
                    'notes' => $cleanNotes,
                ]);
            }

            return $userStudent->full_name;
        });

        return back()->with('success', "Estudiante {$studentFullName} matriculado exitosamente.");
    }

    /**
     * Búsqueda rápida de alumno por documento para prellenado y validación en aperturas (/admin/alumnos/buscar-dni).
     * Solo lectura (NUNCA muta la BD) y restringida a personal administrativo (staff).
     */
    public function searchStudentByDni(Request $request): JsonResponse
    {
        $staff = $request->user()?->staff;
        if (! $staff) {
            abort(403, 'Acceso denegado: no cuenta con perfil administrativo.');
        }

        $document = trim((string) $request->input('document'));
        if (strlen($document) < 6) {
            return response()->json(['found' => false]);
        }

        $user = User::with(['student.guardian'])->where('document', $document)->first();
        if (! $user) {
            return response()->json(['found' => false]);
        }

        $courseId = $request->input('scheduled_course_id');
        $isEnrolled = false;
        $enrolledCourseIds = [];
        if ($user->student) {
            $enrollments = Enrollment::where('student_id', $user->student->id)
                ->whereNotIn('status', [EnrollmentStatus::RETIRADO->value, EnrollmentStatus::ANULADO->value])
                ->with('scheduledCourse')
                ->get();

            if ($courseId) {
                $isEnrolled = $enrollments->contains(fn ($e) => (int) $e->scheduled_course_id === (int) $courseId);
            }

            $enrolledCourseIds = $enrollments->pluck('scheduledCourse.course_id')
                ->filter()
                ->unique()
                ->values()
                ->all();
        }

        $guardian = $user->student?->guardian;

        return response()->json([
            'found' => true,
            'document' => $user->document,
            'document_type' => $user->document_type->value,
            'full_name' => $user->full_name,
            'first_name' => $user->first_name,
            'paternal_surname' => $user->paternal_surname,
            'maternal_surname' => $user->maternal_surname,
            'birth_date' => $user->birth_date ? $user->birth_date->format('Y-m-d') : null,
            'phone' => $user->phone ?? '',
            'email' => $user->email ?? '',
            'guardian' => $guardian ? [
                'id' => $guardian->id,
                'document' => $guardian->document,
                'full_name' => $guardian->full_name,
                'first_name' => $guardian->first_name,
                'paternal_surname' => $guardian->paternal_surname,
                'maternal_surname' => $guardian->maternal_surname,
                'phone' => $guardian->phone ?? '',
                'email' => $guardian->email ?? '',
            ] : null,
            'already_enrolled' => $isEnrolled,
            'enrolled_course_ids' => $enrolledCourseIds,
        ]);
    }

    /**
     * Elimina (SoftDelete) una matrícula de un curso aperturado.
     * Exclusivo de Dirección General / Administrador General (Nivel 4).
     * Bloquea si el estudiante ya tiene asistencias registradas en esa apertura.
     */
    public function destroyEnrollment(Request $request, Enrollment $enrollment): RedirectResponse
    {
        $staff = $request->user()?->staff;
        if (! $staff || ! $staff->isAdmin()) {
            abort(403, 'Acceso denegado. Solo la Dirección General puede eliminar matrículas.');
        }

        $hasAttendances = Attendance::query()
            ->where('scheduled_course_id', $enrollment->scheduled_course_id)
            ->where('student_id', $enrollment->student_id)
            ->exists();

        if ($hasAttendances) {
            return back()->withErrors([
                'error' => 'No es posible eliminar la matrícula porque el estudiante ya tiene asistencias registradas en este curso; cambie su estado a retirado o anulado.',
            ]);
        }

        $studentName = $enrollment->student->user?->full_name ?? 'Estudiante';
        $enrollment->delete();

        return back()->with('success', "Matrícula de {$studentName} eliminada correctamente.");
    }

    /**
     * Actualiza el estado y observaciones de una matrícula siguiendo la jerarquía de cargos:
     * - Secretaría (Nivel 2): solo preinscrito y activo (no puede modificar matrículas en estados superiores)
     * - Coordinación (Nivel 3): preinscrito, activo, completado, convalidado, retirado (no anulado)
     * - Admin General (Nivel 4): todos los estados (incluido anulado)
     */
    public function updateEnrollmentStatus(Request $request, Enrollment $enrollment): RedirectResponse
    {
        $staff = $request->user()?->staff;
        if (! $staff) {
            abort(403, 'Acceso denegado: no cuenta con perfil administrativo.');
        }

        $scheduledCourse = $enrollment->scheduledCourse()->withTrashed()->with('schedules.classroom')->first();
        $branchId = $scheduledCourse?->branch_id;

        $validated = $request->validate([
            'status' => ['required', Rule::enum(EnrollmentStatus::class)],
            'notes' => ['nullable', 'string', 'max:1000'],
        ]);

        $newStatus = EnrollmentStatus::from($validated['status']);
        $currentStatus = $enrollment->status;

        if (! $this->canAssignEnrollmentStatus($staff, $newStatus, $branchId)
            || ! $this->canAssignEnrollmentStatus($staff, $currentStatus, $branchId)) {
            abort(403, 'No tiene autorización para aplicar este cambio de estado de matrícula en esta sede.');
        }

        // Si pasa a ocupar vacante física, verificar aforo del aula
        if (! $this->statusOccupiesSeat($currentStatus) && $this->statusOccupiesSeat($newStatus) && $scheduledCourse !== null) {
            $classroom = $scheduledCourse->schedules->first()?->classroom;
            if ($classroom !== null && $classroom->capacity !== null) {
                $occupiedSeats = $scheduledCourse->enrollments()
                    ->whereIn('status', [EnrollmentStatus::ACTIVO->value, EnrollmentStatus::PREINSCRITO->value])
                    ->where('id', '!=', $enrollment->id)
                    ->count();

                if ($occupiedSeats >= $classroom->capacity) {
                    return back()->withErrors([
                        'status' => "El aula \"{$classroom->name}\" ha alcanzado su aforo máximo ({$classroom->capacity} vacantes).",
                    ]);
                }
            }
        }

        $updateData = [
            'status' => $newStatus,
        ];

        if ($request->has('notes')) {
            $updateData['notes'] = ! empty($validated['notes']) ? trim($validated['notes']) : null;
        }

        $enrollment->update($updateData);

        return back()->with('success', 'Estado de matrícula actualizado.');
    }

    /**
     * Evalúa si el personal staff puede operar un estado de matrícula en la sede indicada.
     */
    protected function canAssignEnrollmentStatus(Staff $staff, EnrollmentStatus $status, ?int $branchId): bool
    {
        if ($staff->isAdmin()) {
            return true;
        }

        if ($branchId === null) {
            return false;
        }

        if ($staff->isCoordinador($branchId)) {
            return in_array($status, [
                EnrollmentStatus::PREINSCRITO,
                EnrollmentStatus::ACTIVO,
                EnrollmentStatus::COMPLETADO,
                EnrollmentStatus::CONVALIDADO,
                EnrollmentStatus::RETIRADO,
            ], true);
        }

        if ($staff->isSecretaria($branchId)) {
            return in_array($status, [
                EnrollmentStatus::PREINSCRITO,
                EnrollmentStatus::ACTIVO,
            ], true);
        }

        return false;
    }

    /**
     * Determina si un estado de matrícula ocupa un asiento físico en el aula.
     */
    protected function statusOccupiesSeat(EnrollmentStatus $status): bool
    {
        return in_array($status, [
            EnrollmentStatus::ACTIVO,
            EnrollmentStatus::PREINSCRITO,
        ], true);
    }

    /**
     * Registra un nuevo alumno junto a su apoderado opcional.
     * Accesible desde Secretaría hacia arriba (Nivel 2+: secre, coord, admin).
     */
    public function storeStudent(Request $request): RedirectResponse
    {
        $staff = $request->user()?->staff;
        if (! $this->canManageStudents($staff)) {
            abort(403, 'Acceso denegado. Solo Secretaría, Coordinación o Dirección General pueden registrar alumnos.');
        }

        $documentType = DocumentType::tryFrom((string) $request->input('document_type', DocumentType::DNI->value))
            ?? DocumentType::DNI;

        $documentRules = ['required', 'string', 'max:20'];
        if ($documentType === DocumentType::DNI) {
            $documentRules[] = 'regex:/^[0-9]{8}$/';
        }

        $validated = $request->validate([
            'first_name' => ['required', 'string', 'max:100'],
            'paternal_surname' => ['required', 'string', 'max:100'],
            'maternal_surname' => ['nullable', 'string', 'max:100'],
            'document_type' => ['nullable', Rule::enum(DocumentType::class)],
            'document' => $documentRules,
            'birth_date' => ['nullable', 'date'],
            'phone' => ['nullable', 'string', 'max:30'],
            'email' => ['nullable', 'email', 'max:255'],
            // Apoderado
            'has_guardian' => ['nullable', 'boolean'],
            'guardian_first_name' => ['nullable', 'string', 'max:100'],
            'guardian_paternal_surname' => ['nullable', 'string', 'max:100'],
            'guardian_maternal_surname' => ['nullable', 'string', 'max:100'],
            'guardian_document' => ['nullable', 'string', 'max:20', 'regex:/^[0-9]{8}$/'],
            'guardian_phone' => ['nullable', 'string', 'max:30'],
            'guardian_email' => ['nullable', 'email', 'max:255'],
        ]);

        $cleanDoc = trim($validated['document']);
        $existingUser = User::withTrashed()->where('document', $cleanDoc)->first();

        if ($existingUser) {
            return back()->withErrors(['document' => "Ya existe una persona registrada con el documento {$cleanDoc} ({$existingUser->full_name})."]);
        }

        // Prevalidar datos del apoderado ANTES de insertar cualquier registro (evita User huérfano)
        $hasGuardian = (bool) ($validated['has_guardian'] ?? false);
        $guardianDoc = $hasGuardian && ! empty($validated['guardian_document'])
            ? trim($validated['guardian_document'])
            : null;
        $existingGuardianUser = null;
        $guardianFirst = trim((string) ($validated['guardian_first_name'] ?? ''));
        $guardianPat = trim((string) ($validated['guardian_paternal_surname'] ?? ''));
        $guardianMat = trim((string) ($validated['guardian_maternal_surname'] ?? ''));

        if ($guardianDoc !== null) {
            if ($guardianDoc === $cleanDoc) {
                return back()->withErrors(['guardian_document' => 'El estudiante no puede ser su propio apoderado.']);
            }

            $existingGuardianUser = User::withTrashed()->where('document', $guardianDoc)->first();

            if (! $existingGuardianUser && ($guardianFirst === '' || $guardianPat === '')) {
                return back()->withErrors([
                    'guardian_first_name' => 'El nombre y apellido paterno del apoderado son requeridos cuando se registra un nuevo apoderado.',
                ]);
            }

            if ($existingGuardianUser?->trashed()) {
                return back()->withErrors([
                    'guardian_document' => "El documento {$guardianDoc} pertenece a un usuario inactivo/eliminado en el sistema.",
                ]);
            }
        }

        $username = $this->generateUniqueUsername('est_'.strtolower($cleanDoc));

        $fullName = DB::transaction(function () use (
            $validated,
            $cleanDoc,
            $documentType,
            $username,
            $guardianDoc,
            $existingGuardianUser,
            $guardianFirst,
            $guardianPat,
            $guardianMat,
        ): string {
            $user = User::create([
                'first_name' => trim($validated['first_name']),
                'paternal_surname' => trim($validated['paternal_surname']),
                'maternal_surname' => ! empty($validated['maternal_surname']) ? trim($validated['maternal_surname']) : null,
                'document' => $cleanDoc,
                'document_type' => $documentType,
                'birth_date' => ! empty($validated['birth_date']) ? $validated['birth_date'] : null,
                'phone' => ! empty($validated['phone']) ? trim($validated['phone']) : null,
                'email' => ! empty($validated['email']) ? trim($validated['email']) : null,
                'username' => $username,
                'password' => bcrypt($cleanDoc),
            ]);

            $guardianId = null;
            if ($guardianDoc !== null) {
                if ($existingGuardianUser) {
                    // Vincular sin sobreescribir datos ni crear fila falsa en students
                    $guardianId = $existingGuardianUser->id;
                } else {
                    $guardianUser = User::create([
                        'first_name' => $guardianFirst,
                        'paternal_surname' => $guardianPat,
                        'maternal_surname' => $guardianMat !== '' ? $guardianMat : null,
                        'document' => $guardianDoc,
                        'document_type' => DocumentType::DNI,
                        'phone' => ! empty($validated['guardian_phone']) ? trim($validated['guardian_phone']) : null,
                        'email' => ! empty($validated['guardian_email']) ? trim($validated['guardian_email']) : null,
                        'username' => $this->generateUniqueUsername('apod_'.strtolower($guardianDoc)),
                        'password' => bcrypt($guardianDoc),
                    ]);
                    $guardianId = $guardianUser->id;
                }
            }

            Student::create([
                'user_id' => $user->id,
                'guardian_id' => $guardianId,
            ]);

            return $user->full_name;
        });

        return back()->with('success', "Alumno {$fullName} registrado exitosamente.");
    }

    /**
     * Actualiza la información personal de un alumno y su apoderado.
     * Accesible desde Secretaría hacia arriba (Nivel 2+: secre, coord, admin) y restringido a su sede.
     */
    public function updateStudent(Request $request, Student $student): RedirectResponse
    {
        $staff = $request->user()?->staff;
        if (! $this->canManageStudents($staff) || ! $this->canAccessStudent($staff, $student)) {
            abort(403, 'Acceso denegado. No tiene autorización para modificar la ficha de este alumno.');
        }

        $user = $student->user;
        if (! $user) {
            abort(404, 'Usuario de estudiante no encontrado.');
        }

        $documentType = $request->filled('document_type')
            ? (DocumentType::tryFrom((string) $request->input('document_type')) ?? $user->document_type)
            : $user->document_type;

        $documentRules = ['required', 'string', 'max:20'];
        if ($documentType === DocumentType::DNI) {
            $documentRules[] = 'regex:/^[0-9]{8}$/';
        }

        $validated = $request->validate([
            'first_name' => ['required', 'string', 'max:100'],
            'paternal_surname' => ['required', 'string', 'max:100'],
            'maternal_surname' => ['nullable', 'string', 'max:100'],
            'document_type' => ['nullable', Rule::enum(DocumentType::class)],
            'document' => $documentRules,
            'birth_date' => ['nullable', 'date'],
            'phone' => ['nullable', 'string', 'max:30'],
            'email' => ['nullable', 'email', 'max:255'],
            // Apoderado
            'has_guardian' => ['nullable', 'boolean'],
            'guardian_first_name' => ['nullable', 'string', 'max:100'],
            'guardian_paternal_surname' => ['nullable', 'string', 'max:100'],
            'guardian_maternal_surname' => ['nullable', 'string', 'max:100'],
            'guardian_document' => ['nullable', 'string', 'max:20', 'regex:/^[0-9]{8}$/'],
            'guardian_phone' => ['nullable', 'string', 'max:30'],
            'guardian_email' => ['nullable', 'email', 'max:255'],
        ]);

        $cleanDoc = trim($validated['document']);

        // Validar documento único respecto a otros usuarios (incluyendo eliminados para evitar 500 SQL)
        $existing = User::withTrashed()
            ->where('document', $cleanDoc)
            ->where('id', '!=', $user->id)
            ->first();
        if ($existing) {
            return back()->withErrors(['document' => 'El documento ingresado ya está asignado a otro usuario en el sistema.']);
        }

        // Prevalidar apoderado ANTES de modificar BD
        $hasGuardian = (bool) ($validated['has_guardian'] ?? false);
        $guardianDoc = $hasGuardian && ! empty($validated['guardian_document'])
            ? trim($validated['guardian_document'])
            : null;
        $existingGuardianUser = null;
        $guardianFirst = trim((string) ($validated['guardian_first_name'] ?? ''));
        $guardianPat = trim((string) ($validated['guardian_paternal_surname'] ?? ''));
        $guardianMat = trim((string) ($validated['guardian_maternal_surname'] ?? ''));

        if ($guardianDoc !== null) {
            if ($guardianDoc === $cleanDoc) {
                return back()->withErrors(['guardian_document' => 'El estudiante no puede ser su propio apoderado.']);
            }

            $existingGuardianUser = User::withTrashed()->where('document', $guardianDoc)->first();

            if (! $existingGuardianUser && ($guardianFirst === '' || $guardianPat === '')) {
                return back()->withErrors([
                    'guardian_first_name' => 'El nombre y apellido paterno del apoderado son requeridos.',
                ]);
            }

            if ($existingGuardianUser?->trashed()) {
                return back()->withErrors([
                    'guardian_document' => "El documento {$guardianDoc} pertenece a un usuario inactivo/eliminado en el sistema.",
                ]);
            }
        }

        DB::transaction(function () use (
            $student,
            $user,
            $validated,
            $cleanDoc,
            $documentType,
            $guardianDoc,
            $existingGuardianUser,
            $guardianFirst,
            $guardianPat,
            $guardianMat,
        ): void {
            $oldAutoUsername = 'est_'.strtolower($user->document);
            $userUpdate = [
                'first_name' => trim($validated['first_name']),
                'paternal_surname' => trim($validated['paternal_surname']),
                'maternal_surname' => ! empty($validated['maternal_surname']) ? trim($validated['maternal_surname']) : null,
                'document' => $cleanDoc,
                'document_type' => $documentType,
                'birth_date' => ! empty($validated['birth_date']) ? $validated['birth_date'] : null,
                'phone' => ! empty($validated['phone']) ? trim($validated['phone']) : null,
                'email' => ! empty($validated['email']) ? trim($validated['email']) : null,
            ];

            if ($user->username === $oldAutoUsername && $cleanDoc !== $user->document) {
                $userUpdate['username'] = $this->generateUniqueUsername('est_'.strtolower($cleanDoc), $user->id);
            }

            $user->update($userUpdate);

            if ($guardianDoc !== null) {
                if ($existingGuardianUser) {
                    $guardianId = $existingGuardianUser->id;
                } else {
                    $guardianUser = User::create([
                        'first_name' => $guardianFirst,
                        'paternal_surname' => $guardianPat,
                        'maternal_surname' => $guardianMat !== '' ? $guardianMat : null,
                        'document' => $guardianDoc,
                        'document_type' => DocumentType::DNI,
                        'phone' => ! empty($validated['guardian_phone']) ? trim($validated['guardian_phone']) : null,
                        'email' => ! empty($validated['guardian_email']) ? trim($validated['guardian_email']) : null,
                        'username' => $this->generateUniqueUsername('apod_'.strtolower($guardianDoc)),
                        'password' => bcrypt($guardianDoc),
                    ]);
                    $guardianId = $guardianUser->id;
                }

                $student->update(['guardian_id' => $guardianId]);
            } else {
                $student->update(['guardian_id' => null]);
            }
        });

        $user->refresh();

        return back()->with('success', "Datos del alumno {$user->full_name} actualizados exitosamente.");
    }

    /**
     * Valida si el personal staff tiene nivel de Secretaría o superior (Nivel 2+) para gestionar alumnos.
     */
    protected function canManageStudents(?Staff $staff): bool
    {
        return (bool) ($staff && ($staff->isAdmin() || $staff->isCoordinador() || $staff->isSecretaria()));
    }

    /**
     * Verifica si el personal staff puede acceder/editar la ficha de un alumno según su sede.
     */
    protected function canAccessStudent(?Staff $staff, Student $student): bool
    {
        if (! $staff) {
            return false;
        }

        if ($staff->isAdmin()) {
            return true;
        }

        if ($staff->branch_id === null) {
            return false;
        }

        $branchId = $staff->branch_id;

        if ($student->enrollments()->whereHas('scheduledCourse', fn ($q) => $q->withTrashed()->where('branch_id', $branchId))->exists()) {
            return true;
        }

        if ($student->studentCareers()->where('branch_id', $branchId)->exists()) {
            return true;
        }

        // Si el alumno aún no tiene matrículas ni carreras asignadas (recién registrado), es accesible
        return ! $student->enrollments()->exists() && ! $student->studentCareers()->exists();
    }

    /**
     * Genera un username único (incluyendo usuarios soft-deleted) para evitar colisiones SQL.
     */
    protected function generateUniqueUsername(string $baseUsername, ?int $ignoreUserId = null): string
    {
        $candidate = $baseUsername;
        $suffix = 1;

        while (User::withTrashed()
            ->where('username', $candidate)
            ->when($ignoreUserId !== null, fn ($q) => $q->where('id', '!=', $ignoreUserId))
            ->exists()) {
            $candidate = $baseUsername.'_'.$suffix;
            $suffix++;
        }

        return $candidate;
    }

    /**
     * Convierte una lista de nombres de días en una cadena legible en español.
     *
     * @param  list<string>  $days
     */
    private static function formatDaysList(array $days): string
    {
        if (empty($days)) {
            return '';
        }

        if (count($days) === 1) {
            return $days[0];
        }

        if (count($days) === 2) {
            return "{$days[0]} y {$days[1]}";
        }

        $lastDay = array_pop($days);

        return implode(', ', $days)." y {$lastDay}";
    }

    /**
     * Parsea un nombre completo (formato peruano con o sin coma) en nombres y apellidos.
     * Exige obligatoriamente al menos un apellido y un nombre.
     * Soporta:
     * - "Apellidos, Nombres" (ej: "Gómez Morales, Carlos Raúl" o "Quispe, Juan")
     * - "Nombres Apellidos" (ej: "Carlos Raúl Gómez Morales", "Rosa Maria Benitez", "Carlos Gómez")
     *
     * @return array{first_name: string, paternal_surname: string, maternal_surname: ?string}|null
     */
    public static function parseStudentName(string $fullName): ?array
    {
        $fullName = trim($fullName);
        if ($fullName === '') {
            return null;
        }

        if (str_contains($fullName, ',')) {
            [$surnamesPart, $namesPart] = array_map('trim', explode(',', $fullName, 2));

            if ($surnamesPart === '' || $namesPart === '') {
                return null;
            }

            $surnameWords = array_values(array_filter(explode(' ', $surnamesPart), fn ($w) => $w !== ''));
            if (empty($surnameWords)) {
                return null;
            }

            $paternal = $surnameWords[0];
            $maternal = count($surnameWords) > 1 ? implode(' ', array_slice($surnameWords, 1)) : null;

            return [
                'first_name' => $namesPart,
                'paternal_surname' => $paternal,
                'maternal_surname' => $maternal,
            ];
        }

        $words = array_values(array_filter(explode(' ', $fullName), fn ($w) => $w !== ''));

        // Se exige al menos 2 palabras (un nombre y al menos un apellido) para evitar datos incompletos o apellidos al azar
        if (count($words) < 2) {
            return null;
        }

        if (count($words) === 2) {
            return [
                'first_name' => $words[0],
                'paternal_surname' => $words[1],
                'maternal_surname' => null,
            ];
        }

        if (count($words) === 3) {
            return [
                'first_name' => $words[0],
                'paternal_surname' => $words[1],
                'maternal_surname' => $words[2],
            ];
        }

        // 4 o más palabras: los dos últimos son apellidos paterno y materno
        $maternal = array_pop($words);
        $paternal = array_pop($words);
        $firstName = implode(' ', $words);

        return [
            'first_name' => $firstName,
            'paternal_surname' => $paternal,
            'maternal_surname' => $maternal,
        ];
    }
}
