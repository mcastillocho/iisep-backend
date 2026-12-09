<?php

declare(strict_types=1);

namespace Tests\Feature\Portal;

use App\Enums\AttendanceStatus;
use App\Enums\DayOfWeek;
use App\Enums\DocumentType;
use App\Enums\EnrollmentStatus;
use App\Models\Attendance;
use App\Models\Branch;
use App\Models\Classroom;
use App\Models\Course;
use App\Models\CourseSchedule;
use App\Models\Enrollment;
use App\Models\ScheduledCourse;
use App\Models\Student;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;

uses(RefreshDatabase::class);

function makeGuardianUser(string $firstName, string $document): User
{
    return User::create([
        'first_name' => $firstName,
        'paternal_surname' => 'Apoderado',
        'maternal_surname' => 'Test',
        'document' => $document,
        'document_type' => DocumentType::DNI,
        'email' => "apod_{$document}@iisep.edu.pe",
        'username' => 'apod_p_'.$document,
        'password' => bcrypt('password'),
    ]);
}

function makeWardStudent(string $firstName, string $document, ?int $guardianId): Student
{
    $user = User::create([
        'first_name' => $firstName,
        'paternal_surname' => 'Hijo',
        'maternal_surname' => 'Test',
        'document' => $document,
        'document_type' => DocumentType::DNI,
        'username' => 'ward_p_'.$document,
        'password' => bcrypt('password'),
    ]);

    return Student::create([
        'user_id' => $user->id,
        'guardian_id' => $guardianId,
    ]);
}

test('guardian portal enforces authentication and active guardian links', function () {
    $nonGuardian = makeGuardianUser('SinHijos', '60001111');

    $this->getJson('/api/apoderado/estudiantes')->assertUnauthorized();
    $this->actingAs($nonGuardian)->getJson('/api/apoderado/estudiantes')->assertForbidden();
});

