<?php

declare(strict_types=1);

use App\Http\Controllers\Api\Admin\AttendanceController;
use App\Http\Controllers\Api\Admin\StaffController;
use App\Http\Controllers\Api\Admin\StudentCareerController;
use App\Http\Controllers\Api\Admin\TeacherController;
use App\Http\Controllers\Api\ProfileController;
use App\Http\Controllers\Api\SummaryKpiController;
use Illuminate\Support\Facades\Route;

// Perfil y seguridad de cuenta (cualquier usuario autenticado: Staff, Docente, Estudiante o Apoderado)
Route::middleware(['auth'])->prefix('perfil')->name('api.profile.')->group(function (): void {
    Route::get('/', [ProfileController::class, 'show'])->name('show');
    Route::put('/', [ProfileController::class, 'update'])->name('update');
    Route::put('/password', [ProfileController::class, 'updatePassword'])
        ->middleware('throttle:10,1')
        ->name('password');
});

// API REST JSON del Panel Administrativo
// Nota: actualmente usa sesión web (`auth`); al activar Sanctum basta cambiar a `auth:sanctum`.
Route::middleware(['auth'])->prefix('admin')->name('api.admin.')->group(function (): void {
    Route::get('/kpi', SummaryKpiController::class)->name('kpi');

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

    Route::prefix('docentes')->name('teachers.')->group(function (): void {
        Route::get('/', [TeacherController::class, 'index'])->name('index');
        Route::get('/{teacher}', [TeacherController::class, 'show'])->whereNumber('teacher')->name('show');
        Route::post('/', [TeacherController::class, 'store'])->name('store');
        Route::put('/{teacher}', [TeacherController::class, 'update'])->whereNumber('teacher')->name('update');
        Route::delete('/{teacher}', [TeacherController::class, 'destroy'])->whereNumber('teacher')->name('destroy');
        Route::patch('/{teacher}/reactivar', [TeacherController::class, 'restore'])->withTrashed()->whereNumber('teacher')->name('restore');
    });

    Route::prefix('student-careers')->name('student-careers.')->group(function (): void {
        Route::get('/', [StudentCareerController::class, 'index'])->name('index');
        Route::get('/{studentCareer}', [StudentCareerController::class, 'show'])->whereNumber('studentCareer')->name('show');
        Route::post('/', [StudentCareerController::class, 'store'])->name('store');
        Route::put('/{studentCareer}', [StudentCareerController::class, 'update'])->whereNumber('studentCareer')->name('update');
        Route::delete('/{studentCareer}', [StudentCareerController::class, 'destroy'])->whereNumber('studentCareer')->name('destroy');
    });

    Route::prefix('staff')->name('staff.')->group(function (): void {
        Route::get('/', [StaffController::class, 'index'])->name('index');
        Route::get('/{staff}', [StaffController::class, 'show'])->whereNumber('staff')->name('show');
        Route::post('/', [StaffController::class, 'store'])->name('store');
        Route::put('/{staff}', [StaffController::class, 'update'])->whereNumber('staff')->name('update');
        Route::delete('/{staff}', [StaffController::class, 'destroy'])->whereNumber('staff')->name('destroy');
        Route::patch('/{staff}/reactivar', [StaffController::class, 'restore'])->withTrashed()->whereNumber('staff')->name('restore');
    });
});
