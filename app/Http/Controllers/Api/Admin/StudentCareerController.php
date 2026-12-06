<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Admin;

use App\Enums\EnrollmentStatus;
use App\Enums\StudentCareerStatus;
use App\Http\Controllers\Controller;
use App\Http\Resources\Admin\StudentCareerResource;
use App\Models\Career;
use App\Models\Course;
use App\Models\Enrollment;
use App\Models\Module;
use App\Models\Staff;
use App\Models\StudentCareer;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\Pivot;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class StudentCareerController extends Controller
{
    /**
     * Lista expedientes de admisión a carreras con select/with estricto, filtros y paginación opcional.
     */
    public function index(Request $request): JsonResponse
    {
        $staff = $this->requireStaff($request);

        $validated = $request->validate([
            'branch_id' => ['nullable', 'integer', Rule::exists('branches', 'id')->whereNull('deleted_at')->where('is_active', true)],
            'career_id' => ['nullable', 'integer', Rule::exists('careers', 'id')->whereNull('deleted_at')],
            'student_id' => ['nullable', 'integer', Rule::exists('students', 'id')->whereNull('deleted_at')],
            'status' => ['nullable', Rule::enum(StudentCareerStatus::class)],
            'search' => ['nullable', 'string', 'max:120'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $requestedBranchId = isset($validated['branch_id']) ? (int) $validated['branch_id'] : null;

        if (! $staff->isAdmin()) {
            if ($staff->branch_id === null) {
                return response()->json(['data' => []]);
            }

            if ($requestedBranchId !== null && $requestedBranchId !== $staff->branch_id) {
                abort(403, 'No tienes permisos para consultar admisiones de otra sede.');
            }

            $branchFilterId = $staff->branch_id;
        } else {
            $branchFilterId = $requestedBranchId;
        }

        $query = StudentCareer::query()
            ->select(['id', 'student_id', 'career_id', 'branch_id', 'admission_date', 'status'])
            ->whereHas('student')
            ->whereHas('career')
            ->whereHas('branch', fn (Builder $q) => $q->where('is_active', true))
            ->with([
                'student:id,user_id',
                'student.user:id,first_name,paternal_surname,maternal_surname,document,document_type',
                'career:id,name,duration_in_weeks',
                'branch:id,name',
            ])
            ->withCount('enrollments');

        if ($branchFilterId !== null) {
            $query->where('branch_id', $branchFilterId);
        }

        if (isset($validated['career_id'])) {
            $query->where('career_id', (int) $validated['career_id']);
        }

        if (isset($validated['student_id'])) {
            $query->where('student_id', (int) $validated['student_id']);
        }

        if (isset($validated['status'])) {
            $query->where('status', (string) $validated['status']);
        }

        $search = isset($validated['search']) ? trim((string) $validated['search']) : '';
        if ($search !== '') {
            $like = '%'.mb_strtolower($search).'%';
            $query->where(function (Builder $q) use ($like): void {
                $q->whereHas('student.user', function (Builder $userQuery) use ($like): void {
                    $userQuery->whereRaw('LOWER(first_name) LIKE ?', [$like])
                        ->orWhereRaw('LOWER(paternal_surname) LIKE ?', [$like])
                        ->orWhereRaw('LOWER(COALESCE(maternal_surname, \'\')) LIKE ?', [$like])
                        ->orWhereRaw('LOWER(document) LIKE ?', [$like]);
                })
                    ->orWhereHas('career', fn (Builder $careerQuery) => $careerQuery->whereRaw('LOWER(name) LIKE ?', [$like]));
            });
        }

        $query->orderByDesc('admission_date')->orderByDesc('id');

        if (isset($validated['per_page'])) {
            $paginator = $query->paginate((int) $validated['per_page']);

            return response()->json([
                'data' => StudentCareerResource::collection($paginator->items())->resolve($request),
                'meta' => [
                    'current_page' => $paginator->currentPage(),
                    'last_page' => $paginator->lastPage(),
                    'per_page' => $paginator->perPage(),
                    'total' => $paginator->total(),
                ],
            ]);
        }

        $records = $query->get();

        return response()->json([
            'data' => StudentCareerResource::collection($records)->resolve($request),
        ]);
    }

    /**
     * Devuelve el detalle del expediente de carrera incluyendo el progreso curricular por módulos/cursos.
     */
    public function show(Request $request, StudentCareer $studentCareer): JsonResponse
    {
        $staff = $this->requireStaff($request);
        $this->authorizeBranchAccess($staff, $studentCareer->branch_id);

        $loaded = StudentCareer::query()
            ->select(['id', 'student_id', 'career_id', 'branch_id', 'admission_date', 'status'])
            ->whereKey($studentCareer->id)
            ->with([
                'student:id,user_id',
                'student.user:id,first_name,paternal_surname,maternal_surname,document,document_type',
                'career:id,name,duration_in_weeks',
                'career.modules' => function ($q): void {
                    $q->select(['modules.id', 'modules.name', 'modules.duration_in_weeks'])
                        ->orderBy('career_module.order')
                        ->orderBy('modules.id');
                },
                'career.modules.courses' => function ($q): void {
                    $q->select(['id', 'module_id', 'name', 'duration_in_weeks'])
                        ->where('is_workshop', false)
                        ->orderBy('id');
                },
                'branch:id,name',
                'enrollments' => function ($q): void {
                    $q->select(['id', 'scheduled_course_id', 'student_id', 'student_career_id', 'module_id', 'enrollment_date', 'status', 'notes'])
                        ->whereHas('scheduledCourse', fn (Builder $sc) => $sc->whereHas('course')->whereHas('branch'))
                        ->orderByDesc('enrollment_date')
                        ->orderByDesc('id');
                },
                'enrollments.scheduledCourse:id,branch_id,course_id',
                'enrollments.scheduledCourse.branch:id,name',
                'enrollments.scheduledCourse.course:id,name',
            ])
            ->withCount('enrollments')
            ->firstOrFail();

        $progress = $this->buildCurricularProgress($loaded);

        return response()->json([
            'data' => (new StudentCareerResource($loaded))->withProgress($progress)->resolve($request),
        ]);
    }

    /**
     * Admite un estudiante a una carrera técnica en una sede habilitada (o reactiva si estaba retirado).
     */
    public function store(Request $request): JsonResponse
    {
        $staff = $this->requireEnrollmentStaff($request);
        $todayInPeru = Carbon::now('America/Lima')->toDateString();

        $validated = $request->validate([
            'student_id' => ['required', 'integer', Rule::exists('students', 'id')->whereNull('deleted_at')],
            'career_id' => ['required', 'integer', Rule::exists('careers', 'id')->whereNull('deleted_at')],
            'branch_id' => [
                Rule::requiredIf($staff->isAdmin()),
                'nullable',
                'integer',
                Rule::exists('branches', 'id')->whereNull('deleted_at')->where('is_active', true),
            ],
            'admission_date' => ['nullable', 'date_format:Y-m-d', 'before_or_equal:'.$todayInPeru],
            'status' => ['nullable', Rule::enum(StudentCareerStatus::class)],
        ]);

        $branchId = $staff->isAdmin()
            ? (int) $validated['branch_id']
            : (int) ($validated['branch_id'] ?? $staff->branch_id);

        $this->authorizeBranchAccess($staff, $branchId);

        $status = isset($validated['status'])
            ? StudentCareerStatus::from((string) $validated['status'])
            : StudentCareerStatus::ACTIVO;

        $this->authorizeStatusAssignment($staff, $status);

        $careerId = (int) $validated['career_id'];
        $studentId = (int) $validated['student_id'];
        $admissionDate = isset($validated['admission_date'])
            ? (string) $validated['admission_date']
            : $todayInPeru;

        $this->assertCareerAvailableInBranch($careerId, $branchId);

        /** @var array{0: StudentCareer, 1: bool} $result */
        $result = DB::transaction(function () use (
            $studentId,
            $careerId,
            $branchId,
            $admissionDate,
            $status,
            $staff
        ): array {
            $existing = StudentCareer::query()
                ->where('student_id', $studentId)
                ->where('career_id', $careerId)
                ->first();

            if ($existing !== null) {
                if ($existing->status !== StudentCareerStatus::RETIRADO) {
                    throw ValidationException::withMessages([
                        'career_id' => 'El estudiante ya cuenta con un expediente vigente en esta carrera.',
                    ]);
                }

                if (! $staff->isAdmin() && $existing->branch_id !== $branchId) {
                    abort(403, 'El expediente retirado pertenece a otra sede; solo Dirección General puede trasladarlo.');
                }

                $existing->update([
                    'branch_id' => $branchId,
                    'admission_date' => $admissionDate,
                    'status' => $status,
                ]);

                return [$existing, true];
            }

            $created = StudentCareer::query()->create([
                'student_id' => $studentId,
                'career_id' => $careerId,
                'branch_id' => $branchId,
                'admission_date' => $admissionDate,
                'status' => $status,
            ]);

            return [$created, false];
        });

        [$studentCareer, $wasReactivated] = $result;

        $this->loadSummaryRelations($studentCareer);

        return response()->json([
            'message' => $wasReactivated
                ? 'Expediente de carrera reactivado correctamente.'
                : 'Estudiante admitido a la carrera correctamente.',
            'reactivated' => $wasReactivated,
            'data' => (new StudentCareerResource($studentCareer))->resolve($request),
        ], $wasReactivated ? 200 : 201);
    }

    /**
     * Actualiza el estado, fecha de admisión o sede (traslado solo Admin) de un expediente de carrera.
     */
    public function update(Request $request, StudentCareer $studentCareer): JsonResponse
    {
        $staff = $this->requireEnrollmentStaff($request);
        $this->authorizeBranchAccess($staff, $studentCareer->branch_id);

        // Impide que un rol inferior altere un expediente ya en estado superior (ej. egresado/titulado)
        $this->authorizeStatusAssignment($staff, $studentCareer->status);

        $todayInPeru = Carbon::now('America/Lima')->toDateString();

        $validated = $request->validate([
            'status' => ['required', Rule::enum(StudentCareerStatus::class)],
            'admission_date' => ['sometimes', 'date_format:Y-m-d', 'before_or_equal:'.$todayInPeru],
            'branch_id' => [
                'sometimes',
                'integer',
                Rule::exists('branches', 'id')->whereNull('deleted_at')->where('is_active', true),
            ],
        ]);

        $targetStatus = StudentCareerStatus::from((string) $validated['status']);
        $this->authorizeStatusAssignment($staff, $targetStatus);

        $targetBranchId = isset($validated['branch_id'])
            ? (int) $validated['branch_id']
            : $studentCareer->branch_id;

        if ($targetBranchId !== $studentCareer->branch_id) {
            abort_if(! $staff->isAdmin(), 403, 'Solo Dirección General puede trasladar un expediente a otra sede.');
            $this->assertCareerAvailableInBranch($studentCareer->career_id, $targetBranchId);
        }

        $payload = [
            'status' => $targetStatus,
            'branch_id' => $targetBranchId,
        ];

        if (isset($validated['admission_date'])) {
            $payload['admission_date'] = (string) $validated['admission_date'];
        }

        $studentCareer->update($payload);

        $this->loadSummaryRelations($studentCareer);

        return response()->json([
            'message' => 'Expediente de carrera actualizado correctamente.',
            'data' => (new StudentCareerResource($studentCareer))->resolve($request),
        ]);
    }

    /**
     * Anula (SoftDelete) un expediente de carrera (solo Admin General).
     * Bloquea si tiene matrículas vinculadas.
     */
    public function destroy(Request $request, StudentCareer $studentCareer): JsonResponse
    {
        $staff = $this->requireStaff($request);
        abort_if(! $staff->isAdmin(), 403, 'Solo Dirección General puede anular admisiones a carreras.');

        if ($studentCareer->enrollments()->exists()) {
            throw ValidationException::withMessages([
                'student_career' => 'No se puede anular la admisión porque el estudiante ya tiene matrículas vinculadas a esta carrera.',
            ]);
        }

        $studentCareer->delete();

        return response()->json([
            'message' => 'Admisión a carrera anulada correctamente.',
        ]);
    }

    /**
     * Calcula el avance curricular real del estudiante sobre los módulos y cursos de la carrera.
     *
     * @return array<string, mixed>
     */
    private function buildCurricularProgress(StudentCareer $studentCareer): array
    {
        $modules = $studentCareer->career->modules;
        $courseIds = [];

        foreach ($modules as $module) {
            foreach ($module->courses as $course) {
                $courseIds[] = $course->id;
            }
        }

        /** @var array<int, array{status: string, enrollment_id: int, priority: int}> $bestByCourse */
        $bestByCourse = [];

        if ($courseIds !== []) {
            $studentEnrollments = Enrollment::query()
                ->select(['id', 'scheduled_course_id', 'student_id', 'student_career_id', 'status'])
                ->where('student_id', $studentCareer->student_id)
                ->whereHas('scheduledCourse', fn (Builder $sc) => $sc->whereIn('course_id', $courseIds))
                ->with(['scheduledCourse:id,course_id'])
                ->get();

            foreach ($studentEnrollments as $enr) {
                $courseId = $enr->scheduledCourse->course_id;
                [$labelStatus, $priority] = match ($enr->status) {
                    EnrollmentStatus::COMPLETADO => ['completado', 4],
                    EnrollmentStatus::CONVALIDADO => ['convalidado', 3],
                    EnrollmentStatus::ACTIVO, EnrollmentStatus::PREINSCRITO => ['en_curso', 2],
                    EnrollmentStatus::RETIRADO, EnrollmentStatus::ANULADO => ['pendiente', 1],
                };

                if (! isset($bestByCourse[$courseId]) || $priority > $bestByCourse[$courseId]['priority']) {
                    $bestByCourse[$courseId] = [
                        'status' => $labelStatus,
                        'enrollment_id' => $enr->id,
                        'priority' => $priority,
                    ];
                }
            }
        }

        $totalCourses = 0;
        $completedCourses = 0;
        $inProgressCourses = 0;
        $completedModules = 0;
        $modulesOutput = [];

        foreach ($modules as $module) {
            /** @var Module $module */
            $moduleCourses = [];
            $moduleTotal = 0;
            $moduleCompleted = 0;

            foreach ($module->courses as $course) {
                /** @var Course $course */
                $totalCourses++;
                $moduleTotal++;

                $record = $bestByCourse[$course->id] ?? null;
                $courseStatus = $record !== null ? $record['status'] : 'pendiente';
                $enrollmentId = ($record !== null && $courseStatus !== 'pendiente') ? $record['enrollment_id'] : null;

                if ($courseStatus === 'completado' || $courseStatus === 'convalidado') {
                    $completedCourses++;
                    $moduleCompleted++;
                } elseif ($courseStatus === 'en_curso') {
                    $inProgressCourses++;
                }

                $moduleCourses[] = [
                    'id' => $course->id,
                    'name' => $course->name,
                    'duration_in_weeks' => $course->duration_in_weeks,
                    'status' => $courseStatus,
                    'enrollment_id' => $enrollmentId,
                ];
            }

            $isModuleCompleted = $moduleTotal > 0 && $moduleCompleted === $moduleTotal;
            if ($isModuleCompleted) {
                $completedModules++;
            }

            $pivot = $module->getRelationValue('pivot');
            $pivotOrder = $pivot instanceof Pivot ? $pivot->getAttribute('order') : null;

            $modulesOutput[] = [
                'id' => $module->id,
                'name' => $module->name,
                'order' => $pivotOrder !== null ? (int) $pivotOrder : null,
                'duration_in_weeks' => $module->duration_in_weeks,
                'is_completed' => $isModuleCompleted,
                'courses' => $moduleCourses,
            ];
        }

        $pendingCourses = $totalCourses - $completedCourses - $inProgressCourses;
        $percentage = $totalCourses > 0 ? round(($completedCourses / $totalCourses) * 100, 1) : 0.0;

        return [
            'total_modules' => $modules->count(),
            'completed_modules' => $completedModules,
            'total_courses' => $totalCourses,
            'completed_courses' => $completedCourses,
            'in_progress_courses' => $inProgressCourses,
            'pending_courses' => $pendingCourses,
            'completion_percentage' => $percentage,
            'modules' => $modulesOutput,
        ];
    }

    private function assertCareerAvailableInBranch(int $careerId, int $branchId): void
    {
        $isAvailable = Career::query()
            ->whereKey($careerId)
            ->whereHas('branches', fn (Builder $q) => $q->where('branches.id', $branchId))
            ->exists();

        if (! $isAvailable) {
            throw ValidationException::withMessages([
                'career_id' => 'La carrera seleccionada no está habilitada para dictarse en esta sede.',
            ]);
        }
    }

    private function requireStaff(Request $request): Staff
    {
        $staff = $request->user()?->staff;
        abort_if(! $staff instanceof Staff, 403, 'Acceso restringido al personal administrativo.');

        return $staff;
    }

    private function requireEnrollmentStaff(Request $request): Staff
    {
        $staff = $this->requireStaff($request);
        abort_if(
            ! $staff->isAdmin() && ! $staff->isCoordinador() && ! $staff->isSecretaria(),
            403,
            'No tienes permisos para gestionar admisiones a carreras.'
        );

        return $staff;
    }

    private function authorizeBranchAccess(Staff $staff, int $branchId): void
    {
        abort_if(
            ! $staff->isAdmin() && $staff->branch_id !== $branchId,
            403,
            'No tienes permisos para operar expedientes de otra sede.'
        );
    }

    private function authorizeStatusAssignment(Staff $staff, StudentCareerStatus $status): void
    {
        if ($staff->isAdmin()) {
            return;
        }

        if ($staff->isCoordinador()) {
            abort_if(
                $status === StudentCareerStatus::TITULADO,
                403,
                'Solo Dirección General puede gestionar expedientes con estado Titulado.'
            );

            return;
        }

        // Secretaría (Nivel 2) solo puede gestionar activo y en_reserva
        abort_if(
            ! in_array($status, [StudentCareerStatus::ACTIVO, StudentCareerStatus::EN_RESERVA], true),
            403,
            'Secretaría Académica solo puede gestionar estados Activo y En Reserva.'
        );
    }

    private function loadSummaryRelations(StudentCareer $studentCareer): void
    {
        $studentCareer->load([
            'student:id,user_id',
            'student.user:id,first_name,paternal_surname,maternal_surname,document,document_type',
            'career:id,name,duration_in_weeks',
            'branch:id,name',
        ])->loadCount('enrollments');
    }
}
