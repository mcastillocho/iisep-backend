<?php

declare(strict_types=1);

use App\Enums\DayOfWeek;
use App\Enums\DocumentType;
use App\Enums\EnrollmentStatus;
use App\Enums\StaffPosition;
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

uses(RefreshDatabase::class);

function makeContextUser(string $username, string $document, string $firstName = 'Usuario'): User
{
    return User::query()->create([
        'first_name' => $firstName,
        'paternal_surname' => 'Prueba',
        'document_type' => DocumentType::DNI,
        'document' => $document,
        'email' => "{$username}@iisep.test",
        'username' => $username,
        'password' => 'secret123',
    ]);
}

function seedEnrollmentContextFixture(): array
{
    $branchA = Branch::query()->create(['name' => 'Sede Comas', 'code' => 'COM', 'is_active' => true]);
    $branchB = Branch::query()->create(['name' => 'Sede Puente Piedra', 'code' => 'PUP', 'is_active' => true]);

    $roomA = Classroom::query()->create(['branch_id' => $branchA->id, 'name' => 'Lab Comas 1', 'capacity' => 25]);
    $roomB = Classroom::query()->create(['branch_id' => $branchB->id, 'name' => 'Aula PP 1', 'capacity' => 20]);

    $career = Career::query()->create(['name' => 'Computación', 'duration_in_weeks' => 48]);
    $career->branches()->attach([$branchA->id, $branchB->id]);

    $module = Module::query()->create(['name' => 'Ofimática', 'duration_in_weeks' => 8]);
    $career->modules()->attach([$module->id => ['order' => 1]]);

    $course = Course::query()->create([
        'module_id' => $module->id,
        'name' => 'Excel Empresarial',
        'duration_in_weeks' => 4,
        'is_workshop' => false,
    ]);

    $teacherUser = makeContextUser('ctx_doc', '73330001', 'Marco');
    $teacher = Teacher::query()->create(['user_id' => $teacherUser->id, 'specialty' => 'TI']);

    $schedA = ScheduledCourse::query()->create([
        'branch_id' => $branchA->id,
        'course_id' => $course->id,
        'teacher_id' => $teacher->id,
        'start_date' => now('America/Lima')->subWeek()->toDateString(),
        'end_date' => now('America/Lima')->addWeeks(3)->toDateString(),
    ]);
    CourseSchedule::query()->create([
        'scheduled_course_id' => $schedA->id,
        'classroom_id' => $roomA->id,
        'day_of_week' => DayOfWeek::SABADO,
        'start_time' => '18:00:00',
        'end_time' => '20:00:00',
    ]);

    $schedB = ScheduledCourse::query()->create([
        'branch_id' => $branchB->id,
        'course_id' => $course->id,
        'teacher_id' => $teacher->id,
        'start_date' => now('America/Lima')->addWeek()->toDateString(),
        'end_date' => now('America/Lima')->addWeeks(5)->toDateString(),
    ]);
    CourseSchedule::query()->create([
        'scheduled_course_id' => $schedB->id,
        'classroom_id' => $roomB->id,
        'day_of_week' => DayOfWeek::DOMINGO,
        'start_time' => '09:00:00',
        'end_time' => '12:00:00',
    ]);

    $studentAUser = makeContextUser('ctx_est_a', '73330002', 'Lucia');
    $studentA = Student::query()->create(['user_id' => $studentAUser->id]);
    Enrollment::query()->create([
        'scheduled_course_id' => $schedA->id,
        'student_id' => $studentA->id,
        'enrollment_date' => now('America/Lima')->toDateString(),
        'status' => EnrollmentStatus::ACTIVO,
    ]);

    $studentBUser = makeContextUser('ctx_est_b', '73330003', 'Diego');
    $studentB = Student::query()->create(['user_id' => $studentBUser->id]);
    Enrollment::query()->create([
        'scheduled_course_id' => $schedB->id,
        'student_id' => $studentB->id,
        'enrollment_date' => now('America/Lima')->toDateString(),
        'status' => EnrollmentStatus::ACTIVO,
    ]);

    return compact('branchA', 'branchB', 'roomA', 'roomB', 'career', 'course', 'teacher', 'schedA', 'schedB', 'studentA', 'studentB');
}

