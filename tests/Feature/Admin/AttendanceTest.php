<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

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

function makeAttendanceStaff(string $username, string $position, ?int $branchId): User
{
    $user = User::create([
        'first_name' => ucfirst($username),
        'paternal_surname' => 'Staff',
        'maternal_surname' => 'Test',
        'document' => (string) random_int(10000000, 99999999),
        'document_type' => DocumentType::DNI,
        'username' => $username,
        'password' => bcrypt('password'),
    ]);

    Staff::create([
        'user_id' => $user->id,
        'position' => $position,
        'branch_id' => $branchId,
    ]);

    return $user;
}

function makeAttendanceStudent(string $firstName, string $surname, string $document): Student
{
    $user = User::create([
        'first_name' => $firstName,
        'paternal_surname' => $surname,
        'maternal_surname' => 'Alu',
        'document' => $document,
        'document_type' => DocumentType::DNI,
        'username' => 'stu_'.$document,
        'password' => bcrypt('password'),
    ]);

    return Student::create(['user_id' => $user->id]);
}

function makeAttendanceTeacher(string $firstName, string $surname, string $document): Teacher
{
    $user = User::create([
        'first_name' => $firstName,
        'paternal_surname' => $surname,
        'maternal_surname' => 'Doc',
        'document' => $document,
        'document_type' => DocumentType::DNI,
        'username' => 'doc_'.$document,
        'password' => bcrypt('password'),
    ]);

    return Teacher::create(['user_id' => $user->id]);
}

test('asistencias page allows all staff levels with scoped active branches and blocks non-staff', function () {
    $branch1 = Branch::create(['name' => 'Sede Comas', 'code' => 'COM', 'is_active' => true]);
    $branch2 = Branch::create(['name' => 'Sede Puente Piedra', 'code' => 'PUP', 'is_active' => true]);
    Branch::create(['name' => 'Sede Inactiva', 'code' => 'INA', 'is_active' => false]);

    $admin = makeAttendanceStaff('att_admin_pg', 'admin', null);
    $recep = makeAttendanceStaff('att_recep_pg', 'recep', $branch1->id);
    $student = makeAttendanceStudent('Pedro', 'Quispe', '70001111');

    // Non-staff gets 403
    $this->actingAs($student->user)
        ->get(route('admin.asistencias'))
        ->assertForbidden();

    // Admin sees all active branches
    $this->actingAs($admin)
        ->get(route('admin.asistencias'))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('Admin/Asistencias')
            ->has('branches', 2)
        );

    // Receptionist (Nivel 1) sees only their branch
    $this->actingAs($recep)
        ->get(route('admin.asistencias'))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('Admin/Asistencias')
            ->has('branches', 1)
            ->where('branches.0.id', $branch1->id)
        );
});

