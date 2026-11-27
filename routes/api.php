<?php

declare(strict_types=1);

use App\Http\Controllers\Api\Admin\AttendanceController;
use Illuminate\Support\Facades\Route;

// API REST JSON del Panel Administrativo
// Nota: actualmente usa sesión web (`auth`); al activar Sanctum basta cambiar a `auth:sanctum`.
Route::middleware(['auth'])->prefix('admin')->name('api.admin.')->group(function (): void {
    Route::prefix('asistencias')->name('attendances.')->group(function (): void {
        Route::get('/sesiones', [AttendanceController::class, 'sessions'])->name('sessions');
        Route::get('/sesiones/{scheduledCourse}', [AttendanceController::class, 'roster'])->whereNumber('scheduledCourse')->name('roster');
        Route::get('/buscar-dni', [AttendanceController::class, 'searchByDni'])
            ->middleware('throttle:60,1')
            ->name('search-student');
        Route::post('/', [AttendanceController::class, 'store'])->name('store');
        Route::post('/nomina', [AttendanceController::class, 'storeRoster'])->name('bulk');
        Route::put('/{attendance}', [AttendanceController::class, 'update'])->whereNumber('attendance')->name('update');
    });
});
