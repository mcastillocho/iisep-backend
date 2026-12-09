<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Resources\ProfileResource;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

class ProfileController extends Controller
{
    /**
     * Devuelve el perfil del usuario autenticado y sus roles activos (Staff/Docente/Estudiante).
     */
    public function show(Request $request): JsonResponse
    {
        /** @var User $authUser */
        $authUser = $request->user();

        $user = $this->loadProfileUser($authUser->id);

        return response()->json([
            'data' => (new ProfileResource($user))->resolve($request),
        ]);
    }

    /**
     * Actualiza únicamente los datos básicos editables por el propio usuario (email, phone, birth_date).
     */
    public function update(Request $request): JsonResponse
    {
        /** @var User $authUser */
        $authUser = $request->user();
        $todayInPeru = Carbon::now('America/Lima')->toDateString();

        $validated = $request->validate([
            'email' => ['sometimes', 'nullable', 'email', 'max:255'],
            'phone' => ['sometimes', 'nullable', 'string', 'max:50'],
            'birth_date' => ['sometimes', 'nullable', 'date_format:Y-m-d', 'before_or_equal:'.$todayInPeru],
        ]);

        $payload = [];

        if (array_key_exists('email', $validated)) {
            $payload['email'] = $this->normalizeNullableString($validated['email']);
        }
        if (array_key_exists('phone', $validated)) {
            $payload['phone'] = $this->normalizeNullableString($validated['phone']);
        }
        if (array_key_exists('birth_date', $validated)) {
            $payload['birth_date'] = $validated['birth_date'];
        }

        if ($payload !== []) {
            $authUser->update($payload);
        }

        $user = $this->loadProfileUser($authUser->id);

        return response()->json([
            'message' => 'Perfil actualizado correctamente.',
            'data' => (new ProfileResource($user))->resolve($request),
        ]);
    }

    /**
     * Cambia la contraseña del usuario autenticado validando su contraseña actual.
     */
    public function updatePassword(Request $request): JsonResponse
    {
        /** @var User $authUser */
        $authUser = $request->user();

        $validated = $request->validate([
            'current_password' => ['required', 'string', 'current_password'],
            'password' => ['required', 'string', 'min:8', 'max:100', 'confirmed', 'different:current_password'],
        ]);

        $authUser->update([
            'password' => (string) $validated['password'],
        ]);

        return response()->json([
            'message' => 'Contraseña actualizada correctamente.',
        ]);
    }

    private function loadProfileUser(int $userId): User
    {
        return User::query()
            ->select([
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
            ])
            ->whereKey($userId)
            ->with([
                'staff:id,user_id,branch_id,position',
                'staff.branch:id,name',
                'teacher:id,user_id,specialty',
                'student:id,user_id,guardian_id',
            ])
            ->withCount(['studentsAsGuardian', 'guardianEnrollments'])
            ->firstOrFail();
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
