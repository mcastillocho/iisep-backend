<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Admin;

use App\Enums\EnrollmentStatus;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\Admin\Student\StoreStudentRequest;
use App\Http\Requests\Api\Admin\Student\UpdateStudentRequest;
use App\Http\Resources\Admin\StudentResource;
use App\Models\Staff;
use App\Models\Student;
use App\Models\User;
use App\Services\StudentService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class StudentController extends Controller
{
    public function __construct(
        private readonly StudentService $studentService,
    ) {}

    /**
     * Lista estudiantes filtrados por alcance de sede con búsqueda y paginación opcional.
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
                abort(403, 'No tienes permisos para consultar alumnos de otra sede.');
            }
            $branchFilterId = $staff->branch_id;
        } else {
            $branchFilterId = $requestedBranchId;
        }

        $query = Student::query()
            ->select(['id', 'user_id', 'guardian_id'])
            ->whereHas('user')
            ->with([
                'user:id,first_name,paternal_surname,maternal_surname,document_type,document,birth_date,email,phone,username',
                'guardian:id,first_name,paternal_surname,maternal_surname,document,phone,email',
            ])
            ->withCount('enrollments');

        if ($branchFilterId !== null) {
            $query->where(function (Builder $q) use ($branchFilterId): void {
                $q->whereHas('enrollments.scheduledCourse', fn (Builder $sc) => $sc->where('branch_id', $branchFilterId))
                    ->orWhereHas('studentCareers', fn (Builder $sc) => $sc->where('branch_id', $branchFilterId))
                    ->orWhere(fn (Builder $unassigned) => $unassigned->whereDoesntHave('enrollments')->whereDoesntHave('studentCareers'));
            });
        }

        $search = isset($validated['search']) ? trim((string) $validated['search']) : '';
        if ($search !== '') {
            $like = '%'.mb_strtolower($search).'%';
            $query->whereHas('user', function (Builder $u) use ($like): void {
                $u->whereRaw('LOWER(first_name) LIKE ?', [$like])
                    ->orWhereRaw('LOWER(paternal_surname) LIKE ?', [$like])
                    ->orWhereRaw('LOWER(COALESCE(maternal_surname, \'\')) LIKE ?', [$like])
                    ->orWhereRaw('LOWER(document) LIKE ?', [$like])
                    ->orWhereRaw('LOWER(COALESCE(email, \'\')) LIKE ?', [$like]);
            });
        }

        $query->orderByDesc('id');

        if (isset($validated['per_page'])) {
            $paginator = $query->paginate((int) $validated['per_page']);

            return response()->json([
                'data' => StudentResource::collection($paginator->items())->resolve($request),
                'meta' => [
                    'current_page' => $paginator->currentPage(),
                    'last_page' => $paginator->lastPage(),
                    'per_page' => $paginator->perPage(),
                    'total' => $paginator->total(),
                ],
            ]);
        }

        return response()->json([
            'data' => StudentResource::collection($query->get())->resolve($request),
        ]);
    }

    /**
     * Búsqueda JSON de solo lectura por documento (NUNCA crea ni modifica registros en BD).
     */
    public function searchByDni(Request $request): JsonResponse
    {
        $this->requireStaff($request);

        $validated = $request->validate([
            'document' => ['required', 'string', 'min:6', 'max:20'],
            'scheduled_course_id' => ['nullable', 'integer', Rule::exists('scheduled_courses', 'id')->whereNull('deleted_at')],
        ]);

        $cleanDoc = trim((string) $validated['document']);

        $user = User::query()
            ->select(['id', 'first_name', 'paternal_surname', 'maternal_surname', 'document_type', 'document', 'birth_date', 'email', 'phone'])
            ->where('document', $cleanDoc)
            ->with([
                'student:id,user_id,guardian_id',
                'student.guardian:id,first_name,paternal_surname,maternal_surname,document,phone,email',
                'student.enrollments' => fn ($q) => $q->select(['id', 'student_id', 'scheduled_course_id', 'status'])
                    ->whereNotIn('status', [EnrollmentStatus::RETIRADO->value, EnrollmentStatus::ANULADO->value]),
            ])
            ->first();

        if ($user === null) {
            return response()->json(['found' => false]);
        }

        $student = $user->student;
        $guardian = $student?->guardian;
        $enrolledCourseIds = $student !== null
            ? array_values($student->enrollments->pluck('scheduled_course_id')->map(fn ($id): int => (int) $id)->all())
            : [];

        $scheduledCourseId = isset($validated['scheduled_course_id']) ? (int) $validated['scheduled_course_id'] : null;

        return response()->json([
            'found' => true,
            'student_id' => $student?->id,
            'document' => $user->document,
            'document_type' => $user->document_type->value,
            'full_name' => $user->full_name,
            'first_name' => $user->first_name,
            'paternal_surname' => $user->paternal_surname,
            'maternal_surname' => $user->maternal_surname,
            'birth_date' => $user->birth_date?->format('Y-m-d'),
            'phone' => $user->phone,
            'email' => $user->email,
            'guardian' => $guardian !== null ? [
                'id' => $guardian->id,
                'document' => $guardian->document,
                'full_name' => $guardian->full_name,
                'first_name' => $guardian->first_name,
                'paternal_surname' => $guardian->paternal_surname,
                'maternal_surname' => $guardian->maternal_surname,
                'phone' => $guardian->phone,
                'email' => $guardian->email,
            ] : null,
            'already_enrolled' => $scheduledCourseId !== null && in_array($scheduledCourseId, $enrolledCourseIds, true),
            'enrolled_course_ids' => $enrolledCourseIds,
        ]);
    }

    /**
     * Devuelve la ficha individual completa de un estudiante (anti-IDOR por sede).
     */
    public function show(Request $request, Student $student): JsonResponse
    {
        $staff = $this->requireStaff($request);
        abort_if(
            ! $this->studentService->canAccessStudent($staff, $student),
            403,
            'No tienes permisos para consultar alumnos exclusivos de otra sede.'
        );

        $loaded = Student::query()
            ->select(['id', 'user_id', 'guardian_id'])
            ->whereKey($student->id)
            ->with([
                'user:id,first_name,paternal_surname,maternal_surname,document_type,document,birth_date,email,phone,username',
                'guardian:id,first_name,paternal_surname,maternal_surname,document,phone,email',
                'studentCareers' => fn ($q) => $q->select(['id', 'student_id', 'career_id', 'branch_id', 'admission_date', 'status'])->orderByDesc('admission_date'),
                'studentCareers.career:id,name',
                'studentCareers.branch:id,name',
                'enrollments' => fn ($q) => $q->select(['id', 'scheduled_course_id', 'student_id', 'student_career_id', 'module_id', 'guardian_id', 'enrollment_date', 'status', 'notes'])
                    ->whereHas('scheduledCourse', fn (Builder $sc) => $sc->whereHas('course')->whereHas('branch'))
                    ->orderByDesc('enrollment_date'),
                'enrollments.scheduledCourse:id,branch_id,course_id',
                'enrollments.scheduledCourse.branch:id,name',
                'enrollments.scheduledCourse.course:id,name',
                'enrollments.guardian:id,first_name,paternal_surname,maternal_surname,document,phone,email',
            ])
            ->withCount('enrollments')
            ->firstOrFail();

        return response()->json([
            'data' => (new StudentResource($loaded))->resolve($request),
        ]);
    }

    /**
     * Registra un estudiante y apoderado opcional en transacción (Nivel 2+: Secre/Coord/Admin).
     */
    public function store(StoreStudentRequest $request): JsonResponse
    {
        $student = $this->studentService->createStudent(
            $request->validated(),
            $request->resolvedDocumentType(),
        );

        return response()->json([
            'message' => 'Estudiante registrado correctamente.',
            'data' => (new StudentResource($student))->resolve($request),
        ], 201);
    }

    /**
     * Edita datos de un estudiante y apoderado (Nivel 2+ + anti-IDOR por sede).
     */
    public function update(UpdateStudentRequest $request, Student $student): JsonResponse
    {
        $updated = $this->studentService->updateStudent(
            $student,
            $request->validated(),
            $request->resolvedDocumentType(),
        );

        return response()->json([
            'message' => 'Estudiante actualizado correctamente.',
            'data' => (new StudentResource($updated))->resolve($request),
        ]);
    }

    /**
     * Da de baja lógica únicamente el perfil Student (Coord en su sede o Admin General).
     */
    public function destroy(Request $request, Student $student): JsonResponse
    {
        $staff = $this->requireStaff($request);
        abort_if(
            ! $staff->isAdmin() && (! $staff->isCoordinador() || ! $this->studentService->canAccessStudent($staff, $student)),
            403,
            'Solo Coordinación de la sede o Dirección General pueden dar de baja estudiantes.'
        );

        $this->studentService->deactivateStudent($student);

        return response()->json([
            'message' => 'Estudiante dado de baja correctamente.',
        ]);
    }

    private function requireStaff(Request $request): Staff
    {
        $staff = $request->user()?->staff;
        abort_if(! $staff instanceof Staff, 403, 'Acceso restringido al personal administrativo.');

        return $staff;
    }
}