test('sessions api returns lean json with status filtering, search, and branch scoping', function () {
    // Jueves 2026-11-26 10:30 en Lima
    Carbon::setTestNow(Carbon::create(2026, 11, 26, 10, 30, 0, 'America/Lima'));

    try {
        $branch1 = Branch::create(['name' => 'Sede Comas', 'code' => 'COM', 'is_active' => true]);
        $branch2 = Branch::create(['name' => 'Sede Puente Piedra', 'code' => 'PUP', 'is_active' => true]);

        $admin = makeAttendanceStaff('att_admin_ses', 'admin', null);
        $recep1 = makeAttendanceStaff('att_recep_ses', 'recep', $branch1->id);
        $studentUser = makeAttendanceStudent('Ana', 'Torres', '70002222');

        $career = Career::create(['name' => 'Soporte Técnico', 'description' => 'Carrera técnica']);
        $module = Module::create(['name' => 'Módulo Hardware']);
        $career->modules()->attach($module->id);

        $course1 = Course::create(['module_id' => $module->id, 'name' => 'Ensamblaje PC', 'duration_in_weeks' => 4, 'is_workshop' => false]);
        $course2 = Course::create(['module_id' => $module->id, 'name' => 'Redes Básicas', 'duration_in_weeks' => 4, 'is_workshop' => false]);

        $room1 = Classroom::create(['branch_id' => $branch1->id, 'name' => 'Lab Comas 1', 'capacity' => 25]);
        $room2 = Classroom::create(['branch_id' => $branch2->id, 'name' => 'Lab PUP 1', 'capacity' => 25]);
        $teacher = makeAttendanceTeacher('Carlos', 'Mendoza', '41002233');

        // Sesión 1: En curso hoy jueves (09:00 - 12:00) en Sede Comas
        $scActive = ScheduledCourse::create([
            'branch_id' => $branch1->id,
            'course_id' => $course1->id,
            'teacher_id' => $teacher->id,
            'start_date' => '2026-11-01',
            'end_date' => '2026-11-30',
        ]);
        CourseSchedule::create([
            'scheduled_course_id' => $scActive->id,
            'classroom_id' => $room1->id,
            'day_of_week' => DayOfWeek::JUEVES,
            'start_time' => '09:00:00',
            'end_time' => '12:00:00',
        ]);

        // Sesión 2: Hoy jueves pero más tarde (14:00 - 17:00) en Sede Comas
        $scLater = ScheduledCourse::create([
            'branch_id' => $branch1->id,
            'course_id' => $course2->id,
            'teacher_id' => $teacher->id,
            'start_date' => '2026-11-01',
            'end_date' => '2026-11-30',
        ]);
        CourseSchedule::create([
            'scheduled_course_id' => $scLater->id,
            'classroom_id' => $room1->id,
            'day_of_week' => DayOfWeek::JUEVES,
            'start_time' => '14:00:00',
            'end_time' => '17:00:00',
        ]);

        // Sesión 3: En Sede Puente Piedra (otro branch)
        $scOtherBranch = ScheduledCourse::create([
            'branch_id' => $branch2->id,
            'course_id' => $course1->id,
            'teacher_id' => $teacher->id,
            'start_date' => '2026-11-01',
            'end_date' => '2026-11-30',
        ]);
        CourseSchedule::create([
            'scheduled_course_id' => $scOtherBranch->id,
            'classroom_id' => $room2->id,
            'day_of_week' => DayOfWeek::VIERNES,
            'start_time' => '09:00:00',
            'end_time' => '12:00:00',
        ]);

        Enrollment::create([
            'scheduled_course_id' => $scActive->id,
            'student_id' => $studentUser->id,
            'enrollment_date' => '2026-11-01',
            'status' => EnrollmentStatus::ACTIVO,
        ]);

        // Non-staff gets 403
        $this->actingAs($studentUser->user)
            ->getJson(route('api.admin.attendances.sessions'))
            ->assertForbidden();

        // Admin sees all 3 sessions sorted with active first
        $this->actingAs($admin)
            ->getJson(route('api.admin.attendances.sessions'))
            ->assertOk()
            ->assertJsonPath('date', '2026-11-26')
            ->assertJsonCount(3, 'data')
            ->assertJsonPath('data.0.id', $scActive->id)
            ->assertJsonPath('data.0.is_currently_active', true)
            ->assertJsonPath('data.0.is_today', true)
            ->assertJsonPath('data.0.career_name', 'Soporte Técnico')
            ->assertJsonPath('data.0.summary.total', 1)
            ->assertJsonPath('data.0.summary.falta', 1)
            ->assertJsonPath('data.1.id', $scLater->id)
            ->assertJsonPath('data.1.is_currently_active', false)
            ->assertJsonPath('data.1.is_today', true);

        // Status filter: en_curso
        $this->actingAs($admin)
            ->getJson(route('api.admin.attendances.sessions', ['status' => 'en_curso']))
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $scActive->id);

        // Search filter by course name
        $this->actingAs($admin)
            ->getJson(route('api.admin.attendances.sessions', ['search' => 'Redes']))
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $scLater->id);

        // Branch staff only sees own branch
        $this->actingAs($recep1)
            ->getJson(route('api.admin.attendances.sessions'))
            ->assertOk()
            ->assertJsonCount(2, 'data');

        // Branch staff requesting another branch gets 403
        $this->actingAs($recep1)
            ->getJson(route('api.admin.attendances.sessions', ['branch_id' => $branch2->id]))
            ->assertForbidden();
    } finally {
        Carbon::setTestNow();
    }
});

