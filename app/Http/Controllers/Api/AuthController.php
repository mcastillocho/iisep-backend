<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Resources\ProfileResource;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\ValidationException;
use Laravel\Sanctum\PersonalAccessToken;

class AuthController extends Controller
{
    /**
     * Inicia sesión por username o correo.
     * - Con `device_name`: emite un token Sanctum (`Authorization: Bearer <token>`) sin depender de sesión/CSRF.
     * - Sin `device_name`: inicia sesión SPA por cookie HttpOnly (`web` guard).
     */
    public function login(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'login' => ['required', 'string', 'max:255'],
            'password' => ['required', 'string', 'max:255'],
            'remember' => ['nullable', 'boolean'],
            'device_name' => ['nullable', 'string', 'max:120'],
        ]);

        $login = trim((string) $validated['login']);
        $throttleKey = 'api-login:'.mb_strtolower($login).'|'.(string) $request->ip();

        if (RateLimiter::tooManyAttempts($throttleKey, 5)) {
            $seconds = RateLimiter::availableIn($throttleKey);

            return response()->json([
                'message' => "Demasiados intentos fallidos. Intenta nuevamente en {$seconds} segundos.",
                'retry_after' => $seconds,
            ], 429);
        }

        $field = filter_var($login, FILTER_VALIDATE_EMAIL) ? 'email' : 'username';
        $deviceName = isset($validated['device_name']) ? trim((string) $validated['device_name']) : '';

        if ($deviceName !== '') {
            $candidate = User::query()->where($field, $login)->first();

            if ($candidate === null || ! Hash::check((string) $validated['password'], $candidate->password)) {
                RateLimiter::hit($throttleKey, 60);

                throw ValidationException::withMessages([
                    'login' => 'Las credenciales proporcionadas no coinciden con nuestros registros.',
                ]);
            }

            RateLimiter::clear($throttleKey);
            $loadedUser = $this->loadProfileUser($candidate->id);
            $plainTextToken = $loadedUser->createToken($deviceName)->plainTextToken;

            return response()->json([
                'message' => 'Sesión iniciada correctamente.',
                'token' => $plainTextToken,
                'token_type' => 'Bearer',
                'redirect_to' => $this->resolveRedirectTo($loadedUser),
                'user' => (new ProfileResource($loadedUser))->resolve($request),
            ]);
        }

        $credentials = [
            $field => $login,
            'password' => (string) $validated['password'],
        ];

        if (! Auth::guard('web')->attempt($credentials, (bool) ($validated['remember'] ?? false))) {
            RateLimiter::hit($throttleKey, 60);

            throw ValidationException::withMessages([
                'login' => 'Las credenciales proporcionadas no coinciden con nuestros registros.',
            ]);
        }

        RateLimiter::clear($throttleKey);

        if ($request->hasSession()) {
            $request->session()->regenerate();
        }

        /** @var User $authUser */
        $authUser = Auth::guard('web')->user();
        $loadedUser = $this->loadProfileUser($authUser->id);

        return response()->json([
            'message' => 'Sesión iniciada correctamente.',
            'redirect_to' => $this->resolveRedirectTo($loadedUser),
            'user' => (new ProfileResource($loadedUser))->resolve($request),
        ]);
    }

    /**
     * Cierra la sesión activa: revoca el token Bearer actual (si entró por token) o invalida la sesión cookie.
     */
    public function logout(Request $request): JsonResponse
    {
        $user = $request->user();
        $currentToken = $user instanceof User ? $user->currentAccessToken() : null;

        if ($currentToken instanceof PersonalAccessToken) {
            $currentToken->delete();
        } else {
            Auth::guard('web')->logout();

            if ($request->hasSession()) {
                $request->session()->invalidate();
                $request->session()->regenerateToken();
            }
        }

        Auth::forgetGuards();

        return response()->json([
            'message' => 'Sesión cerrada correctamente.',
            'redirect_to' => route('home', [], false),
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
            ->with([
                'staff:id,user_id,branch_id,position',
                'staff.branch:id,name',
                'teacher:id,user_id,specialty',
                'student:id,user_id,guardian_id',
            ])
            ->withCount(['studentsAsGuardian', 'guardianEnrollments'])
            ->findOrFail($userId);
    }

    private function resolveRedirectTo(User $user): string
    {
        return $user->staff !== null
            ? route('admin', [], false)
            : route('home', [], false);
    }
}
