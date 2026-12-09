<?php

declare(strict_types=1);

namespace Tests\Feature\Portal;

use App\Enums\AttendanceStatus;
use App\Enums\DayOfWeek;
use App\Enums\DocumentType;
use App\Enums\EnrollmentStatus;
use App\Enums\StudentCareerStatus;
use App\Models\Attendance;
use App\Models\Branch;
use App\Models\Career;
use App\Models\Classroom;
use App\Models\Course;
use App\Models\CourseSchedule;
use App\Models\Enrollment;
use App\Models\Module;
use App\Models\ScheduledCourse;
use App\Models\Student;
use App\Models\StudentCareer;
use App\Models\Teacher;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;

uses(RefreshDatabase::class);

function makeStudentPortalUser(string $firstName, string $surname, string $document, ?int $guardianId = null): Student
{
    $user = User::create([
        'first_name' => $firstName,
        'paternal_surname' => $surname,
        'maternal_surname' => 'Portal',
        'document' => $document,
        'document_type' => DocumentType::DNI,
        'email' => "stu_{$document}@iisep.edu.pe",
        'username' => 'stu_p_'.$document,
        'password' => bcrypt('password'),
    ]);

    return Student::create([
        'user_id' => $user->id,
        'guardian_id' => $guardianId,
    ]);
}

function makePlainPortalUser(string $firstName, string $document): User
{
    return User::create([
        'first_name' => $firstName,
        'paternal_surname' => 'Usuario',
        'maternal_surname' => 'Test',
        'document' => $document,
        'document_type' => DocumentType::DNI,
        'username' => 'usr_p_'.$document,
        'password' => bcrypt('password'),
    ]);
}

test('student portal and available courses enforce auth and active student profile', function () {
    $plainUser = makePlainPortalUser('SinPerfil', '50001111');

    // Invitados -> 401
    $this->getJson('/api/cursos-disponibles')->assertUnauthorized();
    $this->getJson('/api/estudiante/cursos')->assertUnauthorized();
    $this->postJson('/api/estudiante/matriculas', [])->assertUnauthorized();

    // Usuario autenticado sin perfil Student puede consultar cursos disponibles, pero no /api/estudiante/*
    $this->actingAs($plainUser)->getJson('/api/cursos-disponibles')->assertOk();
    $this->actingAs($plainUser)->getJson('/api/estudiante/cursos')->assertForbidden();
    $this->actingAs($plainUser)->getJson('/api/estudiante/asistencias')->assertForbidden();
    $this->actingAs($plainUser)->postJson('/api/estudiante/matriculas', [])->assertForbidden();
});

