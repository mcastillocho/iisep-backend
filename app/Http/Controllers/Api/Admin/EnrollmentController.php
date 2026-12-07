<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Admin;

use App\Enums\EnrollmentStatus;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\Admin\Enrollment\StoreEnrollmentRequest;
use App\Http\Requests\Api\Admin\Enrollment\UpdateEnrollmentStatusRequest;
use App\Http\Resources\Admin\EnrollmentResource;
use App\Models\Enrollment;
use App\Models\ScheduledCourse;
use App\Models\Staff;
use App\Services\EnrollmentService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;

class EnrollmentController extends Controller
{
    public function __construct(
        private readonly EnrollmentService $enrollments,
    ) {}

    /**
     * Lista matrículas con filtros por sede, apertura, alumno, estado y paginación opcional.
     */
    public function index(Request $request): JsonResponse
    {
        $staff = $this->requireStaff($request);

        $validated = $request->validate([
            'branch_id' => ['nullable', 'integer', Rule::exists('branches', 'id')->whereNull('deleted_at')->where('is_active', true)],
            'scheduled_course_id' => ['nullable', 'integer', Rule::exists('scheduled_courses', 'id')->whereNull('deleted_at')],
            'student_id' => ['nullable', 'integer', Rule::exists('students', 'id')->whereNull('deleted_at')],
            'status' => ['nullable', Rule::enum(EnrollmentStatus::class)],
            'search' => ['nullable', 'string', 'max:120'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $requestedBranchId = isset($validated['branch_id']) ? (int) $validated['branch_id'] : null;

        if (! $staff->isAdmin()) {
            if ($staff->branch_id === null) {
                return response()->json(['data' => []]);
            }
            if ($requestedBranchId !== null && $requestedBranchId !== $staff->branch_id) {
                abort(403, 'No tienes permisos para consultar matrículas de otra sede.');
            }
            $branchFilterId = $staff->branch_id;
        } else {
            $branchFilterId = $requestedBranchId;
        }

        $query = $this->applyBaseRelations(Enrollment::query())
            ->whereHas('student')
            ->whereHas('scheduledCourse', function (Builder $sc) use ($branchFilterId): void {
                $sc->whereHas('course')
                    ->whereHas('branch', fn (Builder $b) => $b->where('is_active', true));

                if ($branchFilterId !== null) {
                    $sc->where('branch_id', $branchFilterId);
                }
            });

        if (isset($validated['scheduled_course_id'])) {
            $query->where('scheduled_course_id', (int) $validated['scheduled_course_id']);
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
                $q->whereHas('student.user', function (Builder $u) use ($like): void {
                    $u->whereRaw('LOWER(first_name) LIKE ?', [$like])
                        ->orWhereRaw('LOWER(paternal_surname) LIKE ?', [$like])
                        ->orWhereRaw('LOWER(COALESCE(maternal_surname, \'\')) LIKE ?', [$like])
                        ->orWhereRaw('LOWER(document) LIKE ?', [$like]);
                })
                    ->orWhereHas('scheduledCourse.course', fn (Builder $c) => $c->whereRaw('LOWER(name) LIKE ?', [$like]));
            });
        }

        $query->orderByDesc('enrollment_date')->orderByDesc('id');

        if (isset($validated['per_page'])) {
            $paginator = $query->paginate((int) $validated['per_page']);

            return response()->json([
                'data' => EnrollmentResource::collection($paginator->items())->resolve($request),
                'meta' => [
                    'current_page' => $paginator->currentPage(),
                    'last_page' => $paginator->lastPage(),
                    'per_page' => $paginator->perPage(),
                    'total' => $paginator->total(),
                ],
            ]);
        }

        return response()->json([
            'data' => EnrollmentResource::collection($query->get())->resolve($request),
        ]);
    }

    /**
     * Devuelve el detalle de una matrícula específica.
     */
    public function show(Request $request, Enrollment $enrollment): JsonResponse
    {
        $staff = $this->requireStaff($request);
        $branchId = $enrollment->scheduledCourse()->withTrashed()->value('branch_id');
        abort_if($branchId === null, 404);
        abort_if(
            ! $staff->isAdmin() && $staff->branch_id !== (int) $branchId,
            403,
            'No tienes permisos para consultar matrículas de otra sede.'
        );

        $loaded = $this->applyBaseRelations(
            Enrollment::query()->whereKey($enrollment->id)
        )->firstOrFail();

        return response()->json([
            'data' => (new EnrollmentResource($loaded))->resolve($request),
        ]);
    }

    /**
     * Registra (o reactiva tras retiro/anulación) la matrícula de un estudiante en una apertura.
     */
    public function store(StoreEnrollmentRequest $request): JsonResponse
    {
        $staff = $this->requireStaff($request);
        $validated = $request->validated();
        $todayInPeru = Carbon::now('America/Lima')->toDateString();

        $scheduledCourse = ScheduledCourse::query()
            ->select(['id', 'branch_id', 'course_id'])
            ->with([
                'course:id,module_id,name',
                'schedules:id,scheduled_course_id,classroom_id',
                'schedules.classroom:id,name,capacity',
            ])
            ->findOrFail((int) $validated['scheduled_course_id']);

        $status = isset($validated['status'])
            ? EnrollmentStatus::from((string) $validated['status'])
            : EnrollmentStatus::ACTIVO;

        abort_if(
            ! $this->canAssignStatus($staff, $status, $scheduledCourse->branch_id),
            403,
            'No tiene autorización para registrar matrículas con ese estado en esta sede.'
        );

        [$enrollment, $wasReactivated] = $this->enrollments->enrollOrReactivate(
            scheduledCourse: $scheduledCourse,
            validated: $validated,
            status: $status,
            todayInPeru: $todayInPeru,
        );

        $loaded = $this->applyBaseRelations(Enrollment::query()->whereKey($enrollment->id))->firstOrFail();

        return response()->json([
            'message' => $wasReactivated
                ? 'Matrícula reactivada correctamente.'
                : 'Matrícula registrada correctamente.',
            'reactivated' => $wasReactivated,
            'data' => (new EnrollmentResource($loaded))->resolve($request),
        ], $wasReactivated ? 200 : 201);
    }

    /**
     * Cambia el estado y notas de una matrícula respetando jerarquía y aforo.
     */
    public function updateStatus(UpdateEnrollmentStatusRequest $request, Enrollment $enrollment): JsonResponse
    {
        $staff = $this->requireStaff($request);

        $scheduledCourse = $enrollment->scheduledCourse()
            ->withTrashed()
            ->select(['id', 'branch_id'])
            ->with(['schedules:id,scheduled_course_id,classroom_id', 'schedules.classroom:id,name,capacity'])
            ->first();

        abort_if($scheduledCourse === null, 404);

        $validated = $request->validated();
        $newStatus = EnrollmentStatus::from((string) $validated['status']);

        abort_if(
            ! $this->canAssignStatus($staff, $enrollment->status, $scheduledCourse->branch_id)
            || ! $this->canAssignStatus($staff, $newStatus, $scheduledCourse->branch_id),
            403,
            'No tiene autorización para asignar o modificar matrículas con ese estado en esta sede.'
        );

        $this->enrollments->updateStatus(
            enrollment: $enrollment,
            scheduledCourse: $scheduledCourse,
            newStatus: $newStatus,
            hasNotes: array_key_exists('notes', $validated),
            notes: $validated['notes'] ?? null,
        );

        $loaded = $this->applyBaseRelations(Enrollment::query()->whereKey($enrollment->id))->firstOrFail();

        return response()->json([
            'message' => 'Estado de matrícula actualizado correctamente.',
            'data' => (new EnrollmentResource($loaded))->resolve($request),
        ]);
    }

    /**
     * Elimina lógicamente una matrícula (solo Admin General; bloquea si ya tiene asistencias).
     */
    public function destroy(Request $request, Enrollment $enrollment): JsonResponse
    {
        $staff = $this->requireStaff($request);
        abort_if(! $staff->isAdmin(), 403, 'Solo Dirección General puede eliminar registros de matrícula.');

        $this->enrollments->deleteEnrollment($enrollment);

        return response()->json([
            'message' => 'Registro de matrícula eliminado correctamente.',
        ]);
    }

    /**
     * @param  Builder<Enrollment>  $query
     * @return Builder<Enrollment>
     */
    private function applyBaseRelations(Builder $query): Builder
    {
        return $query
            ->select([
                'id',
                'scheduled_course_id',
                'student_id',
                'student_career_id',
                'module_id',
                'guardian_id',
                'enrollment_date',
                'status',
                'notes',
            ])
            ->with([
                'student:id,user_id',
                'student.user:id,first_name,paternal_surname,maternal_surname,document,document_type',
                'scheduledCourse:id,branch_id,course_id',
                'scheduledCourse.branch:id,name',
                'scheduledCourse.course:id,name',
                'guardian:id,first_name,paternal_surname,maternal_surname,document,phone,email',
            ]);
    }

    private function canAssignStatus(Staff $staff, EnrollmentStatus $status, int $branchId): bool
    {
        if ($staff->isAdmin()) {
            return true;
        }

        if ($staff->isCoordinador($branchId)) {
            return $status !== EnrollmentStatus::ANULADO;
        }

        if ($staff->isSecretaria($branchId)) {
            return in_array($status, [EnrollmentStatus::PREINSCRITO, EnrollmentStatus::ACTIVO], true);
        }

        return false;
    }

    private function requireStaff(Request $request): Staff
    {
        $staff = $request->user()?->staff;
        abort_if(! $staff instanceof Staff, 403, 'Acceso restringido al personal administrativo.');

        return $staff;
    }
}
