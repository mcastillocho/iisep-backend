<?php

declare(strict_types=1);

namespace Tests\Feature\Teacher;

use App\Enums\AttendanceStatus;
use App\Enums\DayOfWeek;
use App\Enums\DocumentType;
use App\Enums\EnrollmentStatus;
use App\Models\Attendance;
use App\Models\Branch;
use App\Models\Career;
use App\Models\Classroom;
use App\Models\Course;
use App\Models\CourseSchedule;
use App\Models\Enrollment;
use App\Models\Module;
use App\Models\ScheduledCourse;
use App\Models\Staff;
use App\Models\Student;
use App\Models\Teacher;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;

uses(RefreshDatabase::class);

function makePortalTeacher(string $firstName, string $surname, string $document): Teacher
{
    $user = User::create([
        'first_name' => $firstName,
        'paternal_surname' => $surname,
        'maternal_surname' => 'Doc',
        'document' => $document,
        'document_type' => DocumentType::DNI,
        'username' => 'doc_portal_'.$document,
        'password' => bcrypt('password'),
    ]);

    return Teacher::create([
        'user_id' => $user->id,
        'specialty' => 'Especialidad Técnica',
    ]);
}

function makePortalStudent(string $firstName, string $surname, string $document): Student
{
    $user = User::create([
        'first_name' => $firstName,
        'paternal_surname' => $surname,
        'maternal_surname' => 'Est',
        'document' => $document,
        'document_type' => DocumentType::DNI,
        'email' => "est_{$document}@iisep.edu.pe",
        'phone' => '999888777',
        'username' => 'est_portal_'.$document,
        'password' => bcrypt('password'),
    ]);

    return Student::create(['user_id' => $user->id]);
}

function makePortalStaffOnly(string $username): User
{
    $user = User::create([
        'first_name' => 'Admin',
        'paternal_surname' => 'Solo',
        'maternal_surname' => 'Staff',
        'document' => (string) random_int(10000000, 99999999),
        'document_type' => DocumentType::DNI,
        'username' => $username,
        'password' => bcrypt('password'),
    ]);

    Staff::create([
        'user_id' => $user->id,
        'position' => 'admin',
        'branch_id' => null,
    ]);

    return $user;
}

test('teacher portal enforces authentication and active teacher profile before validation', function () {
    $staffOnly = makePortalStaffOnly('portal_staff_only');
    $student = makePortalStudent('Luis', 'Quispe', '71001122');
    $inactiveTeacher = makePortalTeacher('Inactivo', 'Docente', '42001122');
    $inactiveTeacherUser = $inactiveTeacher->user;
    $inactiveTeacher->delete();

    // Invitado -> 401 JSON
    $this->getJson('/api/docente/cursos')->assertUnauthorized();
    $this->getJson('/api/docente/asistencias/sesiones')->assertUnauthorized();
    $this->postJson('/api/docente/asistencias', [])->assertUnauthorized();

    // Staff sin perfil Teacher -> 403 incluso con payload vacío en POST/PUT
    $this->actingAs($staffOnly)->getJson('/api/docente/cursos')->assertForbidden();
    $this->actingAs($staffOnly)->getJson('/api/docente/asistencias/sesiones')->assertForbidden();
    $this->actingAs($staffOnly)->postJson('/api/docente/asistencias', [])->assertForbidden();
    $this->actingAs($staffOnly)->postJson('/api/docente/asistencias/nomina', [])->assertForbidden();

    // Estudiante sin perfil Teacher -> 403
    $this->actingAs($student->user)->getJson('/api/docente/cursos')->assertForbidden();
    $this->actingAs($student->user)->getJson('/api/docente/asistencias/buscar-dni?document=71001122')->assertForbidden();

    // Docente dado de baja lógica -> 403
    $this->actingAs($inactiveTeacherUser)->getJson('/api/docente/cursos')->assertForbidden();
});