it('exige autenticación y rol staff para /api/admin/matriculas/contexto', function () {
    $this->get('/api/admin/matriculas/contexto')
        ->assertUnauthorized()
        ->assertJsonStructure(['message']);

    $studentUser = makeContextUser('ctx_no_staff', '73330010');
    Student::query()->create(['user_id' => $studentUser->id]);

    $this->actingAs($studentUser)
        ->getJson('/api/admin/matriculas/contexto')
        ->assertForbidden();
});

it('devuelve únicamente los datos de inscripciones en tab=inscripciones y omite catálogos en scope=dynamic', function () {
    $fx = seedEnrollmentContextFixture();
    $admin = makeContextUser('ctx_admin', '73330011');
    Staff::query()->create(['user_id' => $admin->id, 'branch_id' => null, 'position' => StaffPosition::ADMIN->value]);

    $full = $this->actingAs($admin)
        ->getJson('/api/admin/matriculas/contexto?tab=inscripciones&scope=all')
        ->assertOk()
        ->assertJsonMissingPath('classrooms')
        ->assertJsonMissingPath('teachers')
        ->assertJsonMissingPath('enrollments')
        ->assertJsonCount(2, 'branches')
        ->assertJsonCount(1, 'careers')
        ->assertJsonCount(1, 'courses')
        ->assertJsonCount(2, 'scheduled_courses')
        ->assertJsonCount(2, 'students')
        ->assertJsonPath('courses.0.career_id', $fx['career']->id)
        ->assertJsonPath('courses.0.career_name', 'Computación');

    $students = $full->json('students');
    expect(collect($students)->firstWhere('id', $fx['studentA']->id)['enrollments'])->toHaveCount(1);

    $this->actingAs($admin)
        ->getJson('/api/admin/matriculas/contexto?tab=inscripciones&scope=dynamic')
        ->assertOk()
        ->assertJsonMissingPath('branches')
        ->assertJsonMissingPath('careers')
        ->assertJsonMissingPath('courses')
        ->assertJsonCount(2, 'scheduled_courses')
        ->assertJsonCount(2, 'students');
});

it('devuelve únicamente los datos de aperturas en tab=aperturas y respeta el alcance por sede con anti-IDOR', function () {
    $fx = seedEnrollmentContextFixture();
    $coordA = makeContextUser('ctx_coord_a', '73330012');
    Staff::query()->create(['user_id' => $coordA->id, 'branch_id' => $fx['branchA']->id, 'position' => StaffPosition::COORD->value]);

    $this->actingAs($coordA)
        ->getJson('/api/admin/matriculas/contexto?tab=aperturas&scope=all')
        ->assertOk()
        ->assertJsonMissingPath('students')
        ->assertJsonMissingPath('careers')
        ->assertJsonMissingPath('enrollments')
        ->assertJsonCount(1, 'branches')
        ->assertJsonPath('branches.0.id', $fx['branchA']->id)
        ->assertJsonCount(1, 'classrooms')
        ->assertJsonPath('classrooms.0.id', $fx['roomA']->id)
        ->assertJsonCount(1, 'teachers')
        ->assertJsonCount(1, 'scheduled_courses')
        ->assertJsonPath('scheduled_courses.0.id', $fx['schedA']->id)
        ->assertJsonPath('scheduled_courses.0.enrolled_count', 1)
        ->assertJsonPath('scheduled_courses.0.status', 'en_curso');

    $this->actingAs($coordA)
        ->getJson('/api/admin/matriculas/contexto?tab=aperturas&scope=dynamic')
        ->assertOk()
        ->assertJsonMissingPath('branches')
        ->assertJsonMissingPath('classrooms')
        ->assertJsonMissingPath('teachers')
        ->assertJsonMissingPath('courses')
        ->assertJsonCount(1, 'scheduled_courses');

    // Anti-IDOR: Coordinador de Sede A no puede solicitar branch_id de Sede B
    $this->actingAs($coordA)
        ->getJson("/api/admin/matriculas/contexto?tab=aperturas&branch_id={$fx['branchB']->id}")
        ->assertForbidden();
});
