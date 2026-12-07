<?php

declare(strict_types=1);

namespace App\Services;

use App\Enums\DocumentType;
use App\Models\Teacher;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class TeacherService
{
    public function __construct(
        private readonly UserAccountService $userAccounts,
    ) {}

    /**
     * Registra un docente nuevo (User + Teacher) o vincula el rol docente a un User existente.
     *
     * @param  array<string, mixed>  $validated
     * @return array{teacher: Teacher, linked_existing_user: bool}
     */
    public function createOrLinkTeacher(array $validated, DocumentType $documentType, string $todayInPeru): array
    {
        $document = trim((string) $validated['document']);
        $specialty = $this->userAccounts->normalizeNullableString($validated['specialty'] ?? null);

        $existingUser = User::withTrashed()
            ->where('document_type', $documentType->value)
            ->where('document', $document)
            ->first();

        if ($existingUser !== null) {
            if ($existingUser->trashed()) {
                throw ValidationException::withMessages([
                    'document' => 'Existe una cuenta desactivada con este documento. Contacta a Dirección General.',
                ]);
            }

            $existingTeacher = Teacher::withTrashed()
                ->where('user_id', $existingUser->id)
                ->first();

            if ($existingTeacher !== null) {
                if ($existingTeacher->trashed()) {
                    throw ValidationException::withMessages([
                        'document' => "Este usuario ya tuvo un perfil docente dado de baja (ID {$existingTeacher->id}). Reactívalo mediante PATCH /api/admin/docentes/{$existingTeacher->id}/reactivar.",
                    ]);
                }

                throw ValidationException::withMessages([
                    'document' => 'Este documento ya pertenece a un docente registrado.',
                ]);
            }

            // Reutiliza el User existente sin sobreescribir credenciales ni identidad
            $teacher = Teacher::query()->create([
                'user_id' => $existingUser->id,
                'specialty' => $specialty,
            ]);

            return [
                'teacher' => $this->loadTeacherDetail($teacher, $todayInPeru),
                'linked_existing_user' => true,
            ];
        }

        // Usuario nuevo: resolver username único y password inicial
        $requestedUsername = $this->userAccounts->normalizeNullableString($validated['username'] ?? null);

        if ($requestedUsername !== null) {
            if (User::withTrashed()->where('username', $requestedUsername)->exists()) {
                throw ValidationException::withMessages([
                    'username' => 'El nombre de usuario ya está en uso.',
                ]);
            }
            $username = $requestedUsername;
        } else {
            $username = $this->userAccounts->generateUniqueUsername('doc_'.$document);
        }

        $plainPassword = $this->userAccounts->normalizeNullableString($validated['password'] ?? null) ?? $document;

        /** @var Teacher $teacher */
        $teacher = DB::transaction(function () use (
            $validated,
            $documentType,
            $document,
            $username,
            $plainPassword,
            $specialty
        ): Teacher {
            $user = User::query()->create([
                'first_name' => trim((string) $validated['first_name']),
                'paternal_surname' => trim((string) $validated['paternal_surname']),
                'maternal_surname' => $this->userAccounts->normalizeNullableString($validated['maternal_surname'] ?? null),
                'document_type' => $documentType,
                'document' => $document,
                'birth_date' => $validated['birth_date'] ?? null,
                'email' => $this->userAccounts->normalizeNullableString($validated['email'] ?? null),
                'phone' => $this->userAccounts->normalizeNullableString($validated['phone'] ?? null),
                'username' => $username,
                'password' => $plainPassword,
            ]);

            return Teacher::query()->create([
                'user_id' => $user->id,
                'specialty' => $specialty,
            ]);
        });

        return [
            'teacher' => $this->loadTeacherDetail($teacher, $todayInPeru),
            'linked_existing_user' => false,
        ];
    }

    /**
     * Actualiza los datos personales, contacto, credenciales opcionales y especialidad de un docente.
     *
     * @param  array<string, mixed>  $validated
     */
    public function updateTeacher(Teacher $teacher, array $validated, DocumentType $documentType, string $todayInPeru): Teacher
    {
        $user = $teacher->user;
        abort_if($user === null, 404, 'El usuario asociado al docente no existe.');

        $document = trim((string) $validated['document']);

        $documentTaken = User::withTrashed()
            ->where('document_type', $documentType->value)
            ->where('document', $document)
            ->where('id', '!=', $user->id)
            ->exists();

        if ($documentTaken) {
            throw ValidationException::withMessages([
                'document' => 'Ya existe otro usuario registrado con este tipo y número de documento.',
            ]);
        }

        $newUsername = $user->username;
        $requestedUsername = array_key_exists('username', $validated)
            ? $this->userAccounts->normalizeNullableString($validated['username'])
            : null;

        if ($requestedUsername !== null && $requestedUsername !== $user->username) {
            $usernameTaken = User::withTrashed()
                ->where('username', $requestedUsername)
                ->where('id', '!=', $user->id)
                ->exists();

            if ($usernameTaken) {
                throw ValidationException::withMessages([
                    'username' => 'El nombre de usuario ya está en uso.',
                ]);
            }
            $newUsername = $requestedUsername;
        } elseif ($user->username === 'doc_'.$user->document && $document !== $user->document) {
            $candidate = 'doc_'.$document;
            if (! User::withTrashed()->where('username', $candidate)->where('id', '!=', $user->id)->exists()) {
                $newUsername = $candidate;
            }
        }

        $newPassword = array_key_exists('password', $validated)
            ? $this->userAccounts->normalizeNullableString($validated['password'])
            : null;

        DB::transaction(function () use (
            $user,
            $teacher,
            $validated,
            $documentType,
            $document,
            $newUsername,
            $newPassword
        ): void {
            $userPayload = [
                'first_name' => trim((string) $validated['first_name']),
                'paternal_surname' => trim((string) $validated['paternal_surname']),
                'maternal_surname' => $this->userAccounts->normalizeNullableString($validated['maternal_surname'] ?? null),
                'document_type' => $documentType,
                'document' => $document,
                'birth_date' => $validated['birth_date'] ?? null,
                'email' => $this->userAccounts->normalizeNullableString($validated['email'] ?? null),
                'phone' => $this->userAccounts->normalizeNullableString($validated['phone'] ?? null),
                'username' => $newUsername,
            ];

            if ($newPassword !== null) {
                $userPayload['password'] = $newPassword;
            }

            $user->update($userPayload);

            $teacher->update([
                'specialty' => $this->userAccounts->normalizeNullableString($validated['specialty'] ?? null),
            ]);
        });

        return $this->loadTeacherDetail($teacher, $todayInPeru);
    }

    /**
     * Da de baja lógica un perfil docente si no tiene cursos programados vigentes o futuros.
     */
    public function deactivateTeacher(Teacher $teacher, string $todayInPeru): void
    {
        $hasActiveCourses = $teacher->scheduledCourses()
            ->whereDate('end_date', '>=', $todayInPeru)
            ->exists();

        if ($hasActiveCourses) {
            throw ValidationException::withMessages([
                'teacher' => 'No se puede dar de baja al docente porque tiene cursos programados vigentes o futuros asignados.',
            ]);
        }

        $teacher->delete();
    }

    /**
     * Reactiva un perfil docente previamente dado de baja.
     */
    public function restoreTeacher(Teacher $teacher, string $todayInPeru): Teacher
    {
        if (! $teacher->trashed()) {
            throw ValidationException::withMessages([
                'teacher' => 'El docente ya se encuentra activo.',
            ]);
        }

        $userExists = User::query()->whereKey($teacher->user_id)->exists();
        if (! $userExists) {
            throw ValidationException::withMessages([
                'teacher' => 'No se puede reactivar el docente porque su cuenta de usuario base está desactivada.',
            ]);
        }

        $teacher->restore();

        return $this->loadTeacherDetail($teacher, $todayInPeru);
    }

    private function loadTeacherDetail(Teacher $teacher, string $todayInPeru): Teacher
    {
        $teacher->load([
            'user:id,first_name,paternal_surname,maternal_surname,document_type,document,birth_date,email,phone,username',
        ])->loadCount([
            'scheduledCourses' => fn (Builder $q) => $q->whereDate('end_date', '>=', $todayInPeru),
        ]);

        return $teacher;
    }
}