test('teacher can list and filter only assigned courses and view course detail with attendance summaries', function () {
    // Jueves 2026-11-26 en Lima
    Carbon::setTestNow(Carbon::create(2026, 11, 26, 10, 0, 0, 'America/Lima'));

    try {
        $branchActive = Branch::create(['name' => 'Sede Comas', 'code' => 'COM', 'is_active' => true]);
        $branchInactive = Branch::create(['name' => 'Sede Cerrada', 'code' => 'CER', 'is_active' => false]);

        $teacherA = makePortalTeacher('Elena', 'Rojas', '43001111');
        // También le damos rol Staff para validar roles paralelos
        Staff::create(['user_id' => $teacherA->user_id, 'position' => 'coord', 'branch_id' => $branchActive->id]);

        $teacherB = makePortalTeacher('Mario', 'Salas', '43002222');

        $career = Career::create(['name' => 'Computación', 'description' => 'Carrera']);
        $module = Module::create(['name' => 'Ofimática']);
        $career->modules()->attach($module->id);

        $courseVigente = Course::create(['module_id' => $module->id, 'name' => 'Excel Avanzado', 'duration_in_weeks' => 4, 'is_workshop' => false]);
        $courseFuturo = Course::create(['module_id' => $module->id, 'name' => 'Power BI', 'duration_in_weeks' => 4, 'is_workshop' => false]);
        $coursePasado = Course::create(['module_id' => $module->id, 'name' => 'Word Básico', 'duration_in_weeks' => 4, 'is_workshop' => false]);

        $room = Classroom::create(['branch_id' => $branchActive->id, 'name' => 'Lab 101', 'capacity' => 20]);
        $roomInactive = Classroom::create(['branch_id' => $branchInactive->id, 'name' => 'Lab Old', 'capacity' => 20]);

        $scVigente = ScheduledCourse::create([
            'branch_id' => $branchActive->id,
            'course_id' => $courseVigente->id,
            'teacher_id' => $teacherA->id,
            'start_date' => '2026-11-01',
            'end_date' => '2026-11-30',
        ]);
        CourseSchedule::create([
            'scheduled_course_id' => $scVigente->id,
            'classroom_id' => $room->id,
            'day_of_week' => DayOfWeek::JUEVES,
            'start_time' => '09:00:00',
            'end_time' => '12:00:00',
        ]);

        $scFuturo = ScheduledCourse::create([
            'branch_id' => $branchActive->id,
            'course_id' => $courseFuturo->id,
            'teacher_id' => $teacherA->id,
            'start_date' => '2026-12-05',
            'end_date' => '2026-12-30',
        ]);

        $scPasado = ScheduledCourse::create([
            'branch_id' => $branchActive->id,
            'course_id' => $coursePasado->id,
            'teacher_id' => $teacherA->id,
            'start_date' => '2026-09-01',
            'end_date' => '2026-09-30',
        ]);

        // Curso en sede inactiva no debe aparecer
        ScheduledCourse::create([
            'branch_id' => $branchInactive->id,
            'course_id' => $courseVigente->id,
            'teacher_id' => $teacherA->id,
            'start_date' => '2026-11-01',
            'end_date' => '2026-11-30',
        ]);

        // Curso de otro docente (Teacher B)
        $scOther = ScheduledCourse::create([
            'branch_id' => $branchActive->id,
            'course_id' => $courseVigente->id,
            'teacher_id' => $teacherB->id,
            'start_date' => '2026-11-01',
            'end_date' => '2026-11-30',
        ]);

        $stu1 = makePortalStudent('Ana', 'Paredes', '72001111');
        $stu2 = makePortalStudent('Beto', 'Campos', '72002222');

        Enrollment::create([
            'scheduled_course_id' => $scVigente->id,
            'student_id' => $stu1->id,
            'enrollment_date' => '2026-11-01',
            'status' => EnrollmentStatus::ACTIVO,
        ]);
        Enrollment::create([
            'scheduled_course_id' => $scVigente->id,
            'student_id' => $stu2->id,
            'enrollment_date' => '2026-11-01',
            'status' => EnrollmentStatus::RETIRADO,
        ]);

        Attendance::create([
            'scheduled_course_id' => $scVigente->id,
            'student_id' => $stu1->id,
            'date' => '2026-11-19',
            'status' => AttendanceStatus::PRESENTE,
            'registered_at' => Carbon::create(2026, 11, 19, 9, 5, 0, 'America/Lima'),
            'registered_by' => $teacherA->user_id,
        ]);
        Attendance::create([
            'scheduled_course_id' => $scVigente->id,
            'student_id' => $stu1->id,
            'date' => '2026-11-26',
            'status' => AttendanceStatus::TARDANZA,
            'registered_at' => Carbon::create(2026, 11, 26, 9, 25, 0, 'America/Lima'),
            'registered_by' => $teacherA->user_id,
        ]);

        // Listado general: exactamente los 3 cursos de sede activa del docente A
        $this->actingAs($teacherA->user)
            ->getJson('/api/docente/cursos')
            ->assertOk()
            ->assertJsonCount(3, 'data');

        // Filtros por estado y búsqueda
        $this->actingAs($teacherA->user)
            ->getJson('/api/docente/cursos?status=vigente')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $scVigente->id)
            ->assertJsonPath('data.0.active_enrollments_count', 1);

        $this->actingAs($teacherA->user)
            ->getJson('/api/docente/cursos?status=programado')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $scFuturo->id);

        $this->actingAs($teacherA->user)
            ->getJson('/api/docente/cursos?status=finalizado')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $scPasado->id);

        $this->actingAs($teacherA->user)
            ->getJson('/api/docente/cursos?search=Power')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $scFuturo->id);

        // Paginación opcional
        $this->actingAs($teacherA->user)
            ->getJson('/api/docente/cursos?per_page=2')
            ->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('meta.total', 3);

        // Detalle de curso propio con nómina activa y resumen acumulado de asistencia
        $this->actingAs($teacherA->user)
            ->getJson("/api/docente/cursos/{$scVigente->id}")
            ->assertOk()
            ->assertJsonPath('data.id', $scVigente->id)
            ->assertJsonPath('data.status', 'vigente')
            ->assertJsonCount(1, 'data.students')
            ->assertJsonPath('data.students.0.student_id', $stu1->id)
            ->assertJsonPath('data.students.0.attendance_summary.total', 2)
            ->assertJsonPath('data.students.0.attendance_summary.presente', 1)
            ->assertJsonPath('data.students.0.attendance_summary.tardanza', 1)
            ->assertJsonPath('data.students.0.attendance_summary.falta', 0);

        // Anti-IDOR: consultar curso de otro docente -> 403
        $this->actingAs($teacherA->user)
            ->getJson("/api/docente/cursos/{$scOther->id}")
            ->assertForbidden();
    } finally {
        Carbon::setTestNow();
    }
});

