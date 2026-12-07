<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Admin;

use App\Enums\StudentCareerStatus;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\Admin\StudentCareer\StoreStudentCareerRequest;
use App\Http\Requests\Api\Admin\StudentCareer\UpdateStudentCareerRequest;
use App\Http\Resources\Admin\StudentCareerResource;
use App\Models\Staff;
use App\Models\StudentCareer;
use App\Services\StudentCareerProgressService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class StudentCareerController extends Controller
{
    public function __construct(
        private readonly StudentCareerProgressService $careerProgress,
    ) {}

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

        return response()->json([
            'data' => StudentCareerResource::collection($query->get())->resolve($request),
        ]);
    }

    /**
     * Devuelve el detalle del expediente de carrera incluyendo el progreso curricular por módulos/cursos.
     */
    public function show(Request $request, StudentCareer $studentCareer): JsonResponse
    {
        $staff = $this->requireStaff($request);
        $this->authorizeBranchAccess($staff, $studentCareer->branch_id);

        $loaded = $this->careerProgress->loadWithCurricularRelations($studentCareer->id);
        $progress = $this->careerProgress->buildProgress($loaded);

        return response()->json([
            'data' => (new StudentCareerResource($loaded))->withProgress($progress)->resolve($request),
        ]);
    }

    /**
     * Admite un estudiante a una carrera técnica en una sede habilitada (o reactiva si estaba retirado).
     */
    public function store(StoreStudentCareerRequest $request): JsonResponse
    {
        $staff = $this->requireStaff($request);
        $validated = $request->validated();
        $todayInPeru = Carbon::now('America/Lima')->toDateString();

        $branchId = $staff->isAdmin()
            ? (int) $validated['branch_id']
            : (int) ($validated['branch_id'] ?? $staff->branch_id);

        $this->authorizeBranchAccess($staff, $branchId);

        $status = isset($validated['status'])
            ? StudentCareerStatus::from((string) $validated['status'])
            : StudentCareerStatus::ACTIVO;

        $this->authorizeStatusAssignment($staff, $status);

        [$studentCareer, $wasReactivated] = $this->careerProgress->admitOrReactivate(
            studentId: (int) $validated['student_id'],
            careerId: (int) $validated['career_id'],
            branchId: $branchId,
            admissionDate: isset($validated['admission_date']) ? (string) $validated['admission_date'] : $todayInPeru,
            status: $status,
            allowCrossBranchReactivation: $staff->isAdmin(),
        );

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
    public function update(UpdateStudentCareerRequest $request, StudentCareer $studentCareer): JsonResponse
    {
        $staff = $this->requireStaff($request);
        $validated = $request->validated();

        $targetStatus = StudentCareerStatus::from((string) $validated['status']);
        $this->authorizeStatusAssignment($staff, $targetStatus);

        $targetBranchId = isset($validated['branch_id'])
            ? (int) $validated['branch_id']
            : $studentCareer->branch_id;

        if ($targetBranchId !== $studentCareer->branch_id) {
            abort_if(! $staff->isAdmin(), 403, 'Solo Dirección General puede trasladar un expediente a otra sede.');
            $this->careerProgress->assertCareerAvailableInBranch($studentCareer->career_id, $targetBranchId);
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
