<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Admin;

use App\Enums\DocumentType;
use App\Enums\StaffPosition;
use App\Http\Controllers\Controller;
use App\Http\Resources\Admin\StaffResource;
use App\Models\Branch;
use App\Models\Staff;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class StaffController extends Controller
{
    /**
     * Lista el personal administrativo (exclusivo Admin General) con filtros y paginación opcional.
     */
    public function index(Request $request): JsonResponse
    {
        $this->requireAdmin($request);

        $validated = $request->validate([
            'branch_id' => ['nullable', 'integer', Rule::exists('branches', 'id')->whereNull('deleted_at')],
            'position' => ['nullable', Rule::enum(StaffPosition::class)],
            'search' => ['nullable', 'string', 'max:120'],
            'include_inactive' => ['nullable', 'boolean'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $includeInactive = (bool) ($validated['include_inactive'] ?? false);
        $search = isset($validated['search']) ? trim((string) $validated['search']) : '';

        $query = Staff::query()
            ->select(['id', 'user_id', 'branch_id', 'position', 'deleted_at'])
            ->with([
                'user' => function ($q): void {
                    $q->withTrashed()->select([
                        'id',
                        'first_name',
                        'paternal_surname',
                        'maternal_surname',
                        'document_type',
                        'document',
                        'birth_date',
                        'email',
                        'phone',
                        'username',
                    ]);
                },
                'branch' => function ($q): void {
                    $q->withTrashed()->select(['id', 'name']);
                },
            ]);

        if ($includeInactive) {
            $query->withTrashed();
        }

        if (isset($validated['branch_id'])) {
            $query->where('branch_id', (int) $validated['branch_id']);
        }

        if (isset($validated['position'])) {
            $query->where('position', (string) $validated['position']);
        }

        if ($search !== '') {
            $like = '%'.mb_strtolower($search).'%';
            $query->whereHas('user', function (Builder $userQuery) use ($like): void {
                $userQuery->whereRaw('LOWER(first_name) LIKE ?', [$like])
                    ->orWhereRaw('LOWER(paternal_surname) LIKE ?', [$like])
                    ->orWhereRaw('LOWER(COALESCE(maternal_surname, \'\')) LIKE ?', [$like])
                    ->orWhereRaw('LOWER(document) LIKE ?', [$like])
                    ->orWhereRaw('LOWER(COALESCE(email, \'\')) LIKE ?', [$like])
                    ->orWhereRaw('LOWER(username) LIKE ?', [$like]);
            });
        }

        $query->orderBy('id');

        if (isset($validated['per_page'])) {
            $paginator = $query->paginate((int) $validated['per_page']);

            return response()->json([
                'data' => StaffResource::collection($paginator->items())->resolve($request),
                'meta' => [
                    'current_page' => $paginator->currentPage(),
                    'last_page' => $paginator->lastPage(),
                    'per_page' => $paginator->perPage(),
                    'total' => $paginator->total(),
                ],
            ]);
        }

        $members = $query->get();

        return response()->json([
            'data' => StaffResource::collection($members)->resolve($request),
        ]);
    }

    /**
     * Devuelve el detalle de un miembro del staff junto a sus roles paralelos activos.
     */
    public function show(Request $request, Staff $staff): JsonResponse
    {
        $this->requireAdmin($request);

        $loaded = Staff::query()
            ->select(['id', 'user_id', 'branch_id', 'position', 'deleted_at'])
            ->whereKey($staff->id)
            ->with([
                'user:id,first_name,paternal_surname,maternal_surname,document_type,document,birth_date,email,phone,username',
                'user.teacher:id,user_id',
                'user.student:id,user_id',
                'branch:id,name',
            ])
            ->firstOrFail();

        return response()->json([
            'data' => (new StaffResource($loaded))->resolve($request),
        ]);
    }

    /**
     * Registra un miembro de personal administrativo o vincula rol staff a un User existente.
     */
    public function store(Request $request): JsonResponse
    {
        $this->requireAdmin($request);
        $todayInPeru = Carbon::now('America/Lima')->toDateString();

        $documentTypeInput = (string) ($request->input('document_type') ?: DocumentType::DNI->value);
        $rawDocument = trim((string) $request->input('document', ''));

        $existingUserPreview = $rawDocument !== '' && DocumentType::tryFrom($documentTypeInput) !== null
            ? User::withTrashed()
                ->where('document_type', $documentTypeInput)
                ->where('document', $rawDocument)
                ->first()
            : null;

        $isNewUser = $existingUserPreview === null;
        $positionInput = (string) $request->input('position', '');
        $requiresBranch = $positionInput !== StaffPosition::ADMIN->value;

        $validated = $request->validate([
            'first_name' => [Rule::requiredIf($isNewUser), 'nullable', 'string', 'max:100'],
            'paternal_surname' => [Rule::requiredIf($isNewUser), 'nullable', 'string', 'max:100'],
            'maternal_surname' => ['nullable', 'string', 'max:100'],
            'document_type' => ['nullable', Rule::enum(DocumentType::class)],
            'document' => [
                'required',
                'string',
                $documentTypeInput === DocumentType::DNI->value ? 'regex:/^\d{8}$/' : 'max:20',
            ],
            'birth_date' => ['nullable', 'date_format:Y-m-d', 'before_or_equal:'.$todayInPeru],
            'email' => ['nullable', 'email', 'max:255'],
            'phone' => ['nullable', 'string', 'max:50'],
            'position' => ['required', Rule::enum(StaffPosition::class)],
            'branch_id' => [
                Rule::requiredIf($requiresBranch),
                'nullable',
                'integer',
                Rule::exists('branches', 'id')->whereNull('deleted_at')->where('is_active', true),
            ],
            'username' => ['nullable', 'string', 'min:3', 'max:50', 'regex:/^[A-Za-z0-9._-]+$/'],
            'password' => ['nullable', 'string', 'min:6', 'max:100'],
        ]);

        $documentType = DocumentType::from($documentTypeInput);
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

            $this->loadMemberRelations($member);

            return response()->json([
                'message' => 'Perfil administrativo vinculado al usuario existente correctamente.',
                'linked_existing_user' => true,
                'data' => (new StaffResource($member))->resolve($request),
            ], 201);
        }

        $requestedUsername = $this->normalizeNullableString($validated['username'] ?? null);

        if ($requestedUsername !== null) {
            if (User::withTrashed()->where('username', $requestedUsername)->exists()) {
                throw ValidationException::withMessages([
                    'username' => 'El nombre de usuario ya está en uso.',
                ]);
            }
            $username = $requestedUsername;
        } else {
            $username = $this->generateUniqueUsername($document);
        }

        $plainPassword = $this->normalizeNullableString($validated['password'] ?? null) ?? $document;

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
                'maternal_surname' => $this->normalizeNullableString($validated['maternal_surname'] ?? null),
                'document_type' => $documentType,
                'document' => $document,
                'birth_date' => $validated['birth_date'] ?? null,
                'email' => $this->normalizeNullableString($validated['email'] ?? null),
                'phone' => $this->normalizeNullableString($validated['phone'] ?? null),
                'username' => $username,
                'password' => $plainPassword,
            ]);

            return Staff::query()->create([
                'user_id' => $user->id,
                'position' => $position->value,
                'branch_id' => $branchId,
            ]);
        });

        $this->loadMemberRelations($member);

        return response()->json([
            'message' => 'Personal administrativo registrado correctamente.',
            'linked_existing_user' => false,
            'data' => (new StaffResource($member))->resolve($request),
        ], 201);
    }

    /**
     * Actualiza cargo, sede, datos personales o credenciales de un miembro del staff.
     */
    public function update(Request $request, Staff $staff): JsonResponse
    {
        $actorStaff = $this->requireAdmin($request);
        $todayInPeru = Carbon::now('America/Lima')->toDateString();

        $user = $staff->user;
        abort_if($user === null, 404, 'El usuario asociado al personal no existe.');

        $documentTypeInput = (string) ($request->input('document_type') ?: $user->document_type->value);
        $positionInput = (string) ($request->input('position') ?: ($staff->position ?? StaffPosition::ADMIN->value));
        $requiresBranch = $positionInput !== StaffPosition::ADMIN->value;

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
            'email' => ['nullable', 'email', 'max:255'],
            'phone' => ['nullable', 'string', 'max:50'],
            'position' => ['required', Rule::enum(StaffPosition::class)],
            'branch_id' => [
                Rule::requiredIf($requiresBranch),
                'nullable',
                'integer',
                Rule::exists('branches', 'id')->whereNull('deleted_at')->where('is_active', true),
            ],
            'username' => ['sometimes', 'nullable', 'string', 'min:3', 'max:50', 'regex:/^[A-Za-z0-9._-]+$/'],
            'password' => ['sometimes', 'nullable', 'string', 'min:6', 'max:100'],
        ]);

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

        $documentType = DocumentType::from($documentTypeInput);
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
            ? $this->normalizeNullableString($validated['username'])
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
            ? $this->normalizeNullableString($validated['password'])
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
                'maternal_surname' => $this->normalizeNullableString($validated['maternal_surname'] ?? null),
                'document_type' => $documentType,
                'document' => $document,
                'birth_date' => $validated['birth_date'] ?? null,
                'email' => $this->normalizeNullableString($validated['email'] ?? null),
                'phone' => $this->normalizeNullableString($validated['phone'] ?? null),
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

        $this->loadMemberRelations($staff);

        return response()->json([
            'message' => 'Personal administrativo actualizado correctamente.',
            'data' => (new StaffResource($staff))->resolve($request),
        ]);
    }

    /**
     * Da de baja lógica únicamente el perfil Staff (preservando User y otros roles).
     */
    public function destroy(Request $request, Staff $staff): JsonResponse
    {
        $actorStaff = $this->requireAdmin($request);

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

        return response()->json([
            'message' => 'Personal administrativo dado de baja correctamente.',
        ]);
    }

    /**
     * Reactiva un perfil staff dado de baja (permite reasignar branch_id si su sede previa ya no está activa).
     */
    public function restore(Request $request, Staff $staff): JsonResponse
    {
        $this->requireAdmin($request);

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

        $validated = $request->validate([
            'branch_id' => ['nullable', 'integer', Rule::exists('branches', 'id')->whereNull('deleted_at')->where('is_active', true)],
        ]);

        if (! $staff->isAdmin()) {
            $targetBranchId = isset($validated['branch_id']) ? (int) $validated['branch_id'] : $staff->branch_id;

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

        $this->loadMemberRelations($staff);

        return response()->json([
            'message' => 'Personal administrativo reactivado correctamente.',
            'data' => (new StaffResource($staff))->resolve($request),
        ]);
    }

    private function requireAdmin(Request $request): Staff
    {
        $staff = $request->user()?->staff;
        abort_if(
            ! $staff instanceof Staff || ! $staff->isAdmin(),
            403,
            'Acceso restringido exclusivamente a Dirección General.'
        );

        return $staff;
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

    private function loadMemberRelations(Staff $member): void
    {
        $member->load([
            'user:id,first_name,paternal_surname,maternal_surname,document_type,document,birth_date,email,phone,username',
            'user.teacher:id,user_id',
            'user.student:id,user_id',
            'branch:id,name',
        ]);
    }

    private function generateUniqueUsername(string $document): string
    {
        $base = 'stf_'.$document;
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
