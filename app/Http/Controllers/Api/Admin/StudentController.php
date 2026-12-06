<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Admin;

use App\Enums\DocumentType;
use App\Enums\EnrollmentStatus;
use App\Enums\StudentCareerStatus;
use App\Http\Controllers\Controller;
use App\Http\Resources\Admin\StudentResource;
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

class StudentController extends Controller
{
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
            ! $this->canAccessStudent($staff, $student),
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
    public function store(Request $request): JsonResponse
    {
        $this->requireStudentWriter($request);
        $todayInPeru = Carbon::now('America/Lima')->toDateString();
        $documentTypeInput = (string) ($request->input('document_type') ?: DocumentType::DNI->value);

        $validated = $request->validate([
            'first_name' => ['required', 'string', 'max:100'],
            'paternal_surname' => ['required', 'string', 'max:100'],
            'maternal_surname' => ['nullable', 'string', 'max:100'],
            'document_type' => ['nullable', Rule::enum(DocumentType::class)],
            'document' => [
                'required',
                'string',
                $documentTypeInput === DocumentType::DNI->value ? 'regex:/^\d{8}$/' : 'max:20',
            ],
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
        ]);

        $documentType = DocumentType::from($documentTypeInput);
        $cleanDoc = trim((string) $validated['document']);

        $existingUser = User::withTrashed()
            ->where('document_type', $documentType->value)
            ->where('document', $cleanDoc)
            ->first();

        if ($existingUser !== null) {
            if ($existingUser->trashed()) {
                throw ValidationException::withMessages([
                    'document' => 'Existe una cuenta desactivada con este documento.',
                ]);
            }

            if (Student::withTrashed()->where('user_id', $existingUser->id)->exists()) {
                throw ValidationException::withMessages([
                    'document' => 'Ya existe un estudiante registrado con este documento.',
                ]);
            }
        }

        $guardianDoc = $this->prevalidateGuardian($validated, $cleanDoc);

        /** @var Student $student */
        $student = DB::transaction(function () use ($existingUser, $validated, $documentType, $cleanDoc, $guardianDoc): Student {
            $user = $existingUser ?? User::query()->create([
                'first_name' => trim((string) $validated['first_name']),
                'paternal_surname' => trim((string) $validated['paternal_surname']),
                'maternal_surname' => $this->normalizeNullableString($validated['maternal_surname'] ?? null),
                'document_type' => $documentType,
                'document' => $cleanDoc,
                'birth_date' => $validated['birth_date'] ?? null,
                'phone' => $this->normalizeNullableString($validated['phone'] ?? null),
                'email' => $this->normalizeNullableString($validated['email'] ?? null),
                'username' => $this->generateUniqueUsername('est_'.strtolower($cleanDoc)),
                'password' => $cleanDoc,
            ]);

            $guardianId = $this->resolveOrCreateGuardianId($guardianDoc, $validated);

            return Student::query()->create([
                'user_id' => $user->id,
                'guardian_id' => $guardianId,
            ]);
        });

        $student->load([
            'user:id,first_name,paternal_surname,maternal_surname,document_type,document,birth_date,email,phone,username',
            'guardian:id,first_name,paternal_surname,maternal_surname,document,phone,email',
        ])->loadCount('enrollments');

        return response()->json([
            'message' => 'Estudiante registrado correctamente.',
            'data' => (new StudentResource($student))->resolve($request),
        ], 201);
    }

    /**
     * Edita datos de un estudiante y apoderado (Nivel 2+ + anti-IDOR por sede).
     */
    public function update(Request $request, Student $student): JsonResponse
    {
        $staff = $this->requireStudentWriter($request);
        abort_if(
            ! $this->canAccessStudent($staff, $student),
            403,
            'No tienes permisos para modificar alumnos exclusivos de otra sede.'
        );

        $user = $student->user;
        abort_if($user === null, 404);

        $todayInPeru = Carbon::now('America/Lima')->toDateString();
        $documentTypeInput = (string) ($request->input('document_type') ?: $user->document_type->value);

        $validated = $request->validate([
            'first_name' => ['required', 'string', 'max:100'],
            'paternal_surname' => ['required', 'string', 'max:100'],
            'maternal_surname' => ['nullable', 'string', 'max:100'],
            'document_type' => ['nullable', Rule::enum(DocumentType::class)],
            'document' => [
                'required',
                'string',
                $documentTypeInput === DocumentType::DNI->value ? 'regex:/^\d{8}$/' : 'max:20',
            ],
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
        ]);

        $documentType = DocumentType::from($documentTypeInput);
        $cleanDoc = trim((string) $validated['document']);

        $documentTaken = User::withTrashed()
            ->where('document_type', $documentType->value)
            ->where('document', $cleanDoc)
            ->where('id', '!=', $user->id)
            ->exists();

        if ($documentTaken) {
            throw ValidationException::withMessages([
                'document' => 'Ya existe otro usuario registrado con este tipo y número de documento.',
            ]);
        }

        $hasGuardianFlag = array_key_exists('has_guardian', $validated);
        $guardianDoc = $this->prevalidateGuardian($validated, $cleanDoc);

        $newUsername = $user->username;
        if ($user->username === 'est_'.strtolower($user->document) && $cleanDoc !== $user->document) {
            $candidate = 'est_'.strtolower($cleanDoc);
            if (! User::withTrashed()->where('username', $candidate)->where('id', '!=', $user->id)->exists()) {
                $newUsername = $candidate;
            }
        }

        DB::transaction(function () use ($user, $student, $validated, $documentType, $cleanDoc, $newUsername, $hasGuardianFlag, $guardianDoc): void {
            $user->update([
                'first_name' => trim((string) $validated['first_name']),
                'paternal_surname' => trim((string) $validated['paternal_surname']),
                'maternal_surname' => $this->normalizeNullableString($validated['maternal_surname'] ?? null),
                'document_type' => $documentType,
                'document' => $cleanDoc,
                'birth_date' => $validated['birth_date'] ?? null,
                'phone' => $this->normalizeNullableString($validated['phone'] ?? null),
                'email' => $this->normalizeNullableString($validated['email'] ?? null),
                'username' => $newUsername,
            ]);

            if ($hasGuardianFlag) {
                $guardianId = $guardianDoc !== null
                    ? $this->resolveOrCreateGuardianId($guardianDoc, $validated)
                    : null;
                $student->update(['guardian_id' => $guardianId]);
            }
        });

        $student->load([
            'user:id,first_name,paternal_surname,maternal_surname,document_type,document,birth_date,email,phone,username',
            'guardian:id,first_name,paternal_surname,maternal_surname,document,phone,email',
        ])->loadCount('enrollments');

        return response()->json([
            'message' => 'Estudiante actualizado correctamente.',
            'data' => (new StudentResource($student))->resolve($request),
        ]);
    }