test('teacher can query own sessions, search student by dni, record single/bulk/cross attendances, and is blocked from other teachers courses', function () {
    // Jueves 2026-11-26 10:30 en Lima
    Carbon::setTestNow(Carbon::create(2026, 11, 26, 10, 30, 0, 'America/Lima'));

    try {
        $branch = Branch::create(['name' => 'Sede Principal', 'code' => 'PRI', 'is_active' => true]);
        $room1 = Classroom::create(['branch_id' => $branch->id, 'name' => 'Aula A1', 'capacity' => 25]);
        $room2 = Classroom::create(['branch_id' => $branch->id, 'name' => 'Aula B1', 'capacity' => 25]);

        $module = Module::create(['name' => 'Redes']);
        $course1 = Course::create(['module_id' => $module->id, 'name' => 'Cableado Estructurado', 'duration_in_weeks' => 4, 'is_workshop' => false]);
        $course2 = Course::create(['module_id' => $module->id, 'name' => 'Mikrotik Básico', 'duration_in_weeks' => 4, 'is_workshop' => false]);

        $teacherA = makePortalTeacher('Carlos', 'Mendoza', '44001111');
        $teacherB = makePortalTeacher('Diana', 'Vega', '44002222');

        // Sesión en curso del docente A (09:00 - 12:00 hoy jueves)
        $scA = ScheduledCourse::create([
            'branch_id' => $branch->id,
            'course_id' => $course1->id,
            'teacher_id' => $teacherA->id,
            'start_date' => '2026-11-01',
            'end_date' => '2026-11-30',
        ]);
        CourseSchedule::create([
            'scheduled_course_id' => $scA->id,
            'classroom_id' => $room1->id,
            'day_of_week' => DayOfWeek::JUEVES,
            'start_time' => '09:00:00',
            'end_time' => '12:00:00',
        ]);

        // Sesión del docente B (09:00 - 12:00 hoy jueves)
        $scB = ScheduledCourse::create([
            'branch_id' => $branch->id,
            'course_id' => $course2->id,
            'teacher_id' => $teacherB->id,
            'start_date' => '2026-11-01',
            'end_date' => '2026-11-30',
        ]);
        CourseSchedule::create([
            'scheduled_course_id' => $scB->id,
            'classroom_id' => $room2->id,
            'day_of_week' => DayOfWeek::JUEVES,
            'start_time' => '09:00:00',
            'end_time' => '12:00:00',
        ]);

        $stuA1 = makePortalStudent('Sofía', 'Linares', '73001111');
        $stuA2 = makePortalStudent('Diego', 'Núñez', '73002222');
        $stuBOnly = makePortalStudent('Valeria', 'Cruz', '73003333');

        Enrollment::create([
            'scheduled_course_id' => $scA->id,
            'student_id' => $stuA1->id,
            'enrollment_date' => '2026-11-01',
            'status' => EnrollmentStatus::ACTIVO,
        ]);
        Enrollment::create([
            'scheduled_course_id' => $scA->id,
            'student_id' => $stuA2->id,
            'enrollment_date' => '2026-11-01',
            'status' => EnrollmentStatus::ACTIVO,
        ]);
        Enrollment::create([
            'scheduled_course_id' => $scB->id,
            'student_id' => $stuBOnly->id,
            'enrollment_date' => '2026-11-01',
            'status' => EnrollmentStatus::ACTIVO,
        ]);

        // 1. Sesiones: Docente A solo ve su sesión (no la del docente B)
        $this->actingAs($teacherA->user)
            ->getJson('/api/docente/asistencias/sesiones?status=en_curso')
            ->assertOk()
            ->assertJsonPath('date', '2026-11-26')
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $scA->id)
            ->assertJsonPath('data.0.is_currently_active', true);

        // 2. Nómina de sesión propia vs ajena (anti-IDOR)
        $this->actingAs($teacherA->user)
            ->getJson("/api/docente/asistencias/sesiones/{$scA->id}")
            ->assertOk()
            ->assertJsonCount(2, 'data.students');

        $this->actingAs($teacherA->user)
            ->getJson("/api/docente/asistencias/sesiones/{$scB->id}")
            ->assertForbidden();

        // 3. Búsqueda por DNI para asistencia cruzada
        $this->actingAs($teacherA->user)
            ->getJson('/api/docente/asistencias/buscar-dni?document=73003333')
            ->assertOk()
            ->assertJsonPath('found', true)
            ->assertJsonPath('data.student_id', $stuBOnly->id);

        $this->actingAs($teacherA->user)
            ->getJson('/api/docente/asistencias/buscar-dni?document=99999999')
            ->assertOk()
            ->assertJsonPath('found', false);

        // 4. Registro individual + upsert + asistencia cruzada en curso propio
        $createdRes = $this->actingAs($teacherA->user)
            ->postJson('/api/docente/asistencias', [
                'scheduled_course_id' => $scA->id,
                'student_id' => $stuA1->id,
                'date' => '2026-11-26',
                'status' => AttendanceStatus::PRESENTE->value,
                'notes' => 'Llegó puntual',
            ])
            ->assertCreated()
            ->assertJsonPath('data.status', 'presente')
            ->assertJsonPath('data.registered_by', $teacherA->user_id);

        $attendanceId = (int) $createdRes->json('data.id');

        // Upsert -> 200
        $this->actingAs($teacherA->user)
            ->postJson('/api/docente/asistencias', [
                'scheduled_course_id' => $scA->id,
                'student_id' => $stuA1->id,
                'date' => '2026-11-26',
                'status' => AttendanceStatus::TARDANZA->value,
                'notes' => 'Corregido a tardanza',
            ])
            ->assertOk()
            ->assertJsonPath('data.id', $attendanceId)
            ->assertJsonPath('data.status', 'tardanza');

        // Asistencia cruzada válida para stuBOnly indicando curso de origen scB
        $this->actingAs($teacherA->user)
            ->postJson('/api/docente/asistencias', [
                'scheduled_course_id' => $scA->id,
                'student_id' => $stuBOnly->id,
                'date' => '2026-11-26',
                'status' => AttendanceStatus::PRESENTE->value,
                'origin_scheduled_course_id' => $scB->id,
            ])
            ->assertCreated()
            ->assertJsonPath('data.is_cross_attendance', true)
            ->assertJsonPath('data.origin_scheduled_course_id', $scB->id);

        // Fecha futura -> 422
        $this->actingAs($teacherA->user)
            ->postJson('/api/docente/asistencias', [
                'scheduled_course_id' => $scA->id,
                'student_id' => $stuA1->id,
                'date' => '2026-11-27',
                'status' => AttendanceStatus::PRESENTE->value,
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['date']);

        // 5. Registro masivo (nómina) en curso propio
        $this->actingAs($teacherA->user)
            ->postJson('/api/docente/asistencias/nomina', [
                'scheduled_course_id' => $scA->id,
                'date' => '2026-11-25',
                'entries' => [
                    ['student_id' => $stuA1->id, 'status' => AttendanceStatus::PRESENTE->value],
                    ['student_id' => $stuA2->id, 'status' => AttendanceStatus::FALTA->value, 'notes' => 'No asistió'],
                ],
            ])
            ->assertOk()
            ->assertJsonPath('saved_count', 2)
            ->assertJsonCount(2, 'data');

        // 6. Edición individual por PUT en curso propio
        $this->actingAs($teacherA->user)
            ->putJson("/api/docente/asistencias/{$attendanceId}", [
                'status' => AttendanceStatus::JUSTIFICADO->value,
                'notes' => 'Certificado médico',
            ])
            ->assertOk()
            ->assertJsonPath('data.status', 'justificado')
            ->assertJsonPath('data.notes', 'Certificado médico');

        // 7. Anti-IDOR en escrituras sobre curso del docente B -> 403
        $this->actingAs($teacherA->user)
            ->postJson('/api/docente/asistencias', [
                'scheduled_course_id' => $scB->id,
                'student_id' => $stuBOnly->id,
                'date' => '2026-11-26',
                'status' => AttendanceStatus::PRESENTE->value,
            ])
            ->assertForbidden();

        $this->actingAs($teacherA->user)
            ->postJson('/api/docente/asistencias/nomina', [
                'scheduled_course_id' => $scB->id,
                'date' => '2026-11-26',
                'entries' => [
                    ['student_id' => $stuBOnly->id, 'status' => AttendanceStatus::PRESENTE->value],
                ],
            ])
            ->assertForbidden();

        // Docente B crea una asistencia en su curso; Docente A intenta editarla con payload vacío -> 403 antes que 422
        $attB = Attendance::create([
            'scheduled_course_id' => $scB->id,
            'student_id' => $stuBOnly->id,
            'date' => '2026-11-26',
            'status' => AttendanceStatus::PRESENTE,
            'registered_at' => Carbon::create(2026, 11, 26, 9, 10, 0, 'America/Lima'),
            'registered_by' => $teacherB->user_id,
        ]);

        $this->actingAs($teacherA->user)
            ->putJson("/api/docente/asistencias/{$attB->id}", [])
            ->assertForbidden();
    } finally {
        Carbon::setTestNow();
    }
});