test('roster api returns session roster and blocks cross-branch access', function () {
    Carbon::setTestNow(Carbon::create(2026, 11, 26, 10, 0, 0, 'America/Lima'));

    try {
        $branch1 = Branch::create(['name' => 'Sede Comas', 'code' => 'COM', 'is_active' => true]);
        $branch2 = Branch::create(['name' => 'Sede Puente Piedra', 'code' => 'PUP', 'is_active' => true]);

        $recep1 = makeAttendanceStaff('att_recep_ros', 'recep', $branch1->id);
        $recep2 = makeAttendanceStaff('att_recep2_ros', 'recep', $branch2->id);
        $course = Course::create(['name' => 'Ofimática', 'duration_in_weeks' => 4, 'is_workshop' => false]);

        $sc1 = ScheduledCourse::create([
            'branch_id' => $branch1->id,
            'course_id' => $course->id,
            'start_date' => '2026-11-01',
            'end_date' => '2026-11-30',
        ]);

        $st1 = makeAttendanceStudent('Luis', 'Ramos', '70003333');
        Enrollment::create([
            'scheduled_course_id' => $sc1->id,
            'student_id' => $st1->id,
            'enrollment_date' => '2026-11-01',
            'status' => EnrollmentStatus::ACTIVO,
        ]);

        // Own branch succeeds
        $this->actingAs($recep1)
            ->getJson(route('api.admin.attendances.roster', $sc1))
            ->assertOk()
            ->assertJsonPath('data.id', $sc1->id)
            ->assertJsonCount(1, 'data.students')
            ->assertJsonPath('data.students.0.student_id', $st1->id)
            ->assertJsonPath('data.students.0.status', 'falta');

        // Other branch is blocked with 403
        $this->actingAs($recep2)
            ->getJson(route('api.admin.attendances.roster', $sc1))
            ->assertForbidden();
    } finally {
        Carbon::setTestNow();
    }
});

test('search-dni api returns student enrollments and day attendances without mutating db', function () {
    Carbon::setTestNow(Carbon::create(2026, 11, 26, 11, 15, 0, 'America/Lima'));

    try {
        $branch1 = Branch::create(['name' => 'Sede Comas', 'code' => 'COM', 'is_active' => true]);
        $branch2 = Branch::create(['name' => 'Sede Puente Piedra', 'code' => 'PUP', 'is_active' => true]);

        $recep1 = makeAttendanceStaff('att_recep_dni', 'recep', $branch1->id);
        $course = Course::create(['name' => 'Diseño Gráfico', 'duration_in_weeks' => 4, 'is_workshop' => false]);
        $sc2 = ScheduledCourse::create([
            'branch_id' => $branch2->id,
            'course_id' => $course->id,
            'start_date' => '2026-11-01',
            'end_date' => '2026-11-30',
        ]);

        $student = makeAttendanceStudent('Carla', 'Vega', '71234567');
        Enrollment::create([
            'scheduled_course_id' => $sc2->id,
            'student_id' => $student->id,
            'enrollment_date' => '2026-11-01',
            'status' => EnrollmentStatus::ACTIVO,
        ]);

        Attendance::create([
            'scheduled_course_id' => $sc2->id,
            'student_id' => $student->id,
            'date' => '2026-11-26',
            'status' => AttendanceStatus::PRESENTE,
            'registered_at' => Carbon::now('America/Lima'),
            'registered_by' => $recep1->id,
        ]);

        // Non-staff blocked
        $this->actingAs($student->user)
            ->getJson(route('api.admin.attendances.search-student', ['document' => '71234567']))
            ->assertForbidden();

        // Staff from Branch 1 can look up student enrolled in Branch 2 (for cross-attendance)
        $this->actingAs($recep1)
            ->getJson(route('api.admin.attendances.search-student', ['document' => '71234567']))
            ->assertOk()
            ->assertJsonPath('found', true)
            ->assertJsonPath('data.student_id', $student->id)
            ->assertJsonPath('data.document', '71234567')
            ->assertJsonCount(1, 'data.enrollments')
            ->assertJsonPath('data.enrollments.0.branch_id', $branch2->id)
            ->assertJsonCount(1, 'data.attendances_on_date')
            ->assertJsonPath('data.attendances_on_date.0.status', 'presente');

        // Unknown DNI returns found: false and creates zero records
        $usersBefore = User::count();
        $studentsBefore = Student::count();

        $this->actingAs($recep1)
            ->getJson(route('api.admin.attendances.search-student', ['document' => '99887766']))
            ->assertOk()
            ->assertJsonPath('found', false)
            ->assertJsonPath('data', null);

        expect(User::count())->toBe($usersBefore)
            ->and(Student::count())->toBe($studentsBefore);
    } finally {
        Carbon::setTestNow();
    }
});