test('independent student can browse available courses, self-preenroll, switch course while preinscrito, cancel, and read attendances', function () {
    Carbon::setTestNow(Carbon::create(2026, 11, 26, 10, 0, 0, 'America/Lima'));

    try {
        $branch = Branch::create(['name' => 'Sede Comas', 'code' => 'COM', 'is_active' => true]);
        $branchInactive = Branch::create(['name' => 'Sede Inactiva', 'code' => 'INA', 'is_active' => false]);

        $career = Career::create(['name' => 'Estética Integral', 'description' => 'Carrera']);
        $module = Module::create(['name' => 'Corte y Peinado']);
        $career->modules()->attach($module->id);
        $branch->careers()->attach($career->id);

        $course1 = Course::create(['module_id' => $module->id, 'name' => 'Corte Básico', 'duration_in_weeks' => 4, 'is_workshop' => false]);
        $course2 = Course::create(['module_id' => $module->id, 'name' => 'Colorimetría', 'duration_in_weeks' => 4, 'is_workshop' => false]);
        $workshop = Course::create(['module_id' => null, 'name' => 'Taller Barbería', 'duration_in_weeks' => 2, 'is_workshop' => true]);

        $roomOpen = Classroom::create(['branch_id' => $branch->id, 'name' => 'Taller 1', 'capacity' => 2]);
        $roomFull = Classroom::create(['branch_id' => $branch->id, 'name' => 'Taller Full', 'capacity' => 1]);
        $roomInactive = Classroom::create(['branch_id' => $branchInactive->id, 'name' => 'Taller Old', 'capacity' => 10]);

        $teacherUser = makePlainPortalUser('Profe', '51001111');
        $teacher = Teacher::create(['user_id' => $teacherUser->id, 'specialty' => 'Estética']);

        // Curso 1: vigente con cupo (capacidad 2)
        $scOpen1 = ScheduledCourse::create([
            'branch_id' => $branch->id,
            'course_id' => $course1->id,
            'teacher_id' => $teacher->id,
            'start_date' => '2026-11-20',
            'end_date' => '2026-12-20',
        ]);
        CourseSchedule::create([
            'scheduled_course_id' => $scOpen1->id,
            'classroom_id' => $roomOpen->id,
            'day_of_week' => DayOfWeek::LUNES,
            'start_time' => '09:00:00',
            'end_time' => '12:00:00',
        ]);

        // Curso 2: próximo con cupo (capacidad 2)
        $scOpen2 = ScheduledCourse::create([
            'branch_id' => $branch->id,
            'course_id' => $course2->id,
            'teacher_id' => $teacher->id,
            'start_date' => '2026-12-01',
            'end_date' => '2026-12-30',
        ]);
        CourseSchedule::create([
            'scheduled_course_id' => $scOpen2->id,
            'classroom_id' => $roomOpen->id,
            'day_of_week' => DayOfWeek::MARTES,
            'start_time' => '14:00:00',
            'end_time' => '17:00:00',
        ]);

        // Curso 3: lleno (capacidad 1, ya ocupado)
        $scFull = ScheduledCourse::create([
            'branch_id' => $branch->id,
            'course_id' => $workshop->id,
            'teacher_id' => $teacher->id,
            'start_date' => '2026-11-25',
            'end_date' => '2026-12-10',
        ]);
        CourseSchedule::create([
            'scheduled_course_id' => $scFull->id,
            'classroom_id' => $roomFull->id,
            'day_of_week' => DayOfWeek::MIERCOLES,
            'start_time' => '10:00:00',
            'end_time' => '12:00:00',
        ]);

        // Curso finalizado y curso de sede inactiva: no deben aparecer ni permitir matrícula
        $scEnded = ScheduledCourse::create([
            'branch_id' => $branch->id,
            'course_id' => $course1->id,
            'teacher_id' => $teacher->id,
            'start_date' => '2026-09-01',
            'end_date' => '2026-10-01',
        ]);
        ScheduledCourse::create([
            'branch_id' => $branchInactive->id,
            'course_id' => $course1->id,
            'teacher_id' => $teacher->id,
            'start_date' => '2026-11-20',
            'end_date' => '2026-12-20',
        ]);

        $student = makeStudentPortalUser('Camila', 'Díaz', '74001111', null);
        $otherStudent = makeStudentPortalUser('Mateo', 'Vargas', '74002222', null);

        $studentCareer = StudentCareer::create([
            'student_id' => $student->id,
            'career_id' => $career->id,
            'branch_id' => $branch->id,
            'admission_date' => '2026-11-01',
            'status' => StudentCareerStatus::ACTIVO,
        ]);

        // Ocupar única vacante de scFull
        $otherEnrollment = Enrollment::create([
            'scheduled_course_id' => $scFull->id,
            'student_id' => $otherStudent->id,
            'enrollment_date' => '2026-11-25',
            'status' => EnrollmentStatus::ACTIVO,
        ]);

        // Perfil confirma can_self_enroll = true
        $this->actingAs($student->user)
            ->getJson('/api/perfil')
            ->assertOk()
            ->assertJsonPath('data.student.can_self_enroll', true)
            ->assertJsonPath('data.guardian', null);

        // 1. Cursos disponibles: 3 aperturas abiertas (2 con vacantes + 1 llena)
        $this->actingAs($student->user)
            ->getJson('/api/cursos-disponibles')
            ->assertOk()
            ->assertJsonCount(3, 'data');

        $this->actingAs($student->user)
            ->getJson('/api/cursos-disponibles?only_with_seats=1')
            ->assertOk()
            ->assertJsonCount(2, 'data');

        // 2. Bloqueos de preinscripción (aforo lleno y curso finalizado)
        $this->actingAs($student->user)
            ->postJson('/api/estudiante/matriculas', ['scheduled_course_id' => $scFull->id])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['scheduled_course_id']);

        $this->actingAs($student->user)
            ->postJson('/api/estudiante/matriculas', ['scheduled_course_id' => $scEnded->id])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['scheduled_course_id']);

        // 3. Automatrícula -> preinscrito + vínculo automático a student_career_id
        $created = $this->actingAs($student->user)
            ->postJson('/api/estudiante/matriculas', [
                'scheduled_course_id' => $scOpen1->id,
                'notes' => 'Prefiero turno mañana',
            ])
            ->assertCreated()
            ->assertJsonPath('data.status', 'preinscrito')
            ->assertJsonPath('data.can_modify', true)
            ->assertJsonPath('data.student_career_id', $studentCareer->id)
            ->assertJsonPath('data.notes', 'Prefiero turno mañana');

        $enrollmentId = (int) $created->json('data.id');

        // Duplicada -> 422
        $this->actingAs($student->user)
            ->postJson('/api/estudiante/matriculas', ['scheduled_course_id' => $scOpen1->id])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['scheduled_course_id']);

        // 4. Modificar preinscripción: cambiar de curso aperturado (scOpen1 -> scOpen2) y anotación
        $this->actingAs($student->user)
            ->putJson("/api/estudiante/matriculas/{$enrollmentId}", [
                'scheduled_course_id' => $scOpen2->id,
                'notes' => 'Cambiado a turno tarde',
            ])
            ->assertOk()
            ->assertJsonPath('data.scheduled_course_id', $scOpen2->id)
            ->assertJsonPath('data.course_name', 'Colorimetría')
            ->assertJsonPath('data.notes', 'Cambiado a turno tarde');

        // 5. Anular preinscripción -> status = anulado
        $this->actingAs($student->user)
            ->deleteJson("/api/estudiante/matriculas/{$enrollmentId}", [
                'notes' => 'Ya no podré asistir este mes',
            ])
            ->assertOk()
            ->assertJsonPath('data.status', 'anulado')
            ->assertJsonPath('data.can_modify', false);

        // Reactivar misma apertura -> 200 y vuelve a preinscrito
        $this->actingAs($student->user)
            ->postJson('/api/estudiante/matriculas', [
                'scheduled_course_id' => $scOpen2->id,
                'notes' => 'Reintento matrícula',
            ])
            ->assertOk()
            ->assertJsonPath('data.id', $enrollmentId)
            ->assertJsonPath('data.status', 'preinscrito');

        // 6. Cuando administración pasa la matrícula a ACTIVO, ya NO puede editar ni anular (422)
        Enrollment::query()->whereKey($enrollmentId)->update(['status' => EnrollmentStatus::ACTIVO->value]);

        $this->actingAs($student->user)
            ->putJson("/api/estudiante/matriculas/{$enrollmentId}", ['notes' => 'Intento editar activo'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['enrollment']);

        $this->actingAs($student->user)
            ->deleteJson("/api/estudiante/matriculas/{$enrollmentId}")
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['enrollment']);

        // 7. Asistencias y detalle de curso
        Attendance::create([
            'scheduled_course_id' => $scOpen2->id,
            'student_id' => $student->id,
            'date' => '2026-11-24',
            'status' => AttendanceStatus::PRESENTE,
            'registered_at' => Carbon::create(2026, 11, 24, 14, 5, 0, 'America/Lima'),
            'registered_by' => $teacherUser->id,
        ]);
        Attendance::create([
            'scheduled_course_id' => $scOpen2->id,
            'student_id' => $student->id,
            'date' => '2026-11-26',
            'status' => AttendanceStatus::FALTA,
            'registered_at' => null,
            'registered_by' => $teacherUser->id,
        ]);

        $this->actingAs($student->user)
            ->getJson('/api/estudiante/cursos')
            ->assertOk()
            ->assertJsonPath('can_self_enroll', true)
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.can_modify', false)
            ->assertJsonPath('data.0.attendance_summary.total', 2)
            ->assertJsonPath('data.0.attendance_summary.presente', 1)
            ->assertJsonPath('data.0.attendance_summary.falta', 1);

        $this->actingAs($student->user)
            ->getJson("/api/estudiante/cursos/{$enrollmentId}")
            ->assertOk()
            ->assertJsonPath('data.id', $enrollmentId)
            ->assertJsonCount(2, 'data.attendances');

        $this->actingAs($student->user)
            ->getJson('/api/estudiante/asistencias?status=presente')
            ->assertOk()
            ->assertJsonPath('summary.total', 1)
            ->assertJsonPath('summary.presente', 1)
            ->assertJsonCount(1, 'data');

        // Anti-IDOR: no puede ver matrícula de otro estudiante
        $this->actingAs($student->user)
            ->getJson("/api/estudiante/cursos/{$otherEnrollment->id}")
            ->assertForbidden();
    } finally {
        Carbon::setTestNow();
    }
});

