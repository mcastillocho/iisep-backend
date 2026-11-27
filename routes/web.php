<?php

declare(strict_types=1);

use App\Http\Controllers\Admin\AcademicOfferController;
use App\Http\Controllers\Admin\AttendanceController;
use App\Http\Controllers\Admin\BranchController;
use App\Http\Controllers\Admin\CareerController;
use App\Http\Controllers\Admin\ClassroomController;
use App\Http\Controllers\Admin\ModuleController;
use App\Http\Controllers\Admin\ScheduledCourseController;
use App\Http\Controllers\Admin\WorkshopController;
use App\Http\Controllers\Auth\AuthenticatedSessionController;
use Illuminate\Support\Facades\Route;

// Página Principal Pública
Route::inertia('/', 'Welcome')->name('home');

// Rutas de Autenticación
Route::middleware('guest')->group(function (): void {
    Route::get('/login', [AuthenticatedSessionController::class, 'create'])->name('login');
    Route::post('/login', [AuthenticatedSessionController::class, 'store'])->name('login.store');
});

Route::post('/logout', [AuthenticatedSessionController::class, 'destroy'])
    ->middleware('auth')
    ->name('logout');

// Rutas Protegidas del Panel Administrativo (Requiere inicio de sesión de Staff)
Route::middleware(['auth'])->prefix('admin')->group(function (): void {
    Route::get('/', [BranchController::class, 'dashboard'])->name('admin');
    Route::get('/matriculas', [ScheduledCourseController::class, 'index'])->name('admin.matriculas');
    Route::get('/alumnos', [ScheduledCourseController::class, 'index'])->name('admin.alumnos');
    Route::get('/alumnos/buscar-dni', [ScheduledCourseController::class, 'searchStudentByDni'])
        ->middleware('throttle:60,1')
        ->name('admin.students.search');
    Route::post('/alumnos', [ScheduledCourseController::class, 'storeStudent'])->name('admin.students.store');
    Route::put('/alumnos/{student}', [ScheduledCourseController::class, 'updateStudent'])->whereNumber('student')->name('admin.students.update');
    Route::post('/cursos-aperturados', [ScheduledCourseController::class, 'store'])->name('admin.scheduled-courses.store');
    Route::put('/cursos-aperturados/{scheduledCourse}', [ScheduledCourseController::class, 'update'])->whereNumber('scheduledCourse')->name('admin.scheduled-courses.update');
    Route::delete('/cursos-aperturados/{scheduledCourse}', [ScheduledCourseController::class, 'destroy'])->whereNumber('scheduledCourse')->name('admin.scheduled-courses.destroy');
    Route::post('/matriculas', [ScheduledCourseController::class, 'storeEnrollment'])->name('admin.enrollments.store');
    Route::put('/matriculas/{enrollment}/status', [ScheduledCourseController::class, 'updateEnrollmentStatus'])->whereNumber('enrollment')->name('admin.enrollments.status');
    Route::delete('/matriculas/{enrollment}', [ScheduledCourseController::class, 'destroyEnrollment'])->whereNumber('enrollment')->name('admin.enrollments.destroy');

    // Oferta Académica, Carreras, Módulos y Talleres
    Route::get('/oferta-academica', [AcademicOfferController::class, 'index'])->name('admin.oferta-academica');
    Route::get('/carreras/modulos-asignables', [CareerController::class, 'assignableModules'])->name('admin.careers.assignable-modules');
    Route::post('/carreras', [CareerController::class, 'store'])->name('admin.careers.store');
    Route::put('/carreras/{career}', [CareerController::class, 'update'])->whereNumber('career')->name('admin.careers.update');
    Route::delete('/carreras/{career}', [CareerController::class, 'destroy'])->whereNumber('career')->name('admin.careers.destroy');
    Route::get('/modulos/cursos-asignables', [ModuleController::class, 'assignableCourses'])->name('admin.modules.assignable-courses');
    Route::post('/modulos', [ModuleController::class, 'store'])->name('admin.modules.store');
    Route::put('/modulos/{module}', [ModuleController::class, 'update'])->whereNumber('module')->name('admin.modules.update');
    Route::delete('/modulos/{module}', [ModuleController::class, 'destroy'])->whereNumber('module')->name('admin.modules.destroy');
    Route::post('/talleres', [WorkshopController::class, 'store'])->name('admin.workshops.store');
    Route::put('/talleres/{course}', [WorkshopController::class, 'update'])->whereNumber('course')->name('admin.workshops.update');
    Route::delete('/talleres/{course}', [WorkshopController::class, 'destroy'])->whereNumber('course')->name('admin.workshops.destroy');

    // Sedes y Aulas
    Route::get('/sedes', [BranchController::class, 'index'])->name('admin.sedes.index');
    Route::get('/sedes/{branch}', [BranchController::class, 'show'])->whereNumber('branch')->name('admin.sedes.show');
    Route::post('/sedes', [BranchController::class, 'store'])->name('admin.sedes.store');
    Route::put('/sedes/{branch}', [BranchController::class, 'update'])->whereNumber('branch')->name('admin.sedes.update');
    Route::delete('/sedes/{branch}', [BranchController::class, 'destroy'])->whereNumber('branch')->name('admin.sedes.destroy');
    Route::patch('/sedes/{branch}/reactivar', [BranchController::class, 'restore'])->withTrashed()->whereNumber('branch')->name('admin.sedes.restore');
    Route::get('/aulas/{classroom}/horarios', [ClassroomController::class, 'schedules'])->whereNumber('classroom')->name('admin.classrooms.schedules');
    Route::post('/aulas', [ClassroomController::class, 'store'])->name('admin.classrooms.store');
    Route::put('/aulas/{classroom}', [ClassroomController::class, 'update'])->whereNumber('classroom')->name('admin.classrooms.update');
    Route::delete('/aulas/{classroom}', [ClassroomController::class, 'destroy'])->whereNumber('classroom')->name('admin.classrooms.destroy');

    Route::get('/asistencias', [AttendanceController::class, 'page'])->name('admin.asistencias');
});

// API JSON del Panel Administrativo (Autenticación por sesión web)
Route::middleware(['auth'])->prefix('api/admin/asistencias')->name('api.admin.attendances.')->group(function (): void {
    Route::get('/sesiones', [AttendanceController::class, 'sessions'])->name('sessions');
    Route::get('/sesiones/{scheduledCourse}', [AttendanceController::class, 'roster'])->whereNumber('scheduledCourse')->name('roster');
    Route::get('/buscar-dni', [AttendanceController::class, 'searchByDni'])
        ->middleware('throttle:60,1')
        ->name('search-student');
    Route::post('/', [AttendanceController::class, 'store'])->name('store');
    Route::post('/nomina', [AttendanceController::class, 'storeRoster'])->name('bulk');
    Route::put('/{attendance}', [AttendanceController::class, 'update'])->whereNumber('attendance')->name('update');
});