test('store api creates, upserts, supports past regularization and cross-attendance, and validates rules', function () {
    Carbon::setTestNow(Carbon::create(2026, 11, 26, 10, 45, 0, 'America/Lima'));

    try {
        $branch1 = Branch::create(['name' => 'Sede Comas', 'code' => 'COM', 'is_active' => true]);
        $branch2 = Branch::create(['name' => 'Sede Puente Piedra', 'code' => 'PUP', 'is_active' => true]);

        $recep1 = makeAttendanceStaff('att_recep_store', 'recep', $branch1->id);
        $course = Course::create(['name' => 'Excel Avanzado', 'duration_in_weeks' => 4, 'is_workshop' => false]);

        $scBranch1 = ScheduledCourse::create([
            'branch_id' => $branch1->id,
            'course_id' => $course->id,
            'start_date' => '2026-11-01',
            'end_date' => '2026-11-30',
        ]);
        $scBranch2 = ScheduledCourse::create([
            'branch_id' => $branch2->id,
            'course_id' => $course->id,
            'start_date' => '2026-11-01',
            'end_date' => '2026-11-30',
        ]);

        $regularStudent = makeAttendanceStudent('Mario', 'Salas', '72001111');
        $crossStudent = makeAttendanceStudent('Sofia', 'Castro', '72002222');
        $unenrolledStudent = makeAttendanceStudent('Diego', 'Paredes', '72003333');

        Enrollment::create([
            'scheduled_course_id' => $scBranch1->id,
            'student_id' => $regularStudent->id,
            'enrollment_date' => '2026-11-01',
            'status' => EnrollmentStatus::ACTIVO,
        ]);
        Enrollment::create([
            'scheduled_course_id' => $scBranch2->id,
            'student_id' => $crossStudent->id,
            'enrollment_date' => '2026-11-01',
            'status' => EnrollmentStatus::ACTIVO,
        ]);

        // 1. Create regular attendance -> 201
        $this->actingAs($recep1)
            ->postJson(route('api.admin.attendances.store'), [
                'scheduled_course_id' => $scBranch1->id,
                'student_id' => $regularStudent->id,
                'date' => '2026-11-26',
                'status' => 'presente',
                'notes' => 'Ingreso puntual',
            ])
            ->assertCreated()
            ->assertJsonPath('data.status', 'presente')
            ->assertJsonPath('data.registered_at', '10:45')
            ->assertJsonPath('data.registered_by', $recep1->id)
            ->assertJsonPath('data.is_cross_attendance', false);

        // 2. Upsert same student & date -> 200 (updates existing, no duplicate)
        $this->actingAs($recep1)
            ->postJson(route('api.admin.attendances.store'), [
                'scheduled_course_id' => $scBranch1->id,
                'student_id' => $regularStudent->id,
                'date' => '2026-11-26',
                'status' => 'justificado',
                'notes' => 'Constancia médica',
            ])
            ->assertOk()
            ->assertJsonPath('data.status', 'justificado')
            ->assertJsonPath('data.registered_at', null)
            ->assertJsonPath('data.notes', 'Constancia médica');

        expect(Attendance::where('scheduled_course_id', $scBranch1->id)->where('student_id', $regularStudent->id)->count())->toBe(1);

        // 3. Past date regularization allowed for Nivel 1 (recep)
        $this->actingAs($recep1)
            ->postJson(route('api.admin.attendances.store'), [
                'scheduled_course_id' => $scBranch1->id,
                'student_id' => $regularStudent->id,
                'date' => '2026-11-20',
                'status' => 'tardanza',
            ])
            ->assertCreated()
            ->assertJsonPath('data.date', '2026-11-20')
            ->assertJsonPath('data.status', 'tardanza');

        // 4. Future date rejected with 422
        $this->actingAs($recep1)
            ->postJson(route('api.admin.attendances.store'), [
                'scheduled_course_id' => $scBranch1->id,
                'student_id' => $regularStudent->id,
                'date' => '2026-11-27',
                'status' => 'presente',
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['date']);

        // 5. Cross-attendance from Branch 2 into Branch 1 succeeds -> 201
        $this->actingAs($recep1)
            ->postJson(route('api.admin.attendances.store'), [
                'scheduled_course_id' => $scBranch1->id,
                'student_id' => $crossStudent->id,
                'date' => '2026-11-26',
                'status' => 'presente',
                'origin_scheduled_course_id' => $scBranch2->id,
                'notes' => 'Recuperación de clase',
            ])
            ->assertCreated()
            ->assertJsonPath('data.is_cross_attendance', true)
            ->assertJsonPath('data.origin_scheduled_course_id', $scBranch2->id);

        // Verify cross-attendance student appears in destination roster with summary updated
        $this->actingAs($recep1)
            ->getJson(route('api.admin.attendances.roster', ['scheduledCourse' => $scBranch1->id, 'date' => '2026-11-26']))
            ->assertOk()
            ->assertJsonPath('data.summary.total', 2)
            ->assertJsonPath('data.summary.justificado', 1)
            ->assertJsonPath('data.summary.presente', 1)
            ->assertJsonPath('data.students.1.student_id', $crossStudent->id)
            ->assertJsonPath('data.students.1.is_cross_attendance', true);

        // 6. Un-enrolled student without origin rejected -> 422
        $this->actingAs($recep1)
            ->postJson(route('api.admin.attendances.store'), [
                'scheduled_course_id' => $scBranch1->id,
                'student_id' => $unenrolledStudent->id,
                'date' => '2026-11-26',
                'status' => 'presente',
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['origin_scheduled_course_id']);

        // 7. Un-enrolled student with fake origin where not enrolled rejected -> 422
        $this->actingAs($recep1)
            ->postJson(route('api.admin.attendances.store'), [
                'scheduled_course_id' => $scBranch1->id,
                'student_id' => $unenrolledStudent->id,
                'date' => '2026-11-26',
                'status' => 'presente',
                'origin_scheduled_course_id' => $scBranch2->id,
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['origin_scheduled_course_id']);

        // 8. Marking attendance on another branch's session rejected -> 403
        $this->actingAs($recep1)
            ->postJson(route('api.admin.attendances.store'), [
                'scheduled_course_id' => $scBranch2->id,
                'student_id' => $crossStudent->id,
                'date' => '2026-11-26',
                'status' => 'presente',
            ])
            ->assertForbidden();
    } finally {
        Carbon::setTestNow();
    }
});

test('bulk roster api saves regular and cross-attendance atomically and rejects invalid entries', function () {
    Carbon::setTestNow(Carbon::create(2026, 11, 26, 15, 0, 0, 'America/Lima'));

    try {
        $branch1 = Branch::create(['name' => 'Sede Comas', 'code' => 'COM', 'is_active' => true]);
        $branch2 = Branch::create(['name' => 'Sede Puente Piedra', 'code' => 'PUP', 'is_active' => true]);

        $secre1 = makeAttendanceStaff('att_secre_bulk', 'secre', $branch1->id);
        $course = Course::create(['name' => 'Electricidad', 'duration_in_weeks' => 4, 'is_workshop' => false]);

        $sc1 = ScheduledCourse::create([
            'branch_id' => $branch1->id,
            'course_id' => $course->id,
            'start_date' => '2026-11-01',
            'end_date' => '2026-11-30',
        ]);
        $sc2 = ScheduledCourse::create([
            'branch_id' => $branch2->id,
            'course_id' => $course->id,
            'start_date' => '2026-11-01',
            'end_date' => '2026-11-30',
        ]);

        $st1 = makeAttendanceStudent('Rosa', 'Gomez', '73001111');
        $st2 = makeAttendanceStudent('Jorge', 'Ruiz', '73002222');
        $stCross = makeAttendanceStudent('Elena', 'Silva', '73003333');
        $stUnenrolled = makeAttendanceStudent('Nadia', 'Cruz', '73004444');

        Enrollment::create(['scheduled_course_id' => $sc1->id, 'student_id' => $st1->id, 'enrollment_date' => '2026-11-01', 'status' => EnrollmentStatus::ACTIVO]);
        Enrollment::create(['scheduled_course_id' => $sc1->id, 'student_id' => $st2->id, 'enrollment_date' => '2026-11-01', 'status' => EnrollmentStatus::PREINSCRITO]);
        Enrollment::create(['scheduled_course_id' => $sc2->id, 'student_id' => $stCross->id, 'enrollment_date' => '2026-11-01', 'status' => EnrollmentStatus::ACTIVO]);

        // Bulk with an invalid entry must fail atomically (0 saved)
        $this->actingAs($secre1)
            ->postJson(route('api.admin.attendances.bulk'), [
                'scheduled_course_id' => $sc1->id,
                'date' => '2026-11-26',
                'entries' => [
                    ['student_id' => $st1->id, 'status' => 'presente'],
                    ['student_id' => $stUnenrolled->id, 'status' => 'presente'],
                ],
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['entries.1.origin_scheduled_course_id']);

        expect(Attendance::count())->toBe(0);

        // Valid bulk save (2 regular + 1 cross-attendance)
        $this->actingAs($secre1)
            ->postJson(route('api.admin.attendances.bulk'), [
                'scheduled_course_id' => $sc1->id,
                'date' => '2026-11-26',
                'entries' => [
                    ['student_id' => $st1->id, 'status' => 'presente', 'notes' => 'OK'],
                    ['student_id' => $st2->id, 'status' => 'falta'],
                    ['student_id' => $stCross->id, 'status' => 'tardanza', 'origin_scheduled_course_id' => $sc2->id],
                ],
            ])
            ->assertOk()
            ->assertJsonPath('saved_count', 3)
            ->assertJsonCount(3, 'data');

        expect(Attendance::count())->toBe(3);

        // Branch protection on bulk endpoint
        $this->actingAs($secre1)
            ->postJson(route('api.admin.attendances.bulk'), [
                'scheduled_course_id' => $sc2->id,
                'date' => '2026-11-26',
                'entries' => [
                    ['student_id' => $stCross->id, 'status' => 'presente'],
                ],
            ])
            ->assertForbidden();
    } finally {
        Carbon::setTestNow();
    }
});

test('update api modifies status and notes and enforces branch scoping', function () {
    Carbon::setTestNow(Carbon::create(2026, 11, 26, 16, 20, 0, 'America/Lima'));

    try {
        $branch1 = Branch::create(['name' => 'Sede Comas', 'code' => 'COM', 'is_active' => true]);
        $branch2 = Branch::create(['name' => 'Sede Puente Piedra', 'code' => 'PUP', 'is_active' => true]);

        $coord1 = makeAttendanceStaff('att_coord1_upd', 'coord', $branch1->id);
        $coord2 = makeAttendanceStaff('att_coord2_upd', 'coord', $branch2->id);
        $course = Course::create(['name' => 'Repostería', 'duration_in_weeks' => 4, 'is_workshop' => true]);

        $sc1 = ScheduledCourse::create([
            'branch_id' => $branch1->id,
            'course_id' => $course->id,
            'start_date' => '2026-11-01',
            'end_date' => '2026-11-30',
        ]);
        $st = makeAttendanceStudent('Valeria', 'Diaz', '74001111');

        $attendance = Attendance::create([
            'scheduled_course_id' => $sc1->id,
            'student_id' => $st->id,
            'date' => '2026-11-25',
            'status' => AttendanceStatus::FALTA,
            'registered_at' => null,
            'registered_by' => null,
        ]);

        // Other branch staff blocked -> 403
        $this->actingAs($coord2)
            ->putJson(route('api.admin.attendances.update', $attendance), [
                'status' => 'presente',
            ])
            ->assertForbidden();

        // Own branch staff updates status & notes -> 200
        $this->actingAs($coord1)
            ->putJson(route('api.admin.attendances.update', $attendance), [
                'status' => 'tardanza',
                'notes' => 'Regularizado por coordinación',
            ])
            ->assertOk()
            ->assertJsonPath('data.status', 'tardanza')
            ->assertJsonPath('data.registered_at', '16:20')
            ->assertJsonPath('data.registered_by', $coord1->id)
            ->assertJsonPath('data.notes', 'Regularizado por coordinación');
    } finally {
        Carbon::setTestNow();
    }
});

test('api routes always return json on 401, 404, and 422 even without accept json header', function () {
    // 401 Unauthenticated sin header Accept: application/json (no debe redirigir 302 a /login)
    $this->get('/api/admin/asistencias/sesiones')
        ->assertUnauthorized()
        ->assertHeader('content-type', 'application/json')
        ->assertJsonStructure(['message']);

    $admin = makeAttendanceStaff('att_admin_json', 'admin', null);

    // 404 Not Found sin header Accept: application/json
    $this->actingAs($admin)
        ->get('/api/admin/asistencias/sesiones/999999')
        ->assertNotFound()
        ->assertHeader('content-type', 'application/json')
        ->assertJsonStructure(['message']);

    // 422 Validation Error sin header Accept: application/json (no debe redirigir 302)
    $this->actingAs($admin)
        ->post('/api/admin/asistencias', [])
        ->assertUnprocessable()
        ->assertHeader('content-type', 'application/json')
        ->assertJsonValidationErrors(['scheduled_course_id', 'student_id', 'status']);
});
