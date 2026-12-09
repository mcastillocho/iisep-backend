<?php

declare(strict_types=1);

use App\Http\Controllers\Api\Admin\AcademicOfferContextController;
use App\Http\Controllers\Api\Admin\AttendanceController;
use App\Http\Controllers\Api\Admin\BranchController;
use App\Http\Controllers\Api\Admin\CareerController;
use App\Http\Controllers\Api\Admin\ClassroomController;
use App\Http\Controllers\Api\Admin\EnrollmentContextController;
use App\Http\Controllers\Api\Admin\EnrollmentController;
use App\Http\Controllers\Api\Admin\ModuleController;
use App\Http\Controllers\Api\Admin\ScheduledCourseController;
use App\Http\Controllers\Api\Admin\StaffController;
use App\Http\Controllers\Api\Admin\StudentCareerController;
use App\Http\Controllers\Api\Admin\StudentController;
use App\Http\Controllers\Api\Admin\TeacherController;
use App\Http\Controllers\Api\Admin\WorkshopController;
use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\AvailableCourseController;
use App\Http\Controllers\Api\Guardian\PortalController as GuardianPortalController;
use App\Http\Controllers\Api\ProfileController;
use App\Http\Controllers\Api\PublicCatalogController;
use App\Http\Controllers\Api\Student\PortalController as StudentPortalController;
use App\Http\Controllers\Api\SummaryKpiController;
use App\Http\Controllers\Api\Teacher\AttendanceController as TeacherAttendanceController;
use App\Http\Controllers\Api\Teacher\CourseController as TeacherCourseController;
use Illuminate\Support\Facades\Route;

// Catálogo público de oferta académica para la landing (solo lectura, sin datos personales)
Route::get('/catalogo', PublicCatalogController::class)
    ->middleware('throttle:60,1')
    ->name('api.catalog');

// Autenticación API JSON (Sanctum híbrido: sesión cookie SPA o token Bearer con `device_name`)
Route::prefix('auth')->name('api.auth.')->group(function (): void {
    Route::post('/login', [AuthController::class, 'login'])
        ->middleware('throttle:20,1')
        ->name('login');
    Route::post('/logout', [AuthController::class, 'logout'])
        ->middleware('auth:sanctum')
        ->name('logout');
});

// Perfil y seguridad de cuenta (cualquier usuario autenticado: Staff, Docente, Estudiante o Apoderado)
Route::middleware(['auth:sanctum'])->prefix('perfil')->name('api.profile.')->group(function (): void {
    Route::get('/', [ProfileController::class, 'show'])->name('show');
    Route::put('/', [ProfileController::class, 'update'])->name('update');
    Route::put('/password', [ProfileController::class, 'updatePassword'])
        ->middleware('throttle:10,1')
        ->name('password');
});

// Oferta de cursos aperturados disponibles para preinscripción (cualquier usuario autenticado)
Route::get('/cursos-disponibles', AvailableCourseController::class)
    ->middleware(['auth:sanctum'])
    ->name('api.available-courses');

