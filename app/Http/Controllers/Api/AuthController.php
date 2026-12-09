<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Resources\ProfileResource;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\ValidationException;

class AuthController extends Controller
{
    /**
     * Inicia sesión mediante username o correo y responde JSON con el perfil y destino.
     */
    public function login(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'login' => ['required', 'string', 'max:255'],
            'password' => ['required', 'string', 'max:255'],
            'remember' => ['nullable', 'boolean'],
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
        $request->session()->regenerate();

        /** @var User $authUser */
        $authUser = Auth::guard('web')->user();

        $loadedUser = User::query()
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
            ->findOrFail($authUser->id);

        $redirectTo = $loadedUser->staff !== null
            ? route('admin', [], false)
            : route('home', [], false);

        return response()->json([
            'message' => 'Sesión iniciada correctamente.',
            'redirect_to' => $redirectTo,
            'user' => (new ProfileResource($loadedUser))->resolve($request),
        ]);
    }

    /**
     * Cierra la sesión activa, invalida la cookie de sesión y regenera el token CSRF.
     */
    public function logout(Request $request): JsonResponse
    {
        Auth::guard('web')->logout();

        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return response()->json([
            'message' => 'Sesión cerrada correctamente.',
            'redirect_to' => route('home', [], false),
        ]);
    }
}