    /**
     * Da de baja lógica únicamente el perfil Student (Coord en su sede o Admin General).
     * Bloquea si tiene matrículas vigentes o expedientes de carrera activos/en reserva.
     */
    public function destroy(Request $request, Student $student): JsonResponse
    {
        $staff = $this->requireStaff($request);
        abort_if(
            ! $staff->isAdmin() && (! $staff->isCoordinador() || ! $this->canAccessStudent($staff, $student)),
            403,
            'Solo Coordinación de la sede o Dirección General pueden dar de baja estudiantes.'
        );

        $hasActiveEnrollments = $student->enrollments()
            ->whereIn('status', [EnrollmentStatus::ACTIVO->value, EnrollmentStatus::PREINSCRITO->value])
            ->exists();

        if ($hasActiveEnrollments) {
            throw ValidationException::withMessages([
                'student' => 'No se puede dar de baja al estudiante porque tiene matrículas activas o preinscritas.',
            ]);
        }

        $hasActiveCareers = $student->studentCareers()
            ->whereIn('status', [StudentCareerStatus::ACTIVO->value, StudentCareerStatus::EN_RESERVA->value])
            ->exists();

        if ($hasActiveCareers) {
            throw ValidationException::withMessages([
                'student' => 'No se puede dar de baja al estudiante porque tiene expedientes de carrera vigentes o en reserva.',
            ]);
        }

        $student->delete();

        return response()->json([
            'message' => 'Estudiante dado de baja correctamente.',
        ]);
    }

    /**
     * @param  array<string, mixed>  $validated
     */
    private function prevalidateGuardian(array $validated, string $studentDoc): ?string
    {
        if (! (bool) ($validated['has_guardian'] ?? false)) {
            return null;
        }

        $guardianDoc = $this->normalizeNullableString($validated['guardian_document'] ?? null);
        if ($guardianDoc === null) {
            throw ValidationException::withMessages([
                'guardian_document' => 'El documento del apoderado es obligatorio.',
            ]);
        }

        if ($guardianDoc === $studentDoc) {
            throw ValidationException::withMessages([
                'guardian_document' => 'El estudiante no puede ser su propio apoderado.',
            ]);
        }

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

        return $guardianDoc;
    }

    /**
     * @param  array<string, mixed>  $validated
     */
    private function resolveOrCreateGuardianId(?string $guardianDoc, array $validated): ?int
    {
        if ($guardianDoc === null) {
            return null;
        }

        $guardianUser = User::query()->where('document', $guardianDoc)->first();
        if ($guardianUser !== null) {
            return $guardianUser->id;
        }

        $created = User::query()->create([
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

        return $created->id;
    }

    private function canAccessStudent(Staff $staff, Student $student): bool
    {
        if ($staff->isAdmin()) {
            return true;
        }

        if ($staff->branch_id === null) {
            return false;
        }

        $hasBranchRecord = $student->enrollments()
            ->whereHas('scheduledCourse', fn (Builder $q) => $q->withTrashed()->where('branch_id', $staff->branch_id))
            ->exists()
            || $student->studentCareers()->where('branch_id', $staff->branch_id)->exists();

        if ($hasBranchRecord) {
            return true;
        }

        return ! $student->enrollments()->exists() && ! $student->studentCareers()->exists();
    }

    private function requireStaff(Request $request): Staff
    {
        $staff = $request->user()?->staff;
        abort_if(! $staff instanceof Staff, 403, 'Acceso restringido al personal administrativo.');

        return $staff;
    }

    private function requireStudentWriter(Request $request): Staff
    {
        $staff = $this->requireStaff($request);
        abort_if(
            ! $staff->isAdmin() && ! $staff->isCoordinador() && ! $staff->isSecretaria(),
            403,
            'No tienes permisos para registrar o modificar estudiantes.'
        );

        return $staff;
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

    private function normalizeNullableString(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }

        $trimmed = trim((string) $value);

        return $trimmed === '' ? null : $trimmed;
    }
}
