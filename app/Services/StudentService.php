<?php

declare(strict_types=1);

namespace App\Services;

use App\Enums\DocumentType;
use App\Enums\EnrollmentStatus;
use App\Enums\StudentCareerStatus;
use App\Models\Staff;
use App\Models\Student;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class StudentService
{
    public function __construct(
        private readonly UserAccountService $userAccounts,
    ) {}

    /**
     * Evalúa si el miembro de staff puede consultar o gestionar a este estudiante (anti-IDOR por sede).
     */
    public function canAccessStudent(Staff $staff, Student $student): bool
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

    /**
     * Registra un estudiante y apoderado opcional en transacción.
     *
     * @param  array<string, mixed>  $validated
     */
    public function createStudent(array $validated, DocumentType $documentType): Student
    {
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

        $guardianDoc = $this->userAccounts->prevalidateGuardian($validated, $cleanDoc);

        /** @var Student $student */
        $student = DB::transaction(function () use ($existingUser, $validated, $documentType, $cleanDoc, $guardianDoc): Student {
            $user = $existingUser ?? User::query()->create([
                'first_name' => trim((string) $validated['first_name']),
                'paternal_surname' => trim((string) $validated['paternal_surname']),
                'maternal_surname' => $this->userAccounts->normalizeNullableString($validated['maternal_surname'] ?? null),
                'document_type' => $documentType,
                'document' => $cleanDoc,
                'birth_date' => $validated['birth_date'] ?? null,
                'phone' => $this->userAccounts->normalizeNullableString($validated['phone'] ?? null),
                'email' => $this->userAccounts->normalizeNullableString($validated['email'] ?? null),
                'username' => $this->userAccounts->generateUniqueUsername('est_'.strtolower($cleanDoc)),
                'password' => $cleanDoc,
            ]);

            $guardianId = $this->userAccounts->resolveOrCreateGuardianId($guardianDoc, $validated);

            return Student::query()->create([
                'user_id' => $user->id,
                'guardian_id' => $guardianId,
            ]);
        });

        return $this->loadSummaryRelations($student);
    }

    /**
     * Actualiza datos de un estudiante y su apoderado en transacción.
     *
     * @param  array<string, mixed>  $validated
     */
    public function updateStudent(Student $student, array $validated, DocumentType $documentType): Student
    {
        $user = $student->user;
        abort_if($user === null, 404);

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
        $guardianDoc = $this->userAccounts->prevalidateGuardian($validated, $cleanDoc);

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
                'maternal_surname' => $this->userAccounts->normalizeNullableString($validated['maternal_surname'] ?? null),
                'document_type' => $documentType,
                'document' => $cleanDoc,
                'birth_date' => $validated['birth_date'] ?? null,
                'phone' => $this->userAccounts->normalizeNullableString($validated['phone'] ?? null),
                'email' => $this->userAccounts->normalizeNullableString($validated['email'] ?? null),
                'username' => $newUsername,
            ]);

            if ($hasGuardianFlag) {
                $guardianId = $guardianDoc !== null
                    ? $this->userAccounts->resolveOrCreateGuardianId($guardianDoc, $validated)
                    : null;
                $student->update(['guardian_id' => $guardianId]);
            }
        });

        return $this->loadSummaryRelations($student);
    }

    /**
     * Da de baja lógica únicamente el perfil Student tras verificar que no tiene vínculos activos.
     */
    public function deactivateStudent(Student $student): void
    {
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
    }

    private function loadSummaryRelations(Student $student): Student
    {
        $student->load([
            'user:id,first_name,paternal_surname,maternal_surname,document_type,document,birth_date,email,phone,username',
            'guardian:id,first_name,paternal_surname,maternal_surname,document,phone,email',
        ])->loadCount('enrollments');

        return $student;
    }
}
