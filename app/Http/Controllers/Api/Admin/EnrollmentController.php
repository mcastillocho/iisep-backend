<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Admin;

use App\Enums\DocumentType;
use App\Enums\EnrollmentStatus;
use App\Enums\StudentCareerStatus;
use App\Http\Controllers\Controller;
use App\Http\Resources\Admin\EnrollmentResource;
use App\Models\Attendance;
use App\Models\Enrollment;
use App\Models\ScheduledCourse;
use App\Models\Staff;
use App\Models\Student;
use App\Models\StudentCareer;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class EnrollmentController extends Controller
{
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
    public function store(Request $request): JsonResponse
    {
        $staff = $this->requireStaff($request);
        $todayInPeru = Carbon::now('America/Lima')->toDateString();

        $validated = $request->validate([
            'scheduled_course_id' => ['required', 'integer', Rule::exists('scheduled_courses', 'id')->whereNull('deleted_at')],
            'student_id' => ['nullable', 'integer', Rule::exists('students', 'id')->whereNull('deleted_at')],
            'student_document' => ['required_without:student_id', 'nullable', 'string', 'max:20'],
            'document_type' => ['nullable', Rule::enum(DocumentType::class)],
            'first_name' => ['nullable', 'string', 'max:100'],
            'paternal_surname' => ['nullable', 'string', 'max:100'],
            'maternal_surname' => ['nullable', 'string', 'max:100'],
            'birth_date' => ['nullable', 'date_format:Y-m-d', 'before_or_equal:'.$todayInPeru],
            'phone' => ['nullable', 'string', 'max:30'],
            'email' => ['nullable', 'email', 'max:255'],
            'has_guardian' => ['nullable', 'boolean'],
            'guardian_document' => ['nullable', 'string', 'max:20'],
            'guardian_first_name' => ['nullable', 'string', 'max:100'],
            'guardian_paternal_surname' => ['nullable', 'string', 'max:100'],
            'guardian_maternal_surname' => ['nullable', 'string', 'max:100'],
            'guardian_phone' => ['nullable', 'string', 'max:30'],
            'guardian_email' => ['nullable', 'email', 'max:255'],
            'enrollment_date' => ['nullable', 'date_format:Y-m-d'],
            'status' => ['nullable', Rule::enum(EnrollmentStatus::class)],
            'notes' => ['nullable', 'string', 'max:1000'],
        ]);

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

        $existingStudent = null;
        $existingUser = null;
        $cleanDocument = '';

        if (isset($validated['student_id'])) {
            $existingStudent = Student::query()
                ->select(['id', 'user_id', 'guardian_id'])
                ->with(['user:id,first_name,paternal_surname,maternal_surname,document,document_type'])
                ->findOrFail((int) $validated['student_id']);
            $existingUser = $existingStudent->user;
            $cleanDocument = $existingUser->document ?? '';
        } else {
            $cleanDocument = trim((string) $validated['student_document']);
            $existingUser = User::withTrashed()->where('document', $cleanDocument)->first();

            if ($existingUser !== null && $existingUser->trashed()) {
                throw ValidationException::withMessages([
                    'student_document' => 'Existe una cuenta desactivada con este documento.',
                ]);
            }

            if ($existingUser !== null) {
                $existingStudent = Student::query()->where('user_id', $existingUser->id)->first();
            }
        }

        $hasGuardian = (bool) ($validated['has_guardian'] ?? false);
        $guardianDoc = $hasGuardian && isset($validated['guardian_document']) && trim((string) $validated['guardian_document']) !== ''
            ? trim((string) $validated['guardian_document'])
            : null;

        if ($guardianDoc !== null && $cleanDocument !== '' && $guardianDoc === $cleanDocument) {
            throw ValidationException::withMessages([
                'guardian_document' => 'El estudiante no puede ser su propio apoderado.',
            ]);
        }

        // Prevalidar datos del alumno nuevo y del apoderado antes de abrir transacción
        $newFirstName = trim((string) ($validated['first_name'] ?? ''));
        $newPaternal = trim((string) ($validated['paternal_surname'] ?? ''));
        $newMaternal = $this->normalizeNullableString($validated['maternal_surname'] ?? null);

        if ($existingUser === null) {
            if ($newFirstName === '' || $newPaternal === '') {
                throw ValidationException::withMessages(array_filter([
                    'first_name' => $newFirstName === '' ? 'El nombre del estudiante es obligatorio para alumnos nuevos.' : null,
                    'paternal_surname' => $newPaternal === '' ? 'El apellido paterno es obligatorio para alumnos nuevos.' : null,
                ]));
            }
        }

        if ($guardianDoc !== null) {
            $existingGuardian = User::withTrashed()->where('document', $guardianDoc)->first();
            if ($existingGuardian !== null && $existingGuardian->trashed()) {
                throw ValidationException::withMessages([
                    'guardian_document' => 'El documento del apoderado pertenece a una cuenta desactivada.',
                ]);
            }
            if ($existingGuardian === null) {
                $gFirst = trim((string) ($validated['guardian_first_name'] ?? ''));
                $gPat = trim((string) ($validated['guardian_paternal_surname'] ?? ''));
                if ($gFirst === '' || $gPat === '') {
                    throw ValidationException::withMessages(array_filter([
                        'guardian_first_name' => $gFirst === '' ? 'El nombre del apoderado es obligatorio.' : null,
                        'guardian_paternal_surname' => $gPat === '' ? 'El apellido paterno del apoderado es obligatorio.' : null,
                    ]));
                }
            }
        }

        // Verificar matrícula existente en la apertura
        $existingEnrollment = null;
        if ($existingStudent !== null) {
            $existingEnrollment = Enrollment::query()
                ->where('student_id', $existingStudent->id)
                ->where('scheduled_course_id', $scheduledCourse->id)
                ->first();

            if ($existingEnrollment !== null && ! in_array($existingEnrollment->status, [EnrollmentStatus::RETIRADO, EnrollmentStatus::ANULADO], true)) {
                throw ValidationException::withMessages([
                    'student_document' => 'El estudiante ya cuenta con una matrícula vigente en este curso aperturado.',
                ]);
            }
        }

        // Verificar aforo máximo del aula
        if ($this->statusOccupiesSeat($status)) {
            $classroom = $scheduledCourse->schedules->first()?->classroom;
            if ($classroom !== null && $classroom->capacity !== null) {
                $occupiedSeats = $scheduledCourse->enrollments()
                    ->whereIn('status', [EnrollmentStatus::ACTIVO->value, EnrollmentStatus::PREINSCRITO->value])
                    ->when($existingEnrollment !== null, fn (Builder $q) => $q->whereKeyNot($existingEnrollment->id))
                    ->count();

                if ($occupiedSeats >= $classroom->capacity) {
                    throw ValidationException::withMessages([
                        'scheduled_course_id' => "El aula \"{$classroom->name}\" ha alcanzado su aforo máximo ({$classroom->capacity} vacantes).",
                    ]);
                }
            }
        }

        $enrollmentDate = isset($validated['enrollment_date'])
            ? (string) $validated['enrollment_date']
            : $todayInPeru;

        $documentType = isset($validated['document_type'])
            ? DocumentType::from((string) $validated['document_type'])
            : DocumentType::DNI;

        $cleanNotes = $this->normalizeNullableString($validated['notes'] ?? null);

        /** @var array{0: Enrollment, 1: bool} $result */
        $result = DB::transaction(function () use (
            $existingUser,
            $existingStudent,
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
            $cleanNotes
        ): array {
            if ($existingUser === null) {
                $username = $this->generateUniqueUsername('est_'.strtolower($cleanDocument));
                $userStudent = User::query()->create([
                    'first_name' => $newFirstName,
                    'paternal_surname' => $newPaternal,
                    'maternal_surname' => $newMaternal,
                    'document' => $cleanDocument,
                    'document_type' => $documentType,
                    'birth_date' => $validated['birth_date'] ?? null,
                    'phone' => $this->normalizeNullableString($validated['phone'] ?? null),
                    'email' => $this->normalizeNullableString($validated['email'] ?? null),
                    'username' => $username,
                    'password' => $cleanDocument,
                ]);
            } else {
                $userStudent = $existingUser;
            }

            $student = $existingStudent ?? Student::query()->firstOrCreate(['user_id' => $userStudent->id]);

            if ($guardianDoc !== null) {
                $guardianUser = User::query()->where('document', $guardianDoc)->first();
                if ($guardianUser === null) {
                    $guardianUser = User::query()->create([
                        'first_name' => trim((string) $validated['guardian_first_name']),
                        'paternal_surname' => trim((string) $validated['guardian_paternal_surname']),
                        'maternal_surname' => $this->normalizeNullableString($validated['guardian_maternal_surname'] ?? null),
                        'document' => $guardianDoc,
                        'document_type' => DocumentType::DNI,
                        'phone' => $this->normalizeNullableString($validated['guardian_phone'] ?? null),
                        'email' => $this->normalizeNullableString($validated['guardian_email'] ?? null),
                        'username' => $this->generateUniqueUsername('apod_'.strtolower($guardianDoc)),
                        'password' => $guardianDoc,
                    ]);
                }

                $student->update(['guardian_id' => $guardianUser->id]);
            }

            $resolvedStudentCareerId = null;
            if ($scheduledCourse->course->module_id !== null) {
                $resolvedStudentCareerId = StudentCareer::query()
                    ->where('student_id', $student->id)
                    ->whereIn('status', [StudentCareerStatus::ACTIVO->value, StudentCareerStatus::EN_RESERVA->value])
                    ->whereHas('career.modules', fn (Builder $q) => $q->where('modules.id', $scheduledCourse->course->module_id))
                    ->orderByRaw('CASE WHEN branch_id = ? THEN 0 ELSE 1 END', [$scheduledCourse->branch_id])
                    ->value('id');
            }

            $prevEnrollment = Enrollment::query()
                ->where('student_id', $student->id)
                ->where('scheduled_course_id', $scheduledCourse->id)
                ->first();

            if ($prevEnrollment !== null) {
                $prevEnrollment->update([
                    'student_career_id' => $resolvedStudentCareerId,
                    'guardian_id' => $student->guardian_id,
                    'module_id' => $scheduledCourse->course->module_id,
                    'enrollment_date' => $enrollmentDate,
                    'status' => $status,
                    'notes' => $cleanNotes,
                ]);

                return [$prevEnrollment, true];
            }

            $created = Enrollment::query()->create([
                'scheduled_course_id' => $scheduledCourse->id,
                'student_id' => $student->id,
                'student_career_id' => $resolvedStudentCareerId,
                'guardian_id' => $student->guardian_id,
                'module_id' => $scheduledCourse->course->module_id,
                'enrollment_date' => $enrollmentDate,
                'status' => $status,
                'notes' => $cleanNotes,
            ]);

            return [$created, false];
        });

        [$enrollment, $wasReactivated] = $result;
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
    public function updateStatus(Request $request, Enrollment $enrollment): JsonResponse
    {
        $staff = $this->requireStaff($request);

        $scheduledCourse = $enrollment->scheduledCourse()
            ->withTrashed()
            ->select(['id', 'branch_id'])
            ->with(['schedules:id,scheduled_course_id,classroom_id', 'schedules.classroom:id,name,capacity'])
            ->first();

        abort_if($scheduledCourse === null, 404);

        $validated = $request->validate([
            'status' => ['required', Rule::enum(EnrollmentStatus::class)],
            'notes' => ['sometimes', 'nullable', 'string', 'max:1000'],
        ]);

        $newStatus = EnrollmentStatus::from((string) $validated['status']);

        abort_if(
            ! $this->canAssignStatus($staff, $enrollment->status, $scheduledCourse->branch_id)
            || ! $this->canAssignStatus($staff, $newStatus, $scheduledCourse->branch_id),
            403,
            'No tiene autorización para asignar o modificar matrículas con ese estado en esta sede.'
        );

        // Si pasa de un estado que no ocupa vacante a uno que sí ocupa, validar aforo
        if (! $this->statusOccupiesSeat($enrollment->status) && $this->statusOccupiesSeat($newStatus)) {
            $classroom = $scheduledCourse->schedules->first()?->classroom;
            if ($classroom !== null && $classroom->capacity !== null) {
                $occupiedSeats = $scheduledCourse->enrollments()
                    ->whereIn('status', [EnrollmentStatus::ACTIVO->value, EnrollmentStatus::PREINSCRITO->value])
                    ->whereKeyNot($enrollment->id)
                    ->count();

                if ($occupiedSeats >= $classroom->capacity) {
                    throw ValidationException::withMessages([
                        'status' => "El aula \"{$classroom->name}\" ya alcanzó su aforo máximo ({$classroom->capacity} vacantes).",
                    ]);
                }
            }
        }

        $payload = ['status' => $newStatus];
        if (array_key_exists('notes', $validated)) {
            $payload['notes'] = $this->normalizeNullableString($validated['notes']);
        }

        $enrollment->update($payload);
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

        $hasAttendances = Attendance::query()
            ->where('scheduled_course_id', $enrollment->scheduled_course_id)
            ->where('student_id', $enrollment->student_id)
            ->exists();

        if ($hasAttendances) {
            throw ValidationException::withMessages([
                'enrollment' => 'No se puede eliminar la matrícula porque el estudiante ya tiene asistencias registradas en este curso.',
            ]);
        }

        $enrollment->delete();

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

    private function statusOccupiesSeat(EnrollmentStatus $status): bool
    {
        return in_array($status, [EnrollmentStatus::ACTIVO, EnrollmentStatus::PREINSCRITO], true);
    }

    private function generateUniqueUsername(string $base): string
    {
        if (! User::withTrashed()->where('username', $base)->exists()) {
            return $base;
        }

        $suffix = 1;
        while (User::withTrashed()->where('username', $base.'_'.$suffix)->exists()) {
            $suffix++;
        }

        return $base.'_'.$suffix;
    }

    private function requireStaff(Request $request): Staff
    {
        $staff = $request->user()?->staff;
        abort_if(! $staff instanceof Staff, 403, 'Acceso restringido al personal administrativo.');

        return $staff;
    }

    private function normalizeNullableString(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }

        $trimmed = trim((string) $value);

        return $trimmed === '' ? null : $trimmed;
    }
}