test('student with assigned guardian can view courses and attendances but cannot self-enroll or modify enrollments', function () {
    Carbon::setTestNow(Carbon::create(2026, 11, 26, 10, 0, 0, 'America/Lima'));

    try {
        $branch = Branch::create(['name' => 'Sede Sur', 'code' => 'SUR', 'is_active' => true]);
        $course = Course::create(['module_id' => null, 'name' => 'Taller Robótica Kids', 'duration_in_weeks' => 4, 'is_workshop' => true]);
        $room = Classroom::create(['branch_id' => $branch->id, 'name' => 'Lab Kids', 'capacity' => 15]);
        $sc = ScheduledCourse::create([
            'branch_id' => $branch->id,
            'course_id' => $course->id,
            'teacher_id' => null,
            'start_date' => '2026-11-20',
            'end_date' => '2026-12-20',
        ]);
        CourseSchedule::create([
            'scheduled_course_id' => $sc->id,
            'classroom_id' => $room->id,
            'day_of_week' => DayOfWeek::SABADO,
            'start_time' => '09:00:00',
            'end_time' => '11:00:00',
        ]);

        $guardianUser = makePlainPortalUser('Apoderado', '52001111');
        $minorStudent = makeStudentPortalUser('Sofía', 'Menor', '75001111', $guardianUser->id);

        $enrollment = Enrollment::create([
            'scheduled_course_id' => $sc->id,
            'student_id' => $minorStudent->id,
            'guardian_id' => $guardianUser->id,
            'enrollment_date' => '2026-11-20',
            'status' => EnrollmentStatus::PREINSCRITO,
        ]);

        // Perfil informa can_self_enroll = false
        $this->actingAs($minorStudent->user)
            ->getJson('/api/perfil')
            ->assertOk()
            ->assertJsonPath('data.student.guardian_id', $guardianUser->id)
            ->assertJsonPath('data.student.can_self_enroll', false);

        // SÍ puede revisar sus cursos y asistencias
        $this->actingAs($minorStudent->user)
            ->getJson('/api/estudiante/cursos')
            ->assertOk()
            ->assertJsonPath('can_self_enroll', false)
            ->assertJsonPath('data.0.can_modify', false);

        $this->actingAs($minorStudent->user)
            ->getJson('/api/estudiante/asistencias')
            ->assertOk();

        // NO puede preinscribirse, modificar ni anular (403 antes que 422 incluso con payload vacío)
        $this->actingAs($minorStudent->user)
            ->postJson('/api/estudiante/matriculas', [])
            ->assertForbidden();

        $this->actingAs($minorStudent->user)
            ->putJson("/api/estudiante/matriculas/{$enrollment->id}", [])
            ->assertForbidden();

        $this->actingAs($minorStudent->user)
            ->deleteJson("/api/estudiante/matriculas/{$enrollment->id}")
            ->assertForbidden();

        // Estudiante actualmente SIN apoderado, pero con una matrícula histórica firmada por apoderado -> 403 al editar esa matrícula
        $adultStudent = makeStudentPortalUser('Jorge', 'Adulto', '75002222', null);
        $guardianSignedEnrollment = Enrollment::create([
            'scheduled_course_id' => $sc->id,
            'student_id' => $adultStudent->id,
            'guardian_id' => $guardianUser->id,
            'enrollment_date' => '2026-11-20',
            'status' => EnrollmentStatus::PREINSCRITO,
        ]);

        $this->actingAs($adultStudent->user)
            ->putJson("/api/estudiante/matriculas/{$guardianSignedEnrollment->id}", ['notes' => 'Intento'])
            ->assertForbidden();

        $this->actingAs($adultStudent->user)
            ->deleteJson("/api/estudiante/matriculas/{$guardianSignedEnrollment->id}")
            ->assertForbidden();
    } finally {
        Carbon::setTestNow();
    }
});
