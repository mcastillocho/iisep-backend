<?php

declare(strict_types=1);

namespace Tests\Feature\Web\Admin;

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
use App\Models\ScheduledCourse;
use App\Models\Staff;
use App\Models\Student;
use App\Models\Teacher;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;

uses(RefreshDatabase::class);

function createStaffUser(string $username, string $position, ?int $branchId): User
{
    $user = User::create([
        'first_name' => $username,
        'paternal_surname' => 'Perez',
        'maternal_surname' => 'Lopez',
        'document' => (string) rand(10000000, 99999999),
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

test('director general and staff can access matriculas and aperturas page', function () {
    $admin = createStaffUser('admin_user', 'admin', null);
    $branch = Branch::create(['name' => 'Sede Central', 'code' => 'CEN']);
    $course = Course::create(['name' => 'Ensamblaje PC', 'duration_in_weeks' => 4, 'is_workshop' => false]);
    $classroom = Classroom::create(['name' => 'Lab 1', 'branch_id' => $branch->id, 'capacity' => 25]);

    $response = $this->actingAs($admin)->get(route('admin.matriculas'));

    $response->assertOk();
    $response->assertInertia(fn ($page) => $page
        ->component('Admin/Matriculas')
        ->has('branches')
        ->has('classrooms')
        ->has('coursesList')
        ->has('teachers')
        ->has('scheduledCourses')
        ->has('enrollments')
    );
});

test('director general can create a new scheduled course opening', function () {
    $admin = createStaffUser('admin_user', 'admin', null);
    $branch = Branch::create(['name' => 'Sede Comas', 'code' => 'COM']);
    $course = Course::create(['name' => 'Excel Avanzado', 'duration_in_weeks' => 4, 'is_workshop' => false]);
    $classroom = Classroom::create(['name' => 'Aula 101', 'branch_id' => $branch->id, 'capacity' => 30]);

    $startDate = Carbon::now('America/Lima')->toDateString();
    $endDate = Carbon::now('America/Lima')->addDays(30)->toDateString();

    $response = $this->actingAs($admin)->post(route('admin.scheduled-courses.store'), [
        'branch_id' => $branch->id,
        'course_id' => $course->id,
        'classroom_id' => $classroom->id,
        'start_date' => $startDate,
        'end_date' => $endDate,
        'days' => ['lunes'],
        'start_time' => '18:00',
        'end_time' => '20:00',
    ]);

    $response->assertSessionHasNoErrors();
    $response->assertRedirect();

    $this->assertDatabaseHas('scheduled_courses', [
        'branch_id' => $branch->id,
        'course_id' => $course->id,
    ]);

    $this->assertDatabaseHas('course_schedules', [
        'classroom_id' => $classroom->id,
        'day_of_week' => DayOfWeek::LUNES->value,
        'start_time' => '18:00:00',
        'end_time' => '20:00:00',
    ]);
});

test('coordinador can create scheduled course in their branch', function () {
    $branch = Branch::create(['name' => 'Sede Puente Piedra', 'code' => 'PUP']);
    $coord = createStaffUser('coord_pup', 'coord', $branch->id);
    $course = Course::create(['name' => 'Barbería Profesional', 'duration_in_weeks' => 6, 'is_workshop' => true]);
    $classroom = Classroom::create(['name' => 'Taller 1', 'branch_id' => $branch->id, 'capacity' => 20]);

    $response = $this->actingAs($coord)->post(route('admin.scheduled-courses.store'), [
        'branch_id' => $branch->id,
        'course_id' => $course->id,
        'classroom_id' => $classroom->id,
        'start_date' => '2026-11-01',
        'end_date' => '2026-12-15',
        'days' => ['sabado'],
        'start_time' => '14:00',
        'end_time' => '18:00',
    ]);

    $response->assertSessionHasNoErrors();
    $this->assertDatabaseHas('scheduled_courses', [
        'branch_id' => $branch->id,
        'course_id' => $course->id,
    ]);
});

test('coordinador cannot create scheduled course in another branch', function () {
    $branch1 = Branch::create(['name' => 'Sede Comas', 'code' => 'COM']);
    $branch2 = Branch::create(['name' => 'Sede Puente Piedra', 'code' => 'PUP']);
    $coord = createStaffUser('coord_comas', 'coord', $branch1->id);
    $course = Course::create(['name' => 'Ofimática', 'duration_in_weeks' => 4, 'is_workshop' => false]);
    $classroom2 = Classroom::create(['name' => 'Aula 201', 'branch_id' => $branch2->id, 'capacity' => 25]);

    $response = $this->actingAs($coord)->post(route('admin.scheduled-courses.store'), [
        'branch_id' => $branch2->id,
        'course_id' => $course->id,
        'classroom_id' => $classroom2->id,
        'start_date' => '2026-11-01',
        'end_date' => '2026-11-30',
        'days' => ['martes'],
        'start_time' => '08:00',
        'end_time' => '10:00',
    ]);

    $response->assertStatus(403);
    $this->assertDatabaseMissing('scheduled_courses', [
        'branch_id' => $branch2->id,
        'course_id' => $course->id,
    ]);
});

test('secretaria cannot create scheduled course opening', function () {
    $branch = Branch::create(['name' => 'Sede Comas', 'code' => 'COM']);
    $secre = createStaffUser('secre_comas', 'secre', $branch->id);
    $course = Course::create(['name' => 'Redes y Conectividad', 'duration_in_weeks' => 4, 'is_workshop' => false]);
    $classroom = Classroom::create(['name' => 'Lab Redes', 'branch_id' => $branch->id, 'capacity' => 20]);

    $response = $this->actingAs($secre)->post(route('admin.scheduled-courses.store'), [
        'branch_id' => $branch->id,
        'course_id' => $course->id,
        'classroom_id' => $classroom->id,
        'start_date' => '2026-11-01',
        'end_date' => '2026-11-30',
        'days' => ['viernes'],
        'start_time' => '15:00',
        'end_time' => '18:00',
    ]);

    $response->assertStatus(403);
    $this->assertDatabaseMissing('scheduled_courses', [
        'course_id' => $course->id,
    ]);
});

test('secretaria cannot update or delete scheduled course opening', function () {
    $branch = Branch::create(['name' => 'Sede Comas', 'code' => 'COM']);
    $secre = createStaffUser('secre_comas', 'secre', $branch->id);
    $course = Course::create(['name' => 'Mecánica de Motos', 'duration_in_weeks' => 6, 'is_workshop' => true]);
    $classroom = Classroom::create(['name' => 'Taller Mecánica', 'branch_id' => $branch->id, 'capacity' => 15]);

    $sc = ScheduledCourse::create([
        'branch_id' => $branch->id,
        'course_id' => $course->id,
        'start_date' => '2026-11-01',
        'end_date' => '2026-12-15',
    ]);

    // Intento de edición por secretaria
    $updateResponse = $this->actingAs($secre)->put(route('admin.scheduled-courses.update', $sc), [
        'branch_id' => $branch->id,
        'course_id' => $course->id,
        'classroom_id' => $classroom->id,
        'start_date' => '2026-11-05',
        'end_date' => '2026-12-20',
        'days' => ['sabado'],
        'start_time' => '09:00',
        'end_time' => '13:00',
    ]);
    $updateResponse->assertStatus(403);

    // Intento de eliminación por secretaria
    $deleteResponse = $this->actingAs($secre)->delete(route('admin.scheduled-courses.destroy', $sc));
    $deleteResponse->assertStatus(403);
    $this->assertDatabaseHas('scheduled_courses', ['id' => $sc->id]);
});

test('secretaria can enroll students in scheduled course of their branch', function () {
    $branch = Branch::create(['name' => 'Sede Comas', 'code' => 'COM']);
    $secre = createStaffUser('secre_comas', 'secre', $branch->id);
    $course = Course::create(['name' => 'Estética Facial', 'duration_in_weeks' => 4, 'is_workshop' => true]);

    $sc = ScheduledCourse::create([
        'branch_id' => $branch->id,
        'course_id' => $course->id,
        'start_date' => '2026-11-01',
        'end_date' => '2026-11-30',
    ]);

    $response = $this->actingAs($secre)->post(route('admin.enrollments.store'), [
        'scheduled_course_id' => $sc->id,
        'student_full_name' => 'Rosa Maria Benitez',
        'student_document' => '71234567',
        'enrollment_date' => Carbon::now('America/Lima')->toDateString(),
        'status' => EnrollmentStatus::ACTIVO->value,
        'notes' => 'Matrícula regular en secretaría',
    ]);

    $response->assertSessionHasNoErrors();
    $this->assertDatabaseHas('enrollments', [
        'scheduled_course_id' => $sc->id,
        'status' => EnrollmentStatus::ACTIVO->value,
    ]);

    $this->assertDatabaseHas('users', [
        'document' => '71234567',
        'first_name' => 'Rosa',
    ]);
});

test('cannot delete scheduled course with enrolled students', function () {
    $branch = Branch::create(['name' => 'Sede Central', 'code' => 'CEN']);
    $admin = createStaffUser('admin_user', 'admin', null);
    $course = Course::create(['name' => 'Electrónica Digital', 'duration_in_weeks' => 4, 'is_workshop' => false]);

    $sc = ScheduledCourse::create([
        'branch_id' => $branch->id,
        'course_id' => $course->id,
        'start_date' => '2026-11-01',
        'end_date' => '2026-11-30',
    ]);

    $userStudent = User::create([
        'first_name' => 'Carlos',
        'paternal_surname' => 'Alva',
        'document' => '72345678',
        'document_type' => DocumentType::DNI,
        'username' => 'calva',
        'password' => bcrypt('password'),
    ]);
    $student = Student::create(['user_id' => $userStudent->id]);

    Enrollment::create([
        'scheduled_course_id' => $sc->id,
        'student_id' => $student->id,
        'enrollment_date' => '2026-11-01',
        'status' => EnrollmentStatus::ACTIVO,
    ]);

    $response = $this->actingAs($admin)->delete(route('admin.scheduled-courses.destroy', $sc));

    $response->assertSessionHasErrors('error');
    $this->assertDatabaseHas('scheduled_courses', ['id' => $sc->id]);
});

test('can delete scheduled course when it has no enrollments', function () {
    $branch = Branch::create(['name' => 'Sede Central', 'code' => 'CEN']);
    $coord = createStaffUser('coord_central', 'coord', $branch->id);
    $course = Course::create(['name' => 'Curso Vacio', 'duration_in_weeks' => 2, 'is_workshop' => true]);

    $sc = ScheduledCourse::create([
        'branch_id' => $branch->id,
        'course_id' => $course->id,
        'start_date' => '2026-11-01',
        'end_date' => '2026-11-30',
    ]);

    $response = $this->actingAs($coord)->delete(route('admin.scheduled-courses.destroy', $sc));

    $response->assertSessionHasNoErrors();
    $this->assertSoftDeleted('scheduled_courses', ['id' => $sc->id]);
});

test('admin dashboard includes scheduled courses and enrollments', function () {
    $admin = createStaffUser('admin_dash', 'admin', null);
    $branch = Branch::create(['name' => 'Sede Central', 'code' => 'CEN']);
    $course = Course::create(['name' => 'Curso Dash', 'duration_in_weeks' => 2, 'is_workshop' => true]);

    ScheduledCourse::create([
        'branch_id' => $branch->id,
        'course_id' => $course->id,
        'start_date' => '2026-11-01',
        'end_date' => '2026-11-30',
    ]);

    $response = $this->actingAs($admin)->get(route('admin'));

    $response->assertOk();
    $response->assertInertia(fn ($page) => $page
        ->component('Admin/Index')
        ->has('scheduledCourses')
        ->has('enrollments')
    );
});

test('staff can search student by dni', function () {
    $admin = createStaffUser('admin_search', 'admin', null);
    $userStudent = User::create([
        'first_name' => 'Marcos',
        'paternal_surname' => 'Soto',
        'maternal_surname' => 'Perez',
        'document' => '74819203',
        'document_type' => DocumentType::DNI,
        'username' => 'msoto',
        'password' => bcrypt('password'),
    ]);

    $response = $this->actingAs($admin)->getJson(route('admin.students.search', ['document' => '74819203']));

    $response->assertOk();
    $response->assertJson([
        'found' => true,
        'document' => '74819203',
        'full_name' => 'Marcos Soto Perez',
        'first_name' => 'Marcos',
        'paternal_surname' => 'Soto',
        'maternal_surname' => 'Perez',
        'already_enrolled' => false,
        'enrolled_course_ids' => [],
    ]);
});

test('matriculas page includes careers list for enrollment flow', function () {
    $admin = createStaffUser('admin_matr', 'admin', null);
    Career::create(['name' => 'Gastronomia', 'description' => 'Alta cocina']);

    $response = $this->actingAs($admin)->get(route('admin.matriculas'));

    $response->assertOk();
    $response->assertInertia(fn ($page) => $page
        ->component('Admin/Matriculas')
        ->has('careers')
        ->where('careers.0.name', 'Gastronomia')
    );
});

test('only admin general can delete enrollment while coord and secre receive 403', function () {
    $branch = Branch::create(['name' => 'Sede Central', 'code' => 'CEN']);
    $admin = createStaffUser('admin_del_enr', 'admin', null);
    $coord = createStaffUser('coord_withdraw', 'coord', $branch->id);
    $secre = createStaffUser('secre_withdraw', 'secre', $branch->id);
    $course = Course::create(['name' => 'Curso Baja', 'duration_in_weeks' => 2, 'is_workshop' => true]);

    $sc = ScheduledCourse::create([
        'branch_id' => $branch->id,
        'course_id' => $course->id,
        'start_date' => '2026-11-01',
        'end_date' => '2026-11-30',
    ]);

    $userStudent = User::create([
        'first_name' => 'Pedro',
        'paternal_surname' => 'Navarro',
        'document' => '75619283',
        'document_type' => DocumentType::DNI,
        'username' => 'pnavarro',
        'password' => bcrypt('password'),
    ]);
    $student = Student::create(['user_id' => $userStudent->id]);

    $enrollment = Enrollment::create([
        'scheduled_course_id' => $sc->id,
        'student_id' => $student->id,
        'enrollment_date' => '2026-11-01',
        'status' => EnrollmentStatus::ACTIVO,
    ]);

    $this->actingAs($secre)->delete(route('admin.enrollments.destroy', $enrollment))->assertForbidden();
    $this->actingAs($coord)->delete(route('admin.enrollments.destroy', $enrollment))->assertForbidden();

    $response = $this->actingAs($admin)->delete(route('admin.enrollments.destroy', $enrollment));
    $response->assertSessionHasNoErrors();
    $this->assertSoftDeleted('enrollments', ['id' => $enrollment->id]);
});

test('scheduled course opening rejects empty or duplicate days', function () {
    $admin = createStaffUser('admin_day_test', 'admin', null);
    $branch = Branch::create(['name' => 'Sede Los Olivos', 'code' => 'LOS']);
    $course = Course::create(['name' => 'Marketing Digital', 'duration_in_weeks' => 4, 'is_workshop' => false]);
    $classroom = Classroom::create(['name' => 'Aula 301', 'branch_id' => $branch->id, 'capacity' => 25]);

    $this->actingAs($admin)->post(route('admin.scheduled-courses.store'), [
        'branch_id' => $branch->id,
        'course_id' => $course->id,
        'classroom_id' => $classroom->id,
        'start_date' => '2026-11-01',
        'days' => [],
        'start_time' => '18:00',
        'end_time' => '20:00',
    ])->assertSessionHasErrors(['days']);

    $this->actingAs($admin)->post(route('admin.scheduled-courses.store'), [
        'branch_id' => $branch->id,
        'course_id' => $course->id,
        'classroom_id' => $classroom->id,
        'start_date' => '2026-11-01',
        'days' => ['lunes', 'lunes'],
        'start_time' => '18:00',
        'end_time' => '20:00',
    ])->assertSessionHasErrors(['days.0', 'days.1']);
});

test('student registration parses Peruvian names and never assigns IISEP', function () {
    $branch = Branch::create(['name' => 'Sede Central', 'code' => 'CEN']);
    $admin = createStaffUser('admin_name_test', 'admin', null);
    $course = Course::create(['name' => 'Diseño Gráfico', 'duration_in_weeks' => 4, 'is_workshop' => false]);

    $sc = ScheduledCourse::create([
        'branch_id' => $branch->id,
        'course_id' => $course->id,
        'start_date' => '2026-11-01',
        'end_date' => '2026-11-30',
    ]);

    // Registro con formato con coma: "Apellidos, Nombres"
    $response1 = $this->actingAs($admin)->post(route('admin.enrollments.store'), [
        'scheduled_course_id' => $sc->id,
        'student_full_name' => 'Mendoza Salazar, Diego Alexander',
        'student_document' => '78912345',
        'enrollment_date' => '2026-11-01',
    ]);
    $response1->assertSessionHasNoErrors();

    $user1 = User::where('document', '78912345')->first();
    expect($user1)->not->toBeNull();
    expect($user1->first_name)->toBe('Diego Alexander');
    expect($user1->paternal_surname)->toBe('Mendoza');
    expect($user1->maternal_surname)->toBe('Salazar');
    expect($user1->full_name)->toBe('Diego Alexander Mendoza Salazar');
    expect($user1->full_name)->not->toContain('IISEP');

    // Intento de registro con un solo nombre sin apellido debe fallar validación (exige apellido)
    $response2 = $this->actingAs($admin)->post(route('admin.enrollments.store'), [
        'scheduled_course_id' => $sc->id,
        'student_full_name' => 'Carlos',
        'student_document' => '78912346',
        'enrollment_date' => '2026-11-01',
    ]);
    $response2->assertSessionHasErrors(['student_full_name']);
    $this->assertDatabaseMissing('users', ['document' => '78912346']);

    // Registro válido con "Nombres Apellidos" sin coma
    $response3 = $this->actingAs($admin)->post(route('admin.enrollments.store'), [
        'scheduled_course_id' => $sc->id,
        'student_full_name' => 'Carlos Ramos',
        'student_document' => '78912347',
        'enrollment_date' => '2026-11-01',
    ]);
    $response3->assertSessionHasNoErrors();

    $user3 = User::where('document', '78912347')->first();
    expect($user3)->not->toBeNull();
    expect($user3->first_name)->toBe('Carlos');
    expect($user3->paternal_surname)->toBe('Ramos');
    // Registro con campos separados: first_name, paternal_surname, maternal_surname
    $response4 = $this->actingAs($admin)->post(route('admin.enrollments.store'), [
        'scheduled_course_id' => $sc->id,
        'first_name' => 'Ana Lucía',
        'paternal_surname' => 'Castillo',
        'maternal_surname' => 'Vargas',
        'student_document' => '78912348',
        'enrollment_date' => '2026-11-01',
    ]);
    $response4->assertSessionHasNoErrors();

    $user4 = User::where('document', '78912348')->first();
    expect($user4)->not->toBeNull();
    expect($user4->first_name)->toBe('Ana Lucía');
    expect($user4->paternal_surname)->toBe('Castillo');
    expect($user4->maternal_surname)->toBe('Vargas');
    expect($user4->full_name)->toBe('Ana Lucía Castillo Vargas');

    // Falla si falta el apellido paterno en campos separados
    $response5 = $this->actingAs($admin)->post(route('admin.enrollments.store'), [
        'scheduled_course_id' => $sc->id,
        'first_name' => 'Luis',
        'paternal_surname' => '',
        'student_document' => '78912349',
        'enrollment_date' => '2026-11-01',
    ]);
    $response5->assertSessionHasErrors(['paternal_surname']);
});

test('staff from secretaria upwards can store student and guardian', function () {
    $branch = Branch::create(['name' => 'Sede Central', 'code' => 'CEN']);
    $secre = createStaffUser('secre_alumnos', 'secre', $branch->id);

    $response = $this->actingAs($secre)->post(route('admin.students.store'), [
        'first_name' => 'Renzo',
        'paternal_surname' => 'Palacios',
        'maternal_surname' => 'Rios',
        'document' => '71829304',
        'birth_date' => '2005-06-15',
        'phone' => '987123456',
        'email' => 'renzo@gmail.com',
        'has_guardian' => true,
        'guardian_first_name' => 'Elena',
        'guardian_paternal_surname' => 'Rios',
        'guardian_maternal_surname' => 'Mendoza',
        'guardian_document' => '08765432',
        'guardian_phone' => '912345678',
        'guardian_email' => 'elena@gmail.com',
    ]);

    $response->assertSessionHasNoErrors();

    $studentUser = User::where('document', '71829304')->first();
    expect($studentUser)->not->toBeNull();
    expect($studentUser->student)->not->toBeNull();

    $guardianUser = User::where('document', '08765432')->first();
    expect($guardianUser)->not->toBeNull();
    expect($guardianUser->student)->toBeNull();
    expect($studentUser->student->guardian_id)->toBe($guardianUser->id);
    expect($studentUser->student->guardian->full_name)->toBe('Elena Rios Mendoza');
});

test('staff can update student and guardian data', function () {
    $branch = Branch::create(['name' => 'Sede Central', 'code' => 'CEN']);
    $coord = createStaffUser('coord_alumnos', 'coord', $branch->id);

    $studentUser = User::create([
        'first_name' => 'Gabriel',
        'paternal_surname' => 'Cruz',
        'document' => '76543210',
        'document_type' => DocumentType::DNI,
        'username' => 'est_76543210',
        'password' => bcrypt('76543210'),
    ]);
    $student = Student::create(['user_id' => $studentUser->id]);

    $response = $this->actingAs($coord)->put(route('admin.students.update', $student), [
        'first_name' => 'Gabriel Alejandro',
        'paternal_surname' => 'Cruz',
        'maternal_surname' => 'Paredes',
        'document' => '76543210',
        'phone' => '999888777',
        'has_guardian' => true,
        'guardian_first_name' => 'Manuel',
        'guardian_paternal_surname' => 'Cruz',
        'guardian_document' => '10293847',
        'guardian_phone' => '944555666',
    ]);

    $response->assertSessionHasNoErrors();

    $studentUser->refresh();
    $student->refresh();

    expect($studentUser->first_name)->toBe('Gabriel Alejandro');
    expect($studentUser->maternal_surname)->toBe('Paredes');
    expect($studentUser->phone)->toBe('999888777');
    expect($student->guardian)->not->toBeNull();
    expect($student->guardian->first_name)->toBe('Manuel');
    expect($student->guardian->document)->toBe('10293847');
    expect($student->guardian->student)->toBeNull();
});

test('alumnos page returns students list with guardian and enrollments', function () {
    $admin = createStaffUser('admin_alumnos_list', 'admin', null);
    $userStudent = User::create([
        'first_name' => 'Fiorella',
        'paternal_surname' => 'Salazar',
        'document' => '72345678',
        'document_type' => DocumentType::DNI,
        'username' => 'est_72345678',
        'password' => bcrypt('password'),
    ]);
    $student = Student::create(['user_id' => $userStudent->id]);

    $response = $this->actingAs($admin)->get(route('admin.alumnos'));

    $response->assertOk();
    $response->assertInertia(fn ($page) => $page
        ->component('Admin/Matriculas')
        ->has('students')
        ->where('students.0.document', '72345678')
    );
});

test('guardian is saved in users without fake student row and blocks duplicate document registration', function () {
    $branch = Branch::create(['name' => 'Sede Central', 'code' => 'CEN']);
    $coord = createStaffUser('coord_guardian_test', 'coord', $branch->id);

    // 1. Registrar alumno con apoderado
    $this->actingAs($coord)->post(route('admin.students.store'), [
        'first_name' => 'Ana',
        'paternal_surname' => 'Perez',
        'document' => '71112222',
        'has_guardian' => true,
        'guardian_first_name' => 'Rosa',
        'guardian_paternal_surname' => 'Perez',
        'guardian_document' => '09998888',
    ])->assertSessionHasNoErrors();

    // El apoderado existe en users pero NO se le crea fila falsa en students
    $guardianUser = User::where('document', '09998888')->first();
    expect($guardianUser)->not->toBeNull();
    expect($guardianUser->student)->toBeNull();

    // 2. Intentar registrar a otra persona como alumno usando el DNI del apoderado
    $response = $this->actingAs($coord)->post(route('admin.students.store'), [
        'first_name' => 'Carlos',
        'paternal_surname' => 'Gomez',
        'document' => '09998888', // Mismo DNI del apoderado
    ]);

    $response->assertSessionHasErrors(['document']);
});

test('student cannot be their own guardian', function () {
    $branch = Branch::create(['name' => 'Sede Central', 'code' => 'CEN']);
    $coord = createStaffUser('coord_self_guardian', 'coord', $branch->id);

    $response = $this->actingAs($coord)->post(route('admin.students.store'), [
        'first_name' => 'Pedro',
        'paternal_surname' => 'Morales',
        'document' => '73334444',
        'has_guardian' => true,
        'guardian_first_name' => 'Pedro',
        'guardian_paternal_surname' => 'Morales',
        'guardian_document' => '73334444', // Mismo DNI
    ]);

    $response->assertSessionHasErrors(['guardian_document']);
});

test('can create and update a scheduled course with multiple days and auto-calculated end_date', function () {
    $admin = createStaffUser('admin_multiday', 'admin', null);
    $branch = Branch::create(['name' => 'Sede Comas', 'code' => 'COM']);
    $course = Course::create(['name' => 'Ofimática Intensiva', 'duration_in_weeks' => 6, 'is_workshop' => false]);
    $classroom = Classroom::create(['name' => 'Lab 1', 'branch_id' => $branch->id, 'capacity' => 25]);

    $this->actingAs($admin)->post(route('admin.scheduled-courses.store'), [
        'branch_id' => $branch->id,
        'course_id' => $course->id,
        'classroom_id' => $classroom->id,
        'start_date' => '2026-11-02',
        'days' => ['lunes', 'miercoles'],
        'start_time' => '18:00',
        'end_time' => '20:00',
    ])->assertSessionHasNoErrors();

    $sc = ScheduledCourse::where('course_id', $course->id)->firstOrFail();
    expect($sc->end_date->toDateString())->toBe('2026-12-14');
    expect($sc->schedules)->toHaveCount(2);

    $this->actingAs($admin)->put(route('admin.scheduled-courses.update', $sc), [
        'branch_id' => $branch->id,
        'course_id' => $course->id,
        'classroom_id' => $classroom->id,
        'start_date' => '2026-11-02',
        'days' => ['lunes', 'miercoles', 'viernes'],
        'start_time' => '18:00',
        'end_time' => '20:00',
    ])->assertSessionHasNoErrors();

    expect($sc->fresh()->schedules)->toHaveCount(3);
});

test('rejects classroom from another branch and rejects invalid time formats', function () {
    $admin = createStaffUser('admin_branch_room', 'admin', null);
    $branch1 = Branch::create(['name' => 'Sede 1', 'code' => 'S1']);
    $branch2 = Branch::create(['name' => 'Sede 2', 'code' => 'S2']);
    $course = Course::create(['name' => 'Diseño', 'duration_in_weeks' => 4, 'is_workshop' => true]);
    $roomBranch1 = Classroom::create(['name' => 'Aula S1', 'branch_id' => $branch1->id, 'capacity' => 20]);
    $roomBranch2 = Classroom::create(['name' => 'Aula S2', 'branch_id' => $branch2->id, 'capacity' => 20]);

    // Classroom from branch2 cannot be used in branch1
    $this->actingAs($admin)->post(route('admin.scheduled-courses.store'), [
        'branch_id' => $branch1->id,
        'course_id' => $course->id,
        'classroom_id' => $roomBranch2->id,
        'start_date' => '2026-11-01',
        'days' => ['lunes'],
        'start_time' => '09:00',
        'end_time' => '11:00',
    ])->assertSessionHasErrors('classroom_id');

    // Malformed time fails validation cleanly instead of throwing DB 500
    $this->actingAs($admin)->post(route('admin.scheduled-courses.store'), [
        'branch_id' => $branch1->id,
        'course_id' => $course->id,
        'classroom_id' => $roomBranch1->id,
        'start_date' => '2026-11-01',
        'days' => ['lunes'],
        'start_time' => 'no-es-hora',
        'end_time' => '25:99',
    ])->assertSessionHasErrors(['start_time', 'end_time']);
});

test('blocks classroom schedule overlap while allowing adjacent times and non-overlapping dates', function () {
    $admin = createStaffUser('admin_room_conflict', 'admin', null);
    $branch = Branch::create(['name' => 'Sede Comas', 'code' => 'COM']);
    $course1 = Course::create(['name' => 'Curso 1', 'duration_in_weeks' => 4, 'is_workshop' => false]);
    $course2 = Course::create(['name' => 'Curso 2', 'duration_in_weeks' => 4, 'is_workshop' => false]);
    $classroom = Classroom::create(['name' => 'Lab Comas', 'branch_id' => $branch->id, 'capacity' => 20]);

    $this->actingAs($admin)->post(route('admin.scheduled-courses.store'), [
        'branch_id' => $branch->id,
        'course_id' => $course1->id,
        'classroom_id' => $classroom->id,
        'start_date' => '2026-11-01',
        'days' => ['martes'],
        'start_time' => '08:00',
        'end_time' => '10:00',
    ])->assertSessionHasNoErrors();

    // Overlapping time on same classroom, day, and date range -> blocked
    $this->actingAs($admin)->post(route('admin.scheduled-courses.store'), [
        'branch_id' => $branch->id,
        'course_id' => $course2->id,
        'classroom_id' => $classroom->id,
        'start_date' => '2026-11-10',
        'days' => ['martes'],
        'start_time' => '09:30',
        'end_time' => '11:30',
    ])->assertSessionHasErrors('classroom_id');

    // Adjacent time (10:00 - 12:00) -> allowed
    $this->actingAs($admin)->post(route('admin.scheduled-courses.store'), [
        'branch_id' => $branch->id,
        'course_id' => $course2->id,
        'classroom_id' => $classroom->id,
        'start_date' => '2026-11-10',
        'days' => ['martes'],
        'start_time' => '10:00',
        'end_time' => '12:00',
    ])->assertSessionHasNoErrors();

    // Same time but after previous course ends (2026-12-01) -> allowed
    $this->actingAs($admin)->post(route('admin.scheduled-courses.store'), [
        'branch_id' => $branch->id,
        'course_id' => $course2->id,
        'classroom_id' => $classroom->id,
        'start_date' => '2026-12-01',
        'days' => ['martes'],
        'start_time' => '08:00',
        'end_time' => '10:00',
    ])->assertSessionHasNoErrors();
});

test('blocks teacher schedule overlap across branches', function () {
    $admin = createStaffUser('admin_teacher_conflict', 'admin', null);
    $branch1 = Branch::create(['name' => 'Sede Comas', 'code' => 'COM']);
    $branch2 = Branch::create(['name' => 'Sede Puente Piedra', 'code' => 'PUP']);
    $room1 = Classroom::create(['name' => 'Aula 1', 'branch_id' => $branch1->id, 'capacity' => 20]);
    $room2 = Classroom::create(['name' => 'Aula 2', 'branch_id' => $branch2->id, 'capacity' => 20]);
    $course = Course::create(['name' => 'Excel', 'duration_in_weeks' => 4, 'is_workshop' => false]);

    $teacherUser = User::create([
        'first_name' => 'Marco',
        'paternal_surname' => 'Rojas',
        'document' => '45123456',
        'document_type' => DocumentType::DNI,
        'username' => 'mrojas_doc',
        'password' => bcrypt('password'),
    ]);
    $teacher = Teacher::create(['user_id' => $teacherUser->id, 'specialty' => 'Ofimática']);

    $this->actingAs($admin)->post(route('admin.scheduled-courses.store'), [
        'branch_id' => $branch1->id,
        'course_id' => $course->id,
        'classroom_id' => $room1->id,
        'teacher_id' => $teacher->id,
        'start_date' => '2026-11-01',
        'days' => ['jueves'],
        'start_time' => '18:00',
        'end_time' => '20:00',
    ])->assertSessionHasNoErrors();

    // Same teacher in branch2 overlapping same day and time -> blocked
    $this->actingAs($admin)->post(route('admin.scheduled-courses.store'), [
        'branch_id' => $branch2->id,
        'course_id' => $course->id,
        'classroom_id' => $room2->id,
        'teacher_id' => $teacher->id,
        'start_date' => '2026-11-05',
        'days' => ['jueves'],
        'start_time' => '19:00',
        'end_time' => '21:00',
    ])->assertSessionHasErrors('teacher_id');
});

test('blocks changing branch, course, or shrinking to smaller classroom when enrollments exist', function () {
    $admin = createStaffUser('admin_upd_enrolled', 'admin', null);
    $branch1 = Branch::create(['name' => 'Sede 1', 'code' => 'S1']);
    $branch2 = Branch::create(['name' => 'Sede 2', 'code' => 'S2']);
    $bigRoom = Classroom::create(['name' => 'Aula Grande', 'branch_id' => $branch1->id, 'capacity' => 20]);
    $tinyRoom = Classroom::create(['name' => 'Aula Chica', 'branch_id' => $branch1->id, 'capacity' => 1]);
    $roomBranch2 = Classroom::create(['name' => 'Aula S2', 'branch_id' => $branch2->id, 'capacity' => 20]);
    $course1 = Course::create(['name' => 'Curso Original', 'duration_in_weeks' => 4, 'is_workshop' => false]);
    $course2 = Course::create(['name' => 'Otro Curso', 'duration_in_weeks' => 4, 'is_workshop' => false]);

    $sc = ScheduledCourse::create([
        'branch_id' => $branch1->id,
        'course_id' => $course1->id,
        'start_date' => '2026-11-01',
        'end_date' => '2026-11-29',
    ]);
    CourseSchedule::create([
        'scheduled_course_id' => $sc->id,
        'classroom_id' => $bigRoom->id,
        'day_of_week' => DayOfWeek::SABADO,
        'start_time' => '09:00:00',
        'end_time' => '12:00:00',
    ]);

    foreach (['76000001', '76000002'] as $idx => $dni) {
        $u = User::create([
            'first_name' => 'Alumno'.$idx,
            'paternal_surname' => 'Test',
            'document' => $dni,
            'document_type' => DocumentType::DNI,
            'username' => 'alu_upd_'.$idx,
            'password' => bcrypt('password'),
        ]);
        $st = Student::create(['user_id' => $u->id]);
        Enrollment::create([
            'scheduled_course_id' => $sc->id,
            'student_id' => $st->id,
            'enrollment_date' => '2026-11-01',
            'status' => EnrollmentStatus::ACTIVO,
        ]);
    }

    // Cannot change branch
    $this->actingAs($admin)->put(route('admin.scheduled-courses.update', $sc), [
        'branch_id' => $branch2->id,
        'course_id' => $course1->id,
        'classroom_id' => $roomBranch2->id,
        'start_date' => '2026-11-01',
        'days' => ['sabado'],
        'start_time' => '09:00',
        'end_time' => '12:00',
    ])->assertSessionHasErrors('branch_id');

    // Cannot change course
    $this->actingAs($admin)->put(route('admin.scheduled-courses.update', $sc), [
        'branch_id' => $branch1->id,
        'course_id' => $course2->id,
        'classroom_id' => $bigRoom->id,
        'start_date' => '2026-11-01',
        'days' => ['sabado'],
        'start_time' => '09:00',
        'end_time' => '12:00',
    ])->assertSessionHasErrors('course_id');

    // Cannot move to classroom with capacity < active enrollments (2 > 1)
    $this->actingAs($admin)->put(route('admin.scheduled-courses.update', $sc), [
        'branch_id' => $branch1->id,
        'course_id' => $course1->id,
        'classroom_id' => $tinyRoom->id,
        'start_date' => '2026-11-01',
        'days' => ['sabado'],
        'start_time' => '09:00',
        'end_time' => '12:00',
    ])->assertSessionHasErrors('classroom_id');
});

test('cannot delete scheduled course if it has attendance records', function () {
    $admin = createStaffUser('admin_del_att', 'admin', null);
    $branch = Branch::create(['name' => 'Sede Central', 'code' => 'CEN']);
    $course = Course::create(['name' => 'Taller Con Asistencia', 'duration_in_weeks' => 4, 'is_workshop' => true]);
    $sc = ScheduledCourse::create([
        'branch_id' => $branch->id,
        'course_id' => $course->id,
        'start_date' => '2026-11-01',
        'end_date' => '2026-11-29',
    ]);
    $u = User::create([
        'first_name' => 'Maria',
        'paternal_surname' => 'Diaz',
        'document' => '76554433',
        'document_type' => DocumentType::DNI,
        'username' => 'mdiaz_att',
        'password' => bcrypt('password'),
    ]);
    $st = Student::create(['user_id' => $u->id]);
    Attendance::create([
        'scheduled_course_id' => $sc->id,
        'student_id' => $st->id,
        'date' => '2026-11-05',
        'status' => AttendanceStatus::PRESENTE,
    ]);

    $this->actingAs($admin)->delete(route('admin.scheduled-courses.destroy', $sc))
        ->assertSessionHasErrors('error');
    $this->assertDatabaseHas('scheduled_courses', ['id' => $sc->id, 'deleted_at' => null]);
});

test('non-staff cannot access matriculas and branch staff only sees students of their branch', function () {
    $branch1 = Branch::create(['name' => 'Sede Comas', 'code' => 'COM']);
    $branch2 = Branch::create(['name' => 'Sede Puente Piedra', 'code' => 'PUP']);
    $secre1 = createStaffUser('secre_b1_scope', 'secre', $branch1->id);
    $course = Course::create(['name' => 'Ofimática', 'duration_in_weeks' => 4, 'is_workshop' => false]);

    $sc1 = ScheduledCourse::create(['branch_id' => $branch1->id, 'course_id' => $course->id, 'start_date' => '2026-11-01', 'end_date' => '2026-11-29']);
    $sc2 = ScheduledCourse::create(['branch_id' => $branch2->id, 'course_id' => $course->id, 'start_date' => '2026-11-01', 'end_date' => '2026-11-29']);

    $u1 = User::create(['first_name' => 'Alumno', 'paternal_surname' => 'Comas', 'document' => '77111111', 'document_type' => DocumentType::DNI, 'username' => 'alu_comas', 'password' => bcrypt('password')]);
    $u2 = User::create(['first_name' => 'Alumno', 'paternal_surname' => 'Puente', 'document' => '77222222', 'document_type' => DocumentType::DNI, 'username' => 'alu_puente', 'password' => bcrypt('password')]);
    $st1 = Student::create(['user_id' => $u1->id]);
    $st2 = Student::create(['user_id' => $u2->id]);

    Enrollment::create(['scheduled_course_id' => $sc1->id, 'student_id' => $st1->id, 'enrollment_date' => '2026-11-01', 'status' => EnrollmentStatus::ACTIVO]);
    Enrollment::create(['scheduled_course_id' => $sc2->id, 'student_id' => $st2->id, 'enrollment_date' => '2026-11-01', 'status' => EnrollmentStatus::ACTIVO]);

    // Non-staff receives 403
    $this->actingAs($u1)->get(route('admin.matriculas'))->assertForbidden();
    $this->actingAs($u1)->get(route('admin.alumnos'))->assertForbidden();

    // Branch 1 staff only sees st1, not st2
    $this->actingAs($secre1)->get(route('admin.matriculas'))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->has('students', 1)
            ->where('students.0.document', '77111111')
            ->has('enrollments', 1)
        );
});

test('enrollment persists notes, enforces classroom capacity, and allows clean re-enrollment after retirado or anulado', function () {
    $branch = Branch::create(['name' => 'Sede Comas', 'code' => 'COM']);
    $admin = createStaffUser('admin_enr_full', 'admin', null);
    $course = Course::create(['name' => 'Pastelería', 'duration_in_weeks' => 4, 'is_workshop' => true]);
    $room = Classroom::create(['name' => 'Taller Cocina', 'branch_id' => $branch->id, 'capacity' => 1]);
    $sc = ScheduledCourse::create(['branch_id' => $branch->id, 'course_id' => $course->id, 'start_date' => '2026-11-01', 'end_date' => '2026-11-29']);
    CourseSchedule::create([
        'scheduled_course_id' => $sc->id,
        'classroom_id' => $room->id,
        'day_of_week' => DayOfWeek::SABADO,
        'start_time' => '09:00:00',
        'end_time' => '12:00:00',
    ]);

    // Missing scheduled_course_id returns validation error, not 404
    $this->actingAs($admin)->post(route('admin.enrollments.store'), [
        'scheduled_course_id' => 999999,
        'student_document' => '78000001',
        'student_full_name' => 'Juan Perez',
    ])->assertSessionHasErrors('scheduled_course_id');

    // First student enrolls with notes and CE document_type
    $this->actingAs($admin)->post(route('admin.enrollments.store'), [
        'scheduled_course_id' => $sc->id,
        'student_document' => '001234567',
        'document_type' => DocumentType::CE->value,
        'first_name' => 'Juan',
        'paternal_surname' => 'Perez',
        'status' => EnrollmentStatus::ACTIVO->value,
        'notes' => 'Beca parcial aprobada',
    ])->assertSessionHasNoErrors();

    $enrollment = Enrollment::where('scheduled_course_id', $sc->id)->firstOrFail();
    expect($enrollment->notes)->toBe('Beca parcial aprobada');
    expect($enrollment->student->user->document_type)->toBe(DocumentType::CE);

    // Second student blocked by classroom capacity (1/1 full)
    $this->actingAs($admin)->post(route('admin.enrollments.store'), [
        'scheduled_course_id' => $sc->id,
        'student_document' => '78000002',
        'first_name' => 'Maria',
        'paternal_surname' => 'Lopez',
        'status' => EnrollmentStatus::ACTIVO->value,
    ])->assertSessionHasErrors('scheduled_course_id');

    // Mark first student retirado with updated notes
    $this->actingAs($admin)->put(route('admin.enrollments.status', $enrollment), [
        'status' => EnrollmentStatus::RETIRADO->value,
        'notes' => 'Retiro por viaje',
    ])->assertSessionHasNoErrors();
    expect($enrollment->fresh()->status)->toBe(EnrollmentStatus::RETIRADO);
    expect($enrollment->fresh()->notes)->toBe('Retiro por viaje');

    // Re-enrolling the same withdrawn student succeeds cleanly without SQL 500
    $this->actingAs($admin)->post(route('admin.enrollments.store'), [
        'scheduled_course_id' => $sc->id,
        'student_document' => '001234567',
        'status' => EnrollmentStatus::ACTIVO->value,
        'notes' => 'Reingreso autorizado',
    ])->assertSessionHasNoErrors();
    expect($enrollment->fresh()->status)->toBe(EnrollmentStatus::ACTIVO);
    expect($enrollment->fresh()->notes)->toBe('Reingreso autorizado');
});

test('enrollment guardian does not overwrite existing user data and does not create fake student row', function () {
    $branch = Branch::create(['name' => 'Sede Comas', 'code' => 'COM']);
    $admin = createStaffUser('admin_guard_safe', 'admin', null);
    $existingTeacherOrStaff = User::create([
        'first_name' => 'Carlos',
        'paternal_surname' => 'Director',
        'document' => '40001122',
        'document_type' => DocumentType::DNI,
        'username' => 'cdirector_existing',
        'password' => bcrypt('password'),
    ]);
    $course = Course::create(['name' => 'Inglés', 'duration_in_weeks' => 4, 'is_workshop' => true]);
    $sc = ScheduledCourse::create(['branch_id' => $branch->id, 'course_id' => $course->id, 'start_date' => '2026-11-01', 'end_date' => '2026-11-29']);

    // 1. Existing user linked as guardian: identity NOT overwritten, NOT turned into Student
    $this->actingAs($admin)->post(route('admin.enrollments.store'), [
        'scheduled_course_id' => $sc->id,
        'student_document' => '78111222',
        'first_name' => 'Mateo',
        'paternal_surname' => 'Director',
        'has_guardian' => true,
        'guardian_document' => '40001122',
        'guardian_first_name' => 'NOMBRE_HACKEADO',
        'guardian_paternal_surname' => 'APELLIDO_HACKEADO',
    ])->assertSessionHasNoErrors();

    $existingTeacherOrStaff->refresh();
    expect($existingTeacherOrStaff->first_name)->toBe('Carlos');
    expect($existingTeacherOrStaff->paternal_surname)->toBe('Director');
    expect($existingTeacherOrStaff->student)->toBeNull();

    // 2. New guardian created in users ONLY, NOT in students
    $this->actingAs($admin)->post(route('admin.enrollments.store'), [
        'scheduled_course_id' => $sc->id,
        'student_document' => '78333444',
        'first_name' => 'Sofia',
        'paternal_surname' => 'Ramos',
        'has_guardian' => true,
        'guardian_document' => '40998877',
        'guardian_first_name' => 'Elena',
        'guardian_paternal_surname' => 'Ramos',
    ])->assertSessionHasNoErrors();

    $newGuardian = User::where('document', '40998877')->first();
    expect($newGuardian)->not->toBeNull();
    expect($newGuardian->student)->toBeNull();
});

test('enrollment status hierarchy enforces secre, coord, and admin levels', function () {
    $branch = Branch::create(['name' => 'Sede Comas', 'code' => 'COM']);
    $admin = createStaffUser('admin_hier', 'admin', null);
    $coord = createStaffUser('coord_hier', 'coord', $branch->id);
    $secre = createStaffUser('secre_hier', 'secre', $branch->id);
    $course = Course::create(['name' => 'Computación', 'duration_in_weeks' => 4, 'is_workshop' => false]);
    $sc = ScheduledCourse::create(['branch_id' => $branch->id, 'course_id' => $course->id, 'start_date' => '2026-11-01', 'end_date' => '2026-11-29']);

    // Secre cannot create directly as convalidado or anulado
    $this->actingAs($secre)->post(route('admin.enrollments.store'), [
        'scheduled_course_id' => $sc->id,
        'student_document' => '78555666',
        'first_name' => 'Diego',
        'paternal_surname' => 'Vega',
        'status' => EnrollmentStatus::CONVALIDADO->value,
    ])->assertForbidden();

    // Secre can create as preinscrito and move to activo
    $this->actingAs($secre)->post(route('admin.enrollments.store'), [
        'scheduled_course_id' => $sc->id,
        'student_document' => '78555666',
        'first_name' => 'Diego',
        'paternal_surname' => 'Vega',
        'status' => EnrollmentStatus::PREINSCRITO->value,
    ])->assertSessionHasNoErrors();

    $enrollment = Enrollment::where('scheduled_course_id', $sc->id)->firstOrFail();

    $this->actingAs($secre)->put(route('admin.enrollments.status', $enrollment), [
        'status' => EnrollmentStatus::ACTIVO->value,
    ])->assertSessionHasNoErrors();

    // Secre cannot set convalidado, retirado, completado, or anulado
    foreach ([EnrollmentStatus::CONVALIDADO, EnrollmentStatus::RETIRADO, EnrollmentStatus::COMPLETADO, EnrollmentStatus::ANULADO] as $forbiddenStatus) {
        $this->actingAs($secre)->put(route('admin.enrollments.status', $enrollment), [
            'status' => $forbiddenStatus->value,
        ])->assertForbidden();
    }

    // Coord can set convalidado/retirado/completado, but NOT anulado
    $this->actingAs($coord)->put(route('admin.enrollments.status', $enrollment), [
        'status' => EnrollmentStatus::CONVALIDADO->value,
        'notes' => 'Resolución 045-2026',
    ])->assertSessionHasNoErrors();
    expect($enrollment->fresh()->status)->toBe(EnrollmentStatus::CONVALIDADO);
    expect($enrollment->fresh()->notes)->toBe('Resolución 045-2026');

    $this->actingAs($coord)->put(route('admin.enrollments.status', $enrollment), [
        'status' => EnrollmentStatus::ANULADO->value,
    ])->assertForbidden();

    // Admin can set anulado
    $this->actingAs($admin)->put(route('admin.enrollments.status', $enrollment), [
        'status' => EnrollmentStatus::ANULADO->value,
        'notes' => 'Anulado por Dirección',
    ])->assertSessionHasNoErrors();
    expect($enrollment->fresh()->status)->toBe(EnrollmentStatus::ANULADO);
});

test('cannot delete enrollment if student already has attendance records in that scheduled course', function () {
    $branch = Branch::create(['name' => 'Sede Central', 'code' => 'CEN']);
    $admin = createStaffUser('admin_del_enr_att', 'admin', null);
    $course = Course::create(['name' => 'Cocina', 'duration_in_weeks' => 4, 'is_workshop' => true]);
    $sc = ScheduledCourse::create(['branch_id' => $branch->id, 'course_id' => $course->id, 'start_date' => '2026-11-01', 'end_date' => '2026-11-29']);

    $u = User::create(['first_name' => 'Lucia', 'paternal_surname' => 'Mendez', 'document' => '78999000', 'document_type' => DocumentType::DNI, 'username' => 'lmendez_att', 'password' => bcrypt('password')]);
    $st = Student::create(['user_id' => $u->id]);
    $enr = Enrollment::create(['scheduled_course_id' => $sc->id, 'student_id' => $st->id, 'enrollment_date' => '2026-11-01', 'status' => EnrollmentStatus::ACTIVO]);

    Attendance::create([
        'scheduled_course_id' => $sc->id,
        'student_id' => $st->id,
        'date' => '2026-11-05',
        'status' => AttendanceStatus::PRESENTE,
    ]);

    $this->actingAs($admin)->delete(route('admin.enrollments.destroy', $enr))
        ->assertSessionHasErrors('error');
    $this->assertDatabaseHas('enrollments', ['id' => $enr->id, 'deleted_at' => null]);
});

test('buscar-dni is unified under /admin/alumnos, blocks non-staff, and never mutates the database', function () {
    $admin = createStaffUser('admin_buscar_nomut', 'admin', null);
    $nonStaff = User::create([
        'first_name' => 'Alumno',
        'paternal_surname' => 'Curioso',
        'document' => '79111222',
        'document_type' => DocumentType::DNI,
        'username' => 'alu_curioso',
        'password' => bcrypt('password'),
    ]);

    expect(route('admin.students.search'))->toContain('/admin/alumnos/buscar-dni');

    // Non-staff gets 403
    $this->actingAs($nonStaff)
        ->getJson(route('admin.students.search', ['document' => $admin->document]))
        ->assertForbidden();

    // Staff searching Admin's DNI returns found=true WITHOUT creating a Student record for Admin
    $this->actingAs($admin)
        ->getJson(route('admin.students.search', ['document' => $admin->document]))
        ->assertOk()
        ->assertJson([
            'found' => true,
            'document' => $admin->document,
            'document_type' => DocumentType::DNI->value,
            'already_enrolled' => false,
        ]);

    expect($admin->fresh()->student)->toBeNull();
});

test('storeStudent blocks recepcion, prevents orphan user on guardian error, supports CE, and protects existing guardian user', function () {
    $branch = Branch::create(['name' => 'Sede Comas', 'code' => 'COM']);
    $recep = createStaffUser('recep_no_stu', 'recep', $branch->id);
    $secre = createStaffUser('secre_stu_ok', 'secre', $branch->id);
    $existingStaff = createStaffUser('coord_guard_intact', 'coord', $branch->id);

    // Nivel 1 (Recepción) gets 403
    $this->actingAs($recep)->post(route('admin.students.store'), [
        'first_name' => 'No',
        'paternal_surname' => 'Permitido',
        'document' => '79222333',
    ])->assertForbidden();

    // Guardian validation error must NOT leave orphan User in DB
    $this->actingAs($secre)->post(route('admin.students.store'), [
        'first_name' => 'Huerfano',
        'paternal_surname' => 'Prevent',
        'document' => '79333444',
        'has_guardian' => true,
        'guardian_document' => '41234567',
        'guardian_first_name' => '',
        'guardian_paternal_surname' => '',
    ])->assertSessionHasErrors('guardian_first_name');
    expect(User::where('document', '79333444')->exists())->toBeFalse();

    // Supports CE document_type and links existing user as guardian without overwriting their name
    $this->actingAs($secre)->post(route('admin.students.store'), [
        'first_name' => 'Andrea',
        'paternal_surname' => 'Rojas',
        'document_type' => DocumentType::CE->value,
        'document' => 'CE00998877',
        'has_guardian' => true,
        'guardian_document' => $existingStaff->document,
        'guardian_first_name' => 'SOBREESCRITO',
        'guardian_paternal_surname' => 'HACKEADO',
    ])->assertSessionHasNoErrors();

    $createdUser = User::where('document', 'CE00998877')->firstOrFail();
    expect($createdUser->document_type)->toBe(DocumentType::CE);
    expect($createdUser->student->guardian_id)->toBe($existingStaff->id);
    expect($existingStaff->fresh()->first_name)->toBe('coord_guard_intact');
    expect($existingStaff->fresh()->student)->toBeNull();
});

test('updateStudent blocks recepcion and cross-branch IDOR, and syncs auto username when document changes', function () {
    $branch1 = Branch::create(['name' => 'Sede 1', 'code' => 'S1']);
    $branch2 = Branch::create(['name' => 'Sede 2', 'code' => 'S2']);
    $recep1 = createStaffUser('recep_upd_b1', 'recep', $branch1->id);
    $secre1 = createStaffUser('secre_upd_b1', 'secre', $branch1->id);
    $secre2 = createStaffUser('secre_upd_b2', 'secre', $branch2->id);
    $course = Course::create(['name' => 'Excel', 'duration_in_weeks' => 4, 'is_workshop' => false]);
    $sc2 = ScheduledCourse::create(['branch_id' => $branch2->id, 'course_id' => $course->id, 'start_date' => '2026-11-01', 'end_date' => '2026-11-29']);

    $userB2 = User::create([
        'first_name' => 'Elena',
        'paternal_surname' => 'Castro',
        'document' => '79444555',
        'document_type' => DocumentType::DNI,
        'username' => 'est_79444555',
        'password' => bcrypt('password'),
    ]);
    $studentB2 = Student::create(['user_id' => $userB2->id]);
    Enrollment::create([
        'scheduled_course_id' => $sc2->id,
        'student_id' => $studentB2->id,
        'enrollment_date' => '2026-11-01',
        'status' => EnrollmentStatus::ACTIVO,
    ]);

    // Recepción gets 403
    $this->actingAs($recep1)->put(route('admin.students.update', $studentB2), [
        'first_name' => 'Elena',
        'paternal_surname' => 'Castro',
        'document' => '79444555',
    ])->assertForbidden();

    // Branch 1 staff cannot edit a student enrolled exclusively in Branch 2 (IDOR blocked)
    $this->actingAs($secre1)->put(route('admin.students.update', $studentB2), [
        'first_name' => 'Hack',
        'paternal_surname' => 'IDOR',
        'document' => '79444555',
    ])->assertForbidden();

    // Branch 2 staff CAN edit studentB2 and changing DNI syncs auto-generated username
    $this->actingAs($secre2)->put(route('admin.students.update', $studentB2), [
        'first_name' => 'Elena Maria',
        'paternal_surname' => 'Castro',
        'document' => '79444666',
    ])->assertSessionHasNoErrors();

    $userB2->refresh();
    expect($userB2->document)->toBe('79444666');
    expect($userB2->username)->toBe('est_79444666');
});
