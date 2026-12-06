<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Admin;

use App\Enums\DocumentType;
use App\Http\Controllers\Controller;
use App\Http\Resources\Admin\TeacherResource;
use App\Models\Staff;
use App\Models\Teacher;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class TeacherController extends Controller
{
    /**
     * Lista los docentes registrados con select/with estricto, filtros y paginación opcional.
     */
    public function index(Request $request): JsonResponse
    {
        $staff = $this->requireStaff($request);
        $todayInPeru = Carbon::now('America/Lima')->toDateString();

        $validated = $request->validate([
            'search' => ['nullable', 'string', 'max:120'],
            'include_inactive' => ['nullable', 'boolean'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $search = isset($validated['search']) ? trim((string) $validated['search']) : '';
        $includeInactive = (bool) ($validated['include_inactive'] ?? false);

        if ($includeInactive && ! $staff->isAdmin()) {
            abort(403, 'Solo Dirección General puede consultar docentes dados de baja.');
        }

        $query = Teacher::query()
            ->select(['id', 'user_id', 'specialty', 'deleted_at'])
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
            ])
            ->withCount([
                'scheduledCourses' => fn (Builder $q) => $q->whereDate('end_date', '>=', $todayInPeru),
            ]);

        if ($includeInactive) {
            $query->withTrashed();
        }

        if ($search !== '') {
            $like = '%'.mb_strtolower($search).'%';
            $query->where(function (Builder $q) use ($like): void {
                $q->whereRaw('LOWER(COALESCE(specialty, \'\')) LIKE ?', [$like])
                    ->orWhereHas('user', function (Builder $userQuery) use ($like): void {
                        $userQuery->whereRaw('LOWER(first_name) LIKE ?', [$like])
                            ->orWhereRaw('LOWER(paternal_surname) LIKE ?', [$like])
                            ->orWhereRaw('LOWER(COALESCE(maternal_surname, \'\')) LIKE ?', [$like])
                            ->orWhereRaw('LOWER(document) LIKE ?', [$like])
                            ->orWhereRaw('LOWER(COALESCE(email, \'\')) LIKE ?', [$like]);
                    });
            });
        }

        $query->orderBy('id');

        if (isset($validated['per_page'])) {
            $paginator = $query->paginate((int) $validated['per_page']);

            return response()->json([
                'data' => TeacherResource::collection($paginator->items())->resolve($request),
                'meta' => [
                    'current_page' => $paginator->currentPage(),
                    'last_page' => $paginator->lastPage(),
                    'per_page' => $paginator->perPage(),
                    'total' => $paginator->total(),
                ],
            ]);
        }

        $teachers = $query->get();

        return response()->json([
            'data' => TeacherResource::collection($teachers)->resolve($request),
        ]);
    }

    /**
     * Devuelve el detalle de un docente y sus cursos asignados.
     */
    public function show(Request $request, Teacher $teacher): JsonResponse
    {
        $this->requireStaff($request);
        $todayInPeru = Carbon::now('America/Lima')->toDateString();

        $loaded = Teacher::query()
            ->select(['id', 'user_id', 'specialty', 'deleted_at'])
            ->whereKey($teacher->id)
            ->with([
                'user:id,first_name,paternal_surname,maternal_surname,document_type,document,birth_date,email,phone,username',
                'scheduledCourses' => function ($q): void {
                    $q->select(['id', 'branch_id', 'course_id', 'teacher_id', 'start_date', 'end_date'])
                        ->whereHas('course')
                        ->whereHas('branch', fn (Builder $b) => $b->where('is_active', true))
                        ->orderByDesc('start_date')
                        ->orderByDesc('id');
                },
                'scheduledCourses.branch:id,name',
                'scheduledCourses.course:id,name',
                'scheduledCourses.schedules' => function ($q): void {
                    $q->select(['id', 'scheduled_course_id', 'classroom_id', 'day_of_week', 'start_time', 'end_time'])
                        ->orderBy('day_of_week')
                        ->orderBy('start_time');
                },
                'scheduledCourses.schedules.classroom:id,name',
            ])
            ->withCount([
                'scheduledCourses' => fn (Builder $q) => $q->whereDate('end_date', '>=', $todayInPeru),
            ])
            ->firstOrFail();

        return response()->json([
            'data' => (new TeacherResource($loaded))->resolve($request),
        ]);
    }

    /**
     * Registra un docente nuevo (User + Teacher) o vincula el rol docente a un User existente.
     */
    public function store(Request $request): JsonResponse
    {
        $this->requireCoordOrAdmin($request);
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
            'specialty' => ['nullable', 'string', 'max:500'],
            'username' => ['nullable', 'string', 'min:3', 'max:50', 'regex:/^[A-Za-z0-9._-]+$/'],
            'password' => ['nullable', 'string', 'min:6', 'max:100'],
        ]);

        $documentType = DocumentType::from($documentTypeInput);
        $document = trim((string) $validated['document']);
        $specialty = $this->normalizeNullableString($validated['specialty'] ?? null);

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

            $this->loadTeacherDetail($teacher, $todayInPeru);

            return response()->json([
                'message' => 'Perfil docente vinculado al usuario existente correctamente.',
                'linked_existing_user' => true,
                'data' => (new TeacherResource($teacher))->resolve($request),
            ], 201);
        }

        // Usuario nuevo: resolver username único y password inicial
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
                'maternal_surname' => $this->normalizeNullableString($validated['maternal_surname'] ?? null),
                'document_type' => $documentType,
                'document' => $document,
                'birth_date' => $validated['birth_date'] ?? null,
                'email' => $this->normalizeNullableString($validated['email'] ?? null),
                'phone' => $this->normalizeNullableString($validated['phone'] ?? null),
                'username' => $username,
                'password' => $plainPassword,
            ]);

            return Teacher::query()->create([
                'user_id' => $user->id,
                'specialty' => $specialty,
            ]);
        });

        $this->loadTeacherDetail($teacher, $todayInPeru);

        return response()->json([
            'message' => 'Docente registrado correctamente.',
            'linked_existing_user' => false,
            'data' => (new TeacherResource($teacher))->resolve($request),
        ], 201);
    }

    /**
     * Actualiza los datos personales, contacto y especialidad de un docente.
     */
    public function update(Request $request, Teacher $teacher): JsonResponse
    {
        $staff = $this->requireCoordOrAdmin($request);
        $todayInPeru = Carbon::now('America/Lima')->toDateString();

        $teacher->load(['user.staff:id,user_id,branch_id,position']);
        $user = $teacher->user;

        abort_if($user === null, 404, 'El usuario asociado al docente no existe.');

        // Anti-escalamiento: Coordinación no puede modificar un usuario que también es Admin General
        if (! $staff->isAdmin() && $user->staff !== null && $user->staff->isAdmin()) {
            abort(403, 'No tienes permisos para modificar el perfil de un Administrador General.');
        }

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
            'email' => ['nullable', 'email', 'max:255'],
            'phone' => ['nullable', 'string', 'max:50'],
            'specialty' => ['nullable', 'string', 'max:500'],
            'username' => ['sometimes', 'nullable', 'string', 'min:3', 'max:50', 'regex:/^[A-Za-z0-9._-]+$/'],
            'password' => ['sometimes', 'nullable', 'string', 'min:6', 'max:100'],
        ]);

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
        } elseif ($user->username === 'doc_'.$user->document && $document !== $user->document) {
            $candidate = 'doc_'.$document;
            if (! User::withTrashed()->where('username', $candidate)->where('id', '!=', $user->id)->exists()) {
                $newUsername = $candidate;
            }
        }

        $newPassword = array_key_exists('password', $validated)
            ? $this->normalizeNullableString($validated['password'])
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

            $teacher->update([
                'specialty' => $this->normalizeNullableString($validated['specialty'] ?? null),
            ]);
        });

        $this->loadTeacherDetail($teacher, $todayInPeru);

        return response()->json([
            'message' => 'Docente actualizado correctamente.',
            'data' => (new TeacherResource($teacher))->resolve($request),
        ]);
    }

    /**
     * Da de baja lógica un perfil docente (solo Admin General).
     * Bloquea si tiene cursos programados vigentes o futuros.
     */
    public function destroy(Request $request, Teacher $teacher): JsonResponse
    {
        $this->requireAdmin($request);
        $todayInPeru = Carbon::now('America/Lima')->toDateString();

        $hasActiveCourses = $teacher->scheduledCourses()
            ->whereDate('end_date', '>=', $todayInPeru)
            ->exists();

        if ($hasActiveCourses) {
            throw ValidationException::withMessages([
                'teacher' => 'No se puede dar de baja al docente porque tiene cursos programados vigentes o futuros asignados.',
            ]);
        }

        $teacher->delete();

        return response()->json([
            'message' => 'Docente dado de baja correctamente.',
        ]);
    }

    /**
     * Reactiva un perfil docente previamente dado de baja (solo Admin General).
     */
    public function restore(Request $request, Teacher $teacher): JsonResponse
    {
        $this->requireAdmin($request);
        $todayInPeru = Carbon::now('America/Lima')->toDateString();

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

        $this->loadTeacherDetail($teacher, $todayInPeru);

        return response()->json([
            'message' => 'Docente reactivado correctamente.',
            'data' => (new TeacherResource($teacher))->resolve($request),
        ]);
    }

    private function requireStaff(Request $request): Staff
    {
        $staff = $request->user()?->staff;
        abort_if(! $staff instanceof Staff, 403, 'Acceso restringido al personal administrativo.');

        return $staff;
    }

    private function requireCoordOrAdmin(Request $request): Staff
    {
        $staff = $this->requireStaff($request);
        abort_if(
            ! $staff->isAdmin() && ! $staff->isCoordinador(),
            403,
            'Solo Coordinación Académica o Dirección General pueden gestionar docentes.'
        );

        return $staff;
    }

    private function requireAdmin(Request $request): Staff
    {
        $staff = $this->requireStaff($request);
        abort_if(
            ! $staff->isAdmin(),
            403,
            'Solo Dirección General puede dar de baja o reactivar docentes.'
        );

        return $staff;
    }

    private function loadTeacherDetail(Teacher $teacher, string $todayInPeru): void
    {
        $teacher->load([
            'user:id,first_name,paternal_surname,maternal_surname,document_type,document,birth_date,email,phone,username',
        ])->loadCount([
            'scheduledCourses' => fn (Builder $q) => $q->whereDate('end_date', '>=', $todayInPeru),
        ]);
    }

    private function generateUniqueUsername(string $document): string
    {
        $base = 'doc_'.$document;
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