// API REST JSON del Panel Administrativo (Sanctum híbrido: cookie SPA o Bearer token)
Route::middleware(['auth:sanctum'])->prefix('admin')->name('api.admin.')->group(function (): void {
    Route::get('/kpi', SummaryKpiController::class)->name('kpi');
    Route::get('/oferta-academica/contexto', AcademicOfferContextController::class)->name('academic-offer.context');

    Route::prefix('sedes')->name('branches.')->group(function (): void {
        Route::get('/', [BranchController::class, 'index'])->name('index');
        Route::get('/{branch}', [BranchController::class, 'show'])->whereNumber('branch')->name('show');
        Route::post('/', [BranchController::class, 'store'])->name('store');
        Route::put('/{branch}', [BranchController::class, 'update'])->whereNumber('branch')->name('update');
        Route::delete('/{branch}', [BranchController::class, 'destroy'])->whereNumber('branch')->name('destroy');
        Route::patch('/{branch}/reactivar', [BranchController::class, 'restore'])->withTrashed()->whereNumber('branch')->name('restore');
    });

    Route::prefix('aulas')->name('classrooms.')->group(function (): void {
        Route::get('/', [ClassroomController::class, 'index'])->name('index');
        Route::get('/{classroom}', [ClassroomController::class, 'show'])->whereNumber('classroom')->name('show');
        Route::get('/{classroom}/horarios', [ClassroomController::class, 'schedules'])->whereNumber('classroom')->name('schedules');
        Route::post('/', [ClassroomController::class, 'store'])->name('store');
        Route::put('/{classroom}', [ClassroomController::class, 'update'])->whereNumber('classroom')->name('update');
        Route::delete('/{classroom}', [ClassroomController::class, 'destroy'])->whereNumber('classroom')->name('destroy');
    });

    Route::prefix('carreras')->name('careers.')->group(function (): void {
        Route::get('/', [CareerController::class, 'index'])->name('index');
        Route::get('/modulos-asignables', [CareerController::class, 'assignableModules'])->name('assignable-modules');
        Route::get('/{career}', [CareerController::class, 'show'])->whereNumber('career')->name('show');
        Route::post('/', [CareerController::class, 'store'])->name('store');
        Route::put('/{career}', [CareerController::class, 'update'])->whereNumber('career')->name('update');
        Route::delete('/{career}', [CareerController::class, 'destroy'])->whereNumber('career')->name('destroy');
    });

    Route::prefix('modulos')->name('modules.')->group(function (): void {
        Route::get('/', [ModuleController::class, 'index'])->name('index');
        Route::get('/cursos-asignables', [ModuleController::class, 'assignableCourses'])->name('assignable-courses');
        Route::get('/{module}', [ModuleController::class, 'show'])->whereNumber('module')->name('show');
        Route::post('/', [ModuleController::class, 'store'])->name('store');
        Route::put('/{module}', [ModuleController::class, 'update'])->whereNumber('module')->name('update');
        Route::delete('/{module}', [ModuleController::class, 'destroy'])->whereNumber('module')->name('destroy');
    });

    Route::prefix('talleres')->name('workshops.')->group(function (): void {
        Route::get('/', [WorkshopController::class, 'index'])->name('index');
        Route::get('/{course}', [WorkshopController::class, 'show'])->whereNumber('course')->name('show');
        Route::post('/', [WorkshopController::class, 'store'])->name('store');
        Route::put('/{course}', [WorkshopController::class, 'update'])->whereNumber('course')->name('update');
        Route::delete('/{course}', [WorkshopController::class, 'destroy'])->whereNumber('course')->name('destroy');
    });

    Route::prefix('cursos-aperturados')->name('scheduled-courses.')->group(function (): void {
        Route::get('/', [ScheduledCourseController::class, 'index'])->name('index');
        Route::get('/{scheduledCourse}', [ScheduledCourseController::class, 'show'])->whereNumber('scheduledCourse')->name('show');
        Route::post('/', [ScheduledCourseController::class, 'store'])->name('store');
        Route::put('/{scheduledCourse}', [ScheduledCourseController::class, 'update'])->whereNumber('scheduledCourse')->name('update');
        Route::delete('/{scheduledCourse}', [ScheduledCourseController::class, 'destroy'])->whereNumber('scheduledCourse')->name('destroy');
    });

    Route::prefix('matriculas')->name('enrollments.')->group(function (): void {
        Route::get('/contexto', EnrollmentContextController::class)->name('context');
        Route::get('/', [EnrollmentController::class, 'index'])->name('index');
        Route::get('/{enrollment}', [EnrollmentController::class, 'show'])->whereNumber('enrollment')->name('show');
        Route::post('/', [EnrollmentController::class, 'store'])->name('store');
        Route::put('/{enrollment}/status', [EnrollmentController::class, 'updateStatus'])->whereNumber('enrollment')->name('status');
        Route::delete('/{enrollment}', [EnrollmentController::class, 'destroy'])->whereNumber('enrollment')->name('destroy');
    });

    Route::prefix('alumnos')->name('students.')->group(function (): void {
        Route::get('/', [StudentController::class, 'index'])->name('index');
        Route::get('/buscar-dni', [StudentController::class, 'searchByDni'])
            ->middleware('throttle:60,1')
            ->name('search');
        Route::get('/{student}', [StudentController::class, 'show'])->whereNumber('student')->name('show');
        Route::post('/', [StudentController::class, 'store'])->name('store');
        Route::put('/{student}', [StudentController::class, 'update'])->whereNumber('student')->name('update');
        Route::delete('/{student}', [StudentController::class, 'destroy'])->whereNumber('student')->name('destroy');
    });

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

// API REST JSON del Portal Docente (solo usuarios con perfil Teacher activo; anti-IDOR por teacher_id)
Route::middleware(['auth:sanctum'])->prefix('docente')->name('api.teacher.')->group(function (): void {
    Route::prefix('cursos')->name('courses.')->group(function (): void {
        Route::get('/', [TeacherCourseController::class, 'index'])->name('index');
        Route::get('/{scheduledCourse}', [TeacherCourseController::class, 'show'])->whereNumber('scheduledCourse')->name('show');
    });

    Route::prefix('asistencias')->name('attendances.')->group(function (): void {
        Route::get('/sesiones', [TeacherAttendanceController::class, 'sessions'])->name('sessions');
        Route::get('/sesiones/{scheduledCourse}', [TeacherAttendanceController::class, 'roster'])->whereNumber('scheduledCourse')->name('roster');
        Route::get('/buscar-dni', [TeacherAttendanceController::class, 'searchByDni'])
            ->middleware('throttle:60,1')
            ->name('search-student');
        Route::post('/', [TeacherAttendanceController::class, 'store'])->name('store');
        Route::post('/nomina', [TeacherAttendanceController::class, 'storeRoster'])->name('bulk');
        Route::put('/{attendance}', [TeacherAttendanceController::class, 'update'])->whereNumber('attendance')->name('update');
    });
});

// API REST JSON del Portal Estudiante (usuarios con perfil Student activo)
Route::middleware(['auth:sanctum'])->prefix('estudiante')->name('api.student.')->group(function (): void {
    Route::get('/cursos', [StudentPortalController::class, 'courses'])->name('courses.index');
    Route::get('/cursos/{enrollment}', [StudentPortalController::class, 'showCourse'])->whereNumber('enrollment')->name('courses.show');
    Route::get('/asistencias', [StudentPortalController::class, 'attendances'])->name('attendances.index');
    Route::post('/matriculas', [StudentPortalController::class, 'storeEnrollment'])->name('enrollments.store');
    Route::put('/matriculas/{enrollment}', [StudentPortalController::class, 'updateEnrollment'])->whereNumber('enrollment')->name('enrollments.update');
    Route::delete('/matriculas/{enrollment}', [StudentPortalController::class, 'cancelEnrollment'])->whereNumber('enrollment')->name('enrollments.cancel');
});

// API REST JSON del Portal Apoderado (usuarios con estudiantes o matrículas representadas)
Route::middleware(['auth:sanctum'])->prefix('apoderado')->name('api.guardian.')->group(function (): void {
    Route::get('/estudiantes', [GuardianPortalController::class, 'students'])->name('students.index');
    Route::get('/estudiantes/{student}', [GuardianPortalController::class, 'showStudent'])->whereNumber('student')->name('students.show');
    Route::get('/estudiantes/{student}/asistencias', [GuardianPortalController::class, 'studentAttendances'])->whereNumber('student')->name('students.attendances');
    Route::post('/estudiantes/{student}/matriculas', [GuardianPortalController::class, 'storeEnrollment'])->whereNumber('student')->name('enrollments.store');
    Route::put('/matriculas/{enrollment}', [GuardianPortalController::class, 'updateEnrollment'])->whereNumber('enrollment')->name('enrollments.update');
    Route::delete('/matriculas/{enrollment}', [GuardianPortalController::class, 'cancelEnrollment'])->whereNumber('enrollment')->name('enrollments.cancel');
});
