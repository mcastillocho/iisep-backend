<?php

declare(strict_types=1);

namespace App\Services;

use App\Enums\DocumentType;
use App\Enums\StaffPosition;
use App\Models\Branch;
use App\Models\Staff;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class StaffService
{
    public function __construct(
        private readonly UserAccountService $userAccounts,
    ) {}

    /**
     * Registra un miembro del personal administrativo o vincula el rol staff a un User existente.
     *
     * @param  array<string, mixed>  $validated
     * @return array{staff: Staff, linked_existing_user: bool}
     */
    public function createOrLinkStaff(array $validated, DocumentType $documentType): array
    {
        $document = trim((string) $validated['document']);
        $position = StaffPosition::from((string) $validated['position']);
        $branchId = $position === StaffPosition::ADMIN ? null : (int) $validated['branch_id'];

        $existingUser = User::withTrashed()
            ->where('document_type', $documentType->value)
            ->where('document', $document)
            ->first();

        if ($existingUser !== null) {
            if ($existingUser->trashed()) {
                throw ValidationException::withMessages([
                    'document' => 'Existe una cuenta de usuario desactivada con este documento.',
                ]);
            }

            $existingStaff = Staff::withTrashed()
                ->where('user_id', $existingUser->id)
                ->first();

            if ($existingStaff !== null) {
                if ($existingStaff->trashed()) {
                    throw ValidationException::withMessages([
                        'document' => "Este usuario ya tuvo un perfil staff dado de baja (ID {$existingStaff->id}). Reactívalo mediante PATCH /api/admin/staff/{$existingStaff->id}/reactivar.",
                    ]);
                }

                throw ValidationException::withMessages([
                    'document' => 'Este documento ya pertenece a un miembro del personal administrativo.',
                ]);
            }

            // Reutiliza User existente sin sobreescribir credenciales ni identidad
            $member = Staff::query()->create([
                'user_id' => $existingUser->id,
                'position' => $position->value,
                'branch_id' => $branchId,
            ]);

            return [
                'staff' => $this->loadMemberRelations($member),
                'linked_existing_user' => true,
            ];
        }

        $requestedUsername = $this->userAccounts->normalizeNullableString($validated['username'] ?? null);

        if ($requestedUsername !== null) {
            if (User::withTrashed()->where('username', $requestedUsername)->exists()) {
                throw ValidationException::withMessages([
                    'username' => 'El nombre de usuario ya está en uso.',
                ]);
            }
            $username = $requestedUsername;
        } else {
            $username = $this->userAccounts->generateUniqueUsername('stf_'.$document);
        }

        $plainPassword = $this->userAccounts->normalizeNullableString($validated['password'] ?? null) ?? $document;

        /** @var Staff $member */
        $member = DB::transaction(function () use (
            $validated,
            $documentType,
            $document,
            $username,
            $plainPassword,
            $position,
            $branchId
        ): Staff {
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

            return Staff::query()->create([
                'user_id' => $user->id,
                'position' => $position->value,
                'branch_id' => $branchId,
            ]);
        });

        return [
            'staff' => $this->loadMemberRelations($member),
            'linked_existing_user' => false,
        ];
    }

    /**
     * Actualiza cargo, sede, datos personales o credenciales de un miembro del staff con protección anti-lockout.
     *
     * @param  array<string, mixed>  $validated
     */
    public function updateStaff(Staff $actorStaff, Staff $staff, array $validated, DocumentType $documentType): Staff
    {
        $user = $staff->user;
        abort_if($user === null, 404, 'El usuario asociado al personal no existe.');

        $targetPosition = StaffPosition::from((string) $validated['position']);
        $targetBranchId = $targetPosition === StaffPosition::ADMIN ? null : (int) $validated['branch_id'];

        // Protección anti-lockout: no se puede degradar el último Admin General activo ni degradarse a sí mismo
        if ($staff->isAdmin() && $targetPosition !== StaffPosition::ADMIN) {
            if ($actorStaff->id === $staff->id) {
                throw ValidationException::withMessages([
                    'position' => 'No puedes cambiar tu propio cargo desde Administrador General a un rol de sede.',
                ]);
            }

            if ($this->countActiveAdmins() <= 1) {
                throw ValidationException::withMessages([
                    'position' => 'No se puede cambiar el cargo del último Administrador General activo del sistema.',
                ]);
            }
        }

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
        } elseif ($user->username === 'stf_'.$user->document && $document !== $user->document) {
            $candidate = 'stf_'.$document;
            if (! User::withTrashed()->where('username', $candidate)->where('id', '!=', $user->id)->exists()) {
                $newUsername = $candidate;
            }
        }

        $newPassword = array_key_exists('password', $validated)
            ? $this->userAccounts->normalizeNullableString($validated['password'])
            : null;

        DB::transaction(function () use (
            $user,
            $staff,
            $validated,
            $documentType,
            $document,
            $newUsername,
            $newPassword,
            $targetPosition,
            $targetBranchId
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

            $staff->update([
                'position' => $targetPosition->value,
                'branch_id' => $targetBranchId,
            ]);
        });

        return $this->loadMemberRelations($staff);
    }

    /**
     * Da de baja lógica únicamente el perfil Staff con protección anti-lockout.
     */
    public function deactivateStaff(Staff $actorStaff, Staff $staff): void
    {
        if ($actorStaff->id === $staff->id) {
            throw ValidationException::withMessages([
                'staff' => 'No puedes dar de baja tu propio perfil administrativo.',
            ]);
        }

        if ($staff->isAdmin() && $this->countActiveAdmins() <= 1) {
            throw ValidationException::withMessages([
                'staff' => 'No se puede dar de baja al último Administrador General activo del sistema.',
            ]);
        }

        $staff->delete();
    }

    /**
     * Reactiva un perfil staff dado de baja verificando cuenta base y sede activa.
     */
    public function restoreStaff(Staff $staff, ?int $branchIdInput): Staff
    {
        if (! $staff->trashed()) {
            throw ValidationException::withMessages([
                'staff' => 'El miembro del personal ya se encuentra activo.',
            ]);
        }

        $userActive = User::query()->whereKey($staff->user_id)->exists();
        if (! $userActive) {
            throw ValidationException::withMessages([
                'staff' => 'No se puede reactivar el perfil porque su cuenta de usuario base está desactivada.',
            ]);
        }

        if (! $staff->isAdmin()) {
            $targetBranchId = $branchIdInput ?? $staff->branch_id;

            $branchActive = $targetBranchId !== null && Branch::query()
                ->whereKey($targetBranchId)
                ->where('is_active', true)
                ->exists();

            if (! $branchActive) {
                throw ValidationException::withMessages([
                    'branch_id' => 'La sede asignada ya no está activa. Indica un branch_id activo para reactivar a este personal.',
                ]);
            }

            if ($targetBranchId !== $staff->branch_id) {
                $staff->branch_id = $targetBranchId;
            }
        }

        $staff->restore();

        return $this->loadMemberRelations($staff);
    }

    private function countActiveAdmins(): int
    {
        return Staff::query()
            ->whereNull('branch_id')
            ->where(function (Builder $q): void {
                $q->whereNull('position')
                    ->orWhere('position', StaffPosition::ADMIN->value);
            })
            ->count();
    }

    private function loadMemberRelations(Staff $member): Staff
    {
        $member->load([
            'user:id,first_name,paternal_surname,maternal_surname,document_type,document,birth_date,email,phone,username',
            'user.teacher:id,user_id',
            'user.student:id,user_id',
            'branch:id,name',
        ]);

        return $member;
    }
}