test('dual-role student and guardian can manage ward enrollments and view attendances while keeping own student courses separate', function () {
    Carbon::setTestNow(Carbon::create(2026, 11, 26, 10, 0, 0, 'America/Lima'));

    try {
        $branch = Branch::create(['name' => 'Sede Comas', 'code' => 'COM', 'is_active' => true]);
        $room = Classroom::create(['branch_id' => $branch->id, 'name' => 'Aula 201', 'capacity' => 10]);

        $course1 = Course::create(['module_id' => null, 'name' => 'Inglés Junior', 'duration_in_weeks' => 4, 'is_workshop' => true]);
        $course2 = Course::create(['module_id' => null, 'name' => 'Oratoria Juvenil', 'duration_in_weeks' => 4, 'is_workshop' => true]);
        $courseAdult = Course::create(['module_id' => null, 'name' => 'Excel Corporativo', 'duration_in_weeks' => 4, 'is_workshop' => true]);

        $sc1 = ScheduledCourse::create([
            'branch_id' => $branch->id,
            'course_id' => $course1->id,
            'teacher_id' => null,
            'start_date' => '2026-11-20',
            'end_date' => '2026-12-20',
        ]);
        CourseSchedule::create([
            'scheduled_course_id' => $sc1->id,
            'classroom_id' => $room->id,
            'day_of_week' => DayOfWeek::LUNES,
            'start_time' => '15:00:00',
            'end_time' => '17:00:00',
        ]);

        $sc2 = ScheduledCourse::create([
            'branch_id' => $branch->id,
            'course_id' => $course2->id,
            'teacher_id' => null,
            'start_date' => '2026-12-01',
            'end_date' => '2026-12-30',
        ]);
        CourseSchedule::create([
            'scheduled_course_id' => $sc2->id,
            'classroom_id' => $room->id,
            'day_of_week' => DayOfWeek::MIERCOLES,
            'start_time' => '15:00:00',
            'end_time' => '17:00:00',
        ]);

        $scAdult = ScheduledCourse::create([
            'branch_id' => $branch->id,
            'course_id' => $courseAdult->id,
            'teacher_id' => null,
            'start_date' => '2026-11-20',
            'end_date' => '2026-12-20',
        ]);

        // Usuario que es A LA VEZ Estudiante independiente Y Apoderado de su hermana menor
        $dualUser = makeGuardianUser('Andrea', '61001111');
        $dualStudent = Student::create(['user_id' => $dualUser->id, 'guardian_id' => null]);
        $ward = makeWardStudent('Lucía', '76001111', $dualUser->id);

        // Otro apoderado y su propio hijo (para probar anti-IDOR)
        $otherGuardian = makeGuardianUser('Pedro', '61002222');
        $otherWard = makeWardStudent('Tomás', '76002222', $otherGuardian->id);

        // Matrícula propia de Andrea como estudiante
        Enrollment::create([
            'scheduled_course_id' => $scAdult->id,
            'student_id' => $dualStudent->id,
            'enrollment_date' => '2026-11-20',
            'status' => EnrollmentStatus::ACTIVO,
        ]);

        // 1. GET /api/perfil devuelve roles ['student', 'guardian']
        $this->actingAs($dualUser)
            ->getJson('/api/perfil')
            ->assertOk()
            ->assertJsonPath('data.roles', ['student', 'guardian'])
            ->assertJsonPath('data.student.can_self_enroll', true)
            ->assertJsonPath('data.guardian.represented_students_count', 1);

        // 2. Portal Estudiante de Andrea solo ve su propio curso
        $this->actingAs($dualUser)
            ->getJson('/api/estudiante/cursos')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.course_name', 'Excel Corporativo');

        // 3. Portal Apoderado de Andrea solo lista a su representada Lucía
        $this->actingAs($dualUser)
            ->getJson('/api/apoderado/estudiantes')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.student_id', $ward->id)
            ->assertJsonPath('data.0.can_enroll', true);

        // 4. Apoderado preinscribe a Lucía en sc1 -> status = preinscrito, guardian_id = dualUser.id
        $created = $this->actingAs($dualUser)
            ->postJson("/api/apoderado/estudiantes/{$ward->id}/matriculas", [
                'scheduled_course_id' => $sc1->id,
                'notes' => 'Autorizado por hermana mayor',
            ])
            ->assertCreated()
            ->assertJsonPath('data.status', 'preinscrito')
            ->assertJsonPath('data.guardian_id', $dualUser->id)
            ->assertJsonPath('data.can_modify', true)
            ->assertJsonPath('data.notes', 'Autorizado por hermana mayor');

        $wardEnrollmentId = (int) $created->json('data.id');

        // 5. Apoderado modifica preinscripción de Lucía (cambia a sc2 y actualiza notas)
        $this->actingAs($dualUser)
            ->putJson("/api/apoderado/matriculas/{$wardEnrollmentId}", [
                'scheduled_course_id' => $sc2->id,
                'notes' => 'Cambio a Oratoria',
            ])
            ->assertOk()
            ->assertJsonPath('data.scheduled_course_id', $sc2->id)
            ->assertJsonPath('data.course_name', 'Oratoria Juvenil')
            ->assertJsonPath('data.notes', 'Cambio a Oratoria');

        // 6. Detalle del representado y sus asistencias
        Attendance::create([
            'scheduled_course_id' => $sc2->id,
            'student_id' => $ward->id,
            'date' => '2026-11-25',
            'status' => AttendanceStatus::TARDANZA,
            'registered_at' => Carbon::create(2026, 11, 25, 15, 20, 0, 'America/Lima'),
            'registered_by' => $dualUser->id,
        ]);

        $this->actingAs($dualUser)
            ->getJson("/api/apoderado/estudiantes/{$ward->id}")
            ->assertOk()
            ->assertJsonPath('data.student_id', $ward->id)
            ->assertJsonCount(1, 'data.enrollments')
            ->assertJsonPath('data.enrollments.0.attendance_summary.tardanza', 1);

        $this->actingAs($dualUser)
            ->getJson("/api/apoderado/estudiantes/{$ward->id}/asistencias")
            ->assertOk()
            ->assertJsonPath('student_id', $ward->id)
            ->assertJsonPath('summary.total', 1)
            ->assertJsonPath('summary.tardanza', 1)
            ->assertJsonCount(1, 'data');

        // Si ya tiene asistencias, no se puede anular ni cambiar de curso -> 422
        $this->actingAs($dualUser)
            ->deleteJson("/api/apoderado/matriculas/{$wardEnrollmentId}")
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['enrollment']);

        // 7. Nueva preinscripción sin asistencias sí puede anularse -> status = anulado
        $secondPre = $this->actingAs($dualUser)
            ->postJson("/api/apoderado/estudiantes/{$ward->id}/matriculas", [
                'scheduled_course_id' => $sc1->id,
            ])
            ->assertCreated();
        $secondPreId = (int) $secondPre->json('data.id');

        $this->actingAs($dualUser)
            ->deleteJson("/api/apoderado/matriculas/{$secondPreId}", ['notes' => 'Cancelada por horario'])
            ->assertOk()
            ->assertJsonPath('data.status', 'anulado')
            ->assertJsonPath('data.notes', 'Cancelada por horario');

        // 8. Anti-IDOR: Andrea no puede ver ni gestionar al representado de Pedro (403 antes que 422)
        $this->actingAs($dualUser)->getJson("/api/apoderado/estudiantes/{$otherWard->id}")->assertForbidden();
        $this->actingAs($dualUser)->getJson("/api/apoderado/estudiantes/{$otherWard->id}/asistencias")->assertForbidden();
        $this->actingAs($dualUser)->postJson("/api/apoderado/estudiantes/{$otherWard->id}/matriculas", [])->assertForbidden();

        // Pedro no puede modificar ni anular la matrícula del representado de Andrea
        $this->actingAs($otherGuardian)->putJson("/api/apoderado/matriculas/{$wardEnrollmentId}", [])->assertForbidden();
        $this->actingAs($otherGuardian)->deleteJson("/api/apoderado/matriculas/{$wardEnrollmentId}")->assertForbidden();
    } finally {
        Carbon::setTestNow();
    }
});

