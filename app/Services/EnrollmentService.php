<?php

declare(strict_types=1);

namespace App\Services;

use App\Enums\DocumentType;
use App\Enums\EnrollmentStatus;
use App\Enums\StudentCareerStatus;
use App\Models\Attendance;
use App\Models\Enrollment;
use App\Models\ScheduledCourse;
use App\Models\Student;
use App\Models\StudentCareer;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class EnrollmentService
{
    public function __construct(
        private readonly UserAccountService $userAccounts,
    ) {}

    /**
     * Registra (o reactiva tras retiro/anulación) la matrícula de un estudiante validando aforo,
     * alta automática de alumno/apoderado y auto-vínculo a StudentCareer.
     *
     * @param  array<string, mixed>  $validated
     * @return array{0: Enrollment, 1: bool}
     */
    public function enrollOrReactivate(
        ScheduledCourse $scheduledCourse,
        array $validated,
        EnrollmentStatus $status,
        string $todayInPeru,
    ): array {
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

        // Prevalidar datos del alumno nuevo y del apoderado antes de abrir transacción
        $newFirstName = trim((string) ($validated['first_name'] ?? ''));
        $newPaternal = trim((string) ($validated['paternal_surname'] ?? ''));
        $newMaternal = $this->userAccounts->normalizeNullableString($validated['maternal_surname'] ?? null);

        if ($existingUser === null && ($newFirstName === '' || $newPaternal === '')) {
            throw ValidationException::withMessages(array_filter([
                'first_name' => $newFirstName === '' ? 'El nombre del estudiante es obligatorio para alumnos nuevos.' : null,
                'paternal_surname' => $newPaternal === '' ? 'El apellido paterno es obligatorio para alumnos nuevos.' : null,
            ]));
        }

        $guardianDoc = $this->userAccounts->prevalidateGuardian($validated, $cleanDocument, false);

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
            $this->assertAvailableCapacity($scheduledCourse, $existingEnrollment?->id, 'scheduled_course_id', false);
        }

        $enrollmentDate = isset($validated['enrollment_date'])
            ? (string) $validated['enrollment_date']
            : $todayInPeru;

        $documentType = isset($validated['document_type'])
            ? DocumentType::from((string) $validated['document_type'])
            : DocumentType::DNI;

        $cleanNotes = $this->userAccounts->normalizeNullableString($validated['notes'] ?? null);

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
                $username = $this->userAccounts->generateUniqueUsername('est_'.strtolower($cleanDocument));
                $userStudent = User::query()->create([
                    'first_name' => $newFirstName,
                    'paternal_surname' => $newPaternal,
                    'maternal_surname' => $newMaternal,
                    'document' => $cleanDocument,
                    'document_type' => $documentType,
                    'birth_date' => $validated['birth_date'] ?? null,
                    'phone' => $this->userAccounts->normalizeNullableString($validated['phone'] ?? null),
                    'email' => $this->userAccounts->normalizeNullableString($validated['email'] ?? null),
                    'username' => $username,
                    'password' => $cleanDocument,
                ]);
            } else {
                $userStudent = $existingUser;
            }

            $student = $existingStudent ?? Student::query()->firstOrCreate(['user_id' => $userStudent->id]);

            if ($guardianDoc !== null) {
                $guardianId = $this->userAccounts->resolveOrCreateGuardianId($guardianDoc, $validated);
                $student->update(['guardian_id' => $guardianId]);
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

        return $result;
    }

    /**
     * Actualiza estado y notas de una matrícula validando aforo al reactivar vacante.
     */
    public function updateStatus(
        Enrollment $enrollment,
        ScheduledCourse $scheduledCourse,
        EnrollmentStatus $newStatus,
        bool $hasNotes,
        mixed $notes,
    ): Enrollment {
        if (! $this->statusOccupiesSeat($enrollment->status) && $this->statusOccupiesSeat($newStatus)) {
            $this->assertAvailableCapacity($scheduledCourse, $enrollment->id, 'status', true);
        }

        $payload = ['status' => $newStatus];
        if ($hasNotes) {
            $payload['notes'] = $this->userAccounts->normalizeNullableString($notes);
        }

        $enrollment->update($payload);

        return $enrollment;
    }

    /**
     * Elimina lógicamente una matrícula bloqueando si ya tiene asistencias registradas.
     */
    public function deleteEnrollment(Enrollment $enrollment): void
    {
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
    }

    private function assertAvailableCapacity(
        ScheduledCourse $scheduledCourse,
        ?int $ignoreEnrollmentId,
        string $errorField,
        bool $isReactivationMessage,
    ): void {
        $classroom = $scheduledCourse->schedules->first()?->classroom;
        if ($classroom === null || $classroom->capacity === null) {
            return;
        }

        $occupiedSeats = $scheduledCourse->enrollments()
            ->whereIn('status', [EnrollmentStatus::ACTIVO->value, EnrollmentStatus::PREINSCRITO->value])
            ->when($ignoreEnrollmentId !== null, fn (Builder $q) => $q->whereKeyNot($ignoreEnrollmentId))
            ->count();

        if ($occupiedSeats >= $classroom->capacity) {
            $message = $isReactivationMessage
                ? "El aula \"{$classroom->name}\" ya alcanzó su aforo máximo ({$classroom->capacity} vacantes)."
                : "El aula \"{$classroom->name}\" ha alcanzado su aforo máximo ({$classroom->capacity} vacantes).";

            throw ValidationException::withMessages([
                $errorField => $message,
            ]);
        }
    }

    private function statusOccupiesSeat(EnrollmentStatus $status): bool
    {
        return in_array($status, [EnrollmentStatus::ACTIVO, EnrollmentStatus::PREINSCRITO], true);
    }
}
