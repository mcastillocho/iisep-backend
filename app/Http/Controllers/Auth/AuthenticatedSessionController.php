<?php

declare(strict_types=1);

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class AuthenticatedSessionController extends Controller
{
    /**
     * Renderiza el shell Inertia de inicio de sesión.
     * Las operaciones de login y logout se procesan vía /api/auth/login y /api/auth/logout.
     */
    public function create(Request $request): Response|RedirectResponse
    {
        if ($request->user()) {
            if ($request->user()->isStaff()) {
                return redirect()->intended(route('admin'));
            }

            return redirect()->intended(route('home'));
        }

        return Inertia::render('Auth/Login');
    }
}
