<?php

declare(strict_types=1);

use App\Http\Controllers\Admin\AdminPageController;
use App\Http\Controllers\Auth\AuthenticatedSessionController;
use Illuminate\Support\Facades\Route;

// Página Principal Pública
Route::inertia('/', 'Welcome')->name('home');

// Rutas de Autenticación Web
Route::middleware('guest')->group(function (): void {
    Route::get('/login', [AuthenticatedSessionController::class, 'create'])->name('login');
    Route::post('/login', [AuthenticatedSessionController::class, 'store'])->name('login.store');
});

Route::post('/logout', [AuthenticatedSessionController::class, 'destroy'])
    ->middleware('auth')
    ->name('logout');

// Shells Inertia del Panel Administrativo (todos los datos y mutaciones pasan por /api/admin/*)
Route::middleware(['auth'])->prefix('admin')->group(function (): void {
    Route::get('/', [AdminPageController::class, 'dashboard'])->name('admin');
    Route::get('/sedes', [AdminPageController::class, 'branches'])->name('admin.sedes.index');
    Route::get('/sedes/{branch}', [AdminPageController::class, 'branchDetail'])->whereNumber('branch')->name('admin.sedes.show');
    Route::get('/oferta-academica', [AdminPageController::class, 'academicOffer'])->name('admin.oferta-academica');
    Route::get('/matriculas', [AdminPageController::class, 'enrollments'])->name('admin.matriculas');
    Route::get('/alumnos', [AdminPageController::class, 'enrollments'])->name('admin.alumnos');
    Route::get('/asistencias', [AdminPageController::class, 'attendances'])->name('admin.asistencias');
});