test('historical enrollment guardian can view only signed enrollments and cannot create new enrollments', function () {
    Carbon::setTestNow(Carbon::create(2026, 11, 26, 10, 0, 0, 'America/Lima'));

    try {
        $branch = Branch::create(['name' => 'Sede Norte', 'code' => 'NOR', 'is_active' => true]);
        $course1 = Course::create(['module_id' => null, 'name' => 'Curso Histórico', 'duration_in_weeks' => 4, 'is_workshop' => true]);
        $course2 = Course::create(['module_id' => null, 'name' => 'Curso Independiente', 'duration_in_weeks' => 4, 'is_workshop' => true]);

        $sc1 = ScheduledCourse::create([
            'branch_id' => $branch->id,
            'course_id' => $course1->id,
            'teacher_id' => null,
            'start_date' => '2026-11-01',
            'end_date' => '2026-12-15',
        ]);
        $sc2 = ScheduledCourse::create([
            'branch_id' => $branch->id,
            'course_id' => $course2->id,
            'teacher_id' => null,
            'start_date' => '2026-11-10',
            'end_date' => '2026-12-20',
        ]);

        $historicalGuardian = makeGuardianUser('TioHistorico', '62001111');
        // El alumno ya no tiene guardian_id en su perfil, pero tiene 1 matrícula previa firmada por TioHistorico y otra propia
        $student = makeWardStudent('Emancipado', '77001111', null);

        Enrollment::create([
            'scheduled_course_id' => $sc1->id,
            'student_id' => $student->id,
            'guardian_id' => $historicalGuardian->id,
            'enrollment_date' => '2026-11-01',
            'status' => EnrollmentStatus::ACTIVO,
        ]);
        Enrollment::create([
            'scheduled_course_id' => $sc2->id,
            'student_id' => $student->id,
            'guardian_id' => null,
            'enrollment_date' => '2026-11-10',
            'status' => EnrollmentStatus::ACTIVO,
        ]);

        // Ve al estudiante con can_enroll = false y únicamente la matrícula firmada por él
        $this->actingAs($historicalGuardian)
            ->getJson("/api/apoderado/estudiantes/{$student->id}")
            ->assertOk()
            ->assertJsonPath('data.can_enroll', false)
            ->assertJsonCount(1, 'data.enrollments')
            ->assertJsonPath('data.enrollments.0.course_name', 'Curso Histórico');

        // No puede matricular en nuevos cursos -> 403
        $this->actingAs($historicalGuardian)
            ->postJson("/api/apoderado/estudiantes/{$student->id}/matriculas", [
                'scheduled_course_id' => $sc2->id,
            ])
            ->assertForbidden();
    } finally {
        Carbon::setTestNow();
    }
});
