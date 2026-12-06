<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\Enums\DayOfWeek;
use App\Enums\DocumentType;
use App\Models\Branch;
use App\Models\Classroom;
use App\Models\Course;
use App\Models\CourseSchedule;
use App\Models\ScheduledCourse;
use App\Models\Staff;
use App\Models\Student;
use App\Models\Teacher;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Hash;

uses(RefreshDatabase::class);

function makeTeacherTestStaff(string $username, string $position, ?int $branchId): User
{
    $user = User::create([
        'first_name' => ucfirst($username),
        'paternal_surname' => 'Staff',
        'maternal_surname' => 'Test',
        'document' => (string) random_int(10000000, 99999999),
        'document_type' => DocumentType::DNI,
        'username' => $username,
        'password' => 'password',
    ]);

    Staff::create([
        'user_id' => $user->id,
        'position' => $position,
        'branch_id' => $branchId,
    ]);

    return $user;
}

function makeTeacherRecord(string $firstName, string $surname, string $document, ?string $specialty = null): Teacher
{
    $user = User::create([
        'first_name' => $firstName,
        'paternal_surname' => $surname,
        'maternal_surname' => 'Doc',
        'document' => $document,
        'document_type' => DocumentType::DNI,
        'email' => strtolower($firstName).'.'.$document.'@iisep.edu.pe',
        'username' => 'doc_'.$document,
        'password' => 'docente123',
    ]);

    return Teacher::create([
        'user_id' => $user->id,
        'specialty' => $specialty,
    ]);
}

test('teachers index and show enforce staff access, support search, pagination, and inactive filtering', function () {
    Carbon::setTestNow(Carbon::create(2026, 12, 6, 10, 0, 0, 'America/Lima'));

    try {
        $branch = Branch::create(['name' => 'Sede Comas', 'code' => 'COM', 'is_active' => true]);
        $admin = makeTeacherTestStaff('t_admin_idx', 'admin', null);
        $recep = makeTeacherTestStaff('t_recep_idx', 'recep', $branch->id);

        $nonStaff = User::create([
            'first_name' => 'Alumno',
            'paternal_surname' => 'Libre',
            'document' => '75000001',
            'document_type' => DocumentType::DNI,
            'username' => 'alu_t_idx',
            'password' => 'password',
        ]);

        $t1 = makeTeacherRecord('Marco', 'Rojas', '41111111', 'Soporte Técnico y Redes');
        $t2 = makeTeacherRecord('Lucia', 'Vega', '42222222', 'Gastronomía Internacional');
        $tInactive = makeTeacherRecord('Pedro', 'Inactivo', '43333333', 'Barbería');
        $tInactive->delete();

        $course = Course::create(['name' => 'Redes LAN', 'duration_in_weeks' => 4, 'is_workshop' => false]);
        $room = Classroom::create(['branch_id' => $branch->id, 'name' => 'Lab 1', 'capacity' => 20]);
        $sc = ScheduledCourse::create([
            'branch_id' => $branch->id,
            'course_id' => $course->id,
            'teacher_id' => $t1->id,
            'start_date' => '2026-12-01',
            'end_date' => '2026-12-28',
        ]);
        CourseSchedule::create([
            'scheduled_course_id' => $sc->id,
            'classroom_id' => $room->id,
            'day_of_week' => DayOfWeek::LUNES,
            'start_time' => '09:00:00',
            'end_time' => '12:00:00',
        ]);

        // Unauthenticated without Accept header still gets 401 JSON
        $this->get('/api/admin/docentes')
            ->assertUnauthorized()
            ->assertHeader('content-type', 'application/json');

        // Non-staff gets 403
        $this->actingAs($nonStaff)
            ->getJson(route('api.admin.teachers.index'))
            ->assertForbidden();

        // Nivel 1 (recep) can list active teachers
        $this->actingAs($recep)
            ->getJson(route('api.admin.teachers.index'))
            ->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.id', $t1->id)
            ->assertJsonPath('data.0.active_courses_count', 1);

        // Search by specialty
        $this->actingAs($recep)
            ->getJson(route('api.admin.teachers.index', ['search' => 'Gastronomía']))
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $t2->id);

        // Pagination
        $this->actingAs($admin)
            ->getJson(route('api.admin.teachers.index', ['per_page' => 1]))
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('meta.total', 2)
            ->assertJsonPath('meta.last_page', 2);

        // Non-admin cannot request include_inactive
        $this->actingAs($recep)
            ->getJson(route('api.admin.teachers.index', ['include_inactive' => 1]))
            ->assertForbidden();

        // Admin can request include_inactive
        $this->actingAs($admin)
            ->getJson(route('api.admin.teachers.index', ['include_inactive' => 1]))
            ->assertOk()
            ->assertJsonCount(3, 'data');

        // Show returns lean scheduled_courses + schedules
        $this->actingAs($recep)
            ->getJson(route('api.admin.teachers.show', $t1))
            ->assertOk()
            ->assertJsonPath('data.id', $t1->id)
            ->assertJsonPath('data.active_courses_count', 1)
            ->assertJsonCount(1, 'data.scheduled_courses')
            ->assertJsonPath('data.scheduled_courses.0.course_name', 'Redes LAN')
            ->assertJsonPath('data.scheduled_courses.0.schedules.0.classroom_name', 'Lab 1');
    } finally {
        Carbon::setTestNow();
    }
});

test('coord and admin can create new teachers with default or custom credentials and secre or recep are blocked', function () {
    $branch = Branch::create(['name' => 'Sede Comas', 'code' => 'COM', 'is_active' => true]);
    $coord = makeTeacherTestStaff('t_coord_store', 'coord', $branch->id);
    $secre = makeTeacherTestStaff('t_secre_store', 'secre', $branch->id);
    $recep = makeTeacherTestStaff('t_recep_store', 'recep', $branch->id);

    // Secre & Recep blocked with 403
    $this->actingAs($secre)
        ->postJson(route('api.admin.teachers.store'), [
            'first_name' => 'No',
            'paternal_surname' => 'Permitido',
            'document' => '44000001',
        ])
        ->assertForbidden();

    $this->actingAs($recep)
        ->postJson(route('api.admin.teachers.store'), [
            'first_name' => 'No',
            'paternal_surname' => 'Permitido',
            'document' => '44000002',
        ])
        ->assertForbidden();

    // Coord creates teacher with auto-generated username & password = document
    $response = $this->actingAs($coord)
        ->postJson(route('api.admin.teachers.store'), [
            'first_name' => 'Roberto',
            'paternal_surname' => 'Huaman',
            'maternal_surname' => 'Rios',
            'document_type' => 'dni',
            'document' => '45123456',
            'email' => 'roberto@iisep.edu.pe',
            'phone' => '999888777',
            'specialty' => 'Logística y Almacenes',
        ])
        ->assertCreated()
        ->assertJsonPath('linked_existing_user', false)
        ->assertJsonPath('data.username', 'doc_45123456')
        ->assertJsonPath('data.specialty', 'Logística y Almacenes');

    $createdUser = User::where('document', '45123456')->firstOrFail();
    expect(Hash::check('45123456', $createdUser->password))->toBeTrue();

    // Creating teacher with CE document and custom credentials
    $this->actingAs($coord)
        ->postJson(route('api.admin.teachers.store'), [
            'first_name' => 'Elena',
            'paternal_surname' => 'Silva',
            'document_type' => 'ce',
            'document' => 'CE-00998877',
            'username' => 'esilva_doc',
            'password' => 'secreto123',
            'specialty' => 'Estética',
        ])
        ->assertCreated()
        ->assertJsonPath('data.document_type', 'ce')
        ->assertJsonPath('data.username', 'esilva_doc');

    $ceUser = User::where('username', 'esilva_doc')->firstOrFail();
    expect(Hash::check('secreto123', $ceUser->password))->toBeTrue();

    // Duplicate teacher document rejected with 422
    $this->actingAs($coord)
        ->postJson(route('api.admin.teachers.store'), [
            'first_name' => 'Duplicado',
            'paternal_surname' => 'Test',
            'document' => '45123456',
        ])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['document']);
});

test('store links existing user as teacher without overwriting credentials or identity', function () {
    $admin = makeTeacherTestStaff('t_admin_link', 'admin', null);

    $existingUser = User::create([
        'first_name' => 'Carlos Original',
        'paternal_surname' => 'Gomez',
        'maternal_surname' => 'Paredes',
        'document' => '46112233',
        'document_type' => DocumentType::DNI,
        'username' => 'cgomez_orig',
        'password' => 'claveOriginal123',
    ]);
    Student::create(['user_id' => $existingUser->id]);

    // Link existing user sending only document and specialty
    $this->actingAs($admin)
        ->postJson(route('api.admin.teachers.store'), [
            'document_type' => 'dni',
            'document' => '46112233',
            'specialty' => 'Barbería Profesional',
        ])
        ->assertCreated()
        ->assertJsonPath('linked_existing_user', true)
        ->assertJsonPath('data.user_id', $existingUser->id)
        ->assertJsonPath('data.username', 'cgomez_orig')
        ->assertJsonPath('data.first_name', 'Carlos Original')
        ->assertJsonPath('data.specialty', 'Barbería Profesional');

    $existingUser->refresh();
    expect($existingUser->first_name)->toBe('Carlos Original')
        ->and($existingUser->username)->toBe('cgomez_orig')
        ->and(Hash::check('claveOriginal123', $existingUser->password))->toBeTrue();
});

test('update modifies teacher profile, syncs auto username, validates uniqueness, and prevents privilege escalation', function () {
    $branch = Branch::create(['name' => 'Sede Comas', 'code' => 'COM', 'is_active' => true]);
    $admin = makeTeacherTestStaff('t_admin_upd', 'admin', null);
    $coord = makeTeacherTestStaff('t_coord_upd', 'coord', $branch->id);
    $secre = makeTeacherTestStaff('t_secre_upd', 'secre', $branch->id);

    $teacher = makeTeacherRecord('Patricia', 'Navarro', '47111111', 'Estética');
    $otherTeacher = makeTeacherRecord('Luis', 'Castro', '47222222', 'Cocina');

    // Secre gets 403
    $this->actingAs($secre)
        ->putJson(route('api.admin.teachers.update', $teacher), [
            'first_name' => 'Patricia',
            'paternal_surname' => 'Navarro',
            'document' => '47111111',
        ])
        ->assertForbidden();

    // Coord updates teacher + document -> auto username doc_47111111 syncs to doc_47999999
    $this->actingAs($coord)
        ->putJson(route('api.admin.teachers.update', $teacher), [
            'first_name' => 'Patricia Maria',
            'paternal_surname' => 'Navarro',
            'maternal_surname' => 'Meza',
            'document_type' => 'dni',
            'document' => '47999999',
            'specialty' => 'Cosmetología Avanzada',
            'password' => 'nuevaClave123',
        ])
        ->assertOk()
        ->assertJsonPath('data.first_name', 'Patricia Maria')
        ->assertJsonPath('data.document', '47999999')
        ->assertJsonPath('data.username', 'doc_47999999')
        ->assertJsonPath('data.specialty', 'Cosmetología Avanzada');

    expect(Hash::check('nuevaClave123', $teacher->user->fresh()->password))->toBeTrue();

    // Duplicate document of another user -> 422
    $this->actingAs($coord)
        ->putJson(route('api.admin.teachers.update', $teacher), [
            'first_name' => 'Patricia',
            'paternal_surname' => 'Navarro',
            'document' => $otherTeacher->user->document,
        ])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['document']);

    // Anti-escalation: if Admin is also a Teacher, Coord cannot edit them (403)
    $adminTeacher = Teacher::create([
        'user_id' => $admin->id,
        'specialty' => 'Gestión Educativa',
    ]);

    $this->actingAs($coord)
        ->putJson(route('api.admin.teachers.update', $adminTeacher), [
            'first_name' => 'Intento',
            'paternal_surname' => 'Hack',
            'document' => $admin->document,
        ])
        ->assertForbidden();

    // Admin can edit themselves
    $this->actingAs($admin)
        ->putJson(route('api.admin.teachers.update', $adminTeacher), [
            'first_name' => $admin->first_name,
            'paternal_surname' => $admin->paternal_surname,
            'document' => $admin->document,
            'specialty' => 'Dirección Académica',
        ])
        ->assertOk()
        ->assertJsonPath('data.specialty', 'Dirección Académica');
});

test('only admin can soft-delete and restore teachers, blocking delete when active courses exist', function () {
    Carbon::setTestNow(Carbon::create(2026, 12, 6, 12, 0, 0, 'America/Lima'));

    try {
        $branch = Branch::create(['name' => 'Sede Comas', 'code' => 'COM', 'is_active' => true]);
        $admin = makeTeacherTestStaff('t_admin_del', 'admin', null);
        $coord = makeTeacherTestStaff('t_coord_del', 'coord', $branch->id);

        $teacherActiveCourse = makeTeacherRecord('Doc', 'Vigente', '48111111', 'Excel');
        $teacherPastOnly = makeTeacherRecord('Doc', 'Historico', '48222222', 'Word');
        Student::create(['user_id' => $teacherPastOnly->user_id]);

        $course = Course::create(['name' => 'Excel Pro', 'duration_in_weeks' => 4, 'is_workshop' => false]);

        ScheduledCourse::create([
            'branch_id' => $branch->id,
            'course_id' => $course->id,
            'teacher_id' => $teacherActiveCourse->id,
            'start_date' => '2026-12-01',
            'end_date' => '2026-12-30',
        ]);

        ScheduledCourse::create([
            'branch_id' => $branch->id,
            'course_id' => $course->id,
            'teacher_id' => $teacherPastOnly->id,
            'start_date' => '2026-10-01',
            'end_date' => '2026-10-30',
        ]);

        // Coord cannot delete (403)
        $this->actingAs($coord)
            ->deleteJson(route('api.admin.teachers.destroy', $teacherPastOnly))
            ->assertForbidden();

        // Admin blocked when teacher has active/future course (422)
        $this->actingAs($admin)
            ->deleteJson(route('api.admin.teachers.destroy', $teacherActiveCourse))
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['teacher']);

        // Admin can soft-delete teacher who only has past courses; User & Student stay active
        $this->actingAs($admin)
            ->deleteJson(route('api.admin.teachers.destroy', $teacherPastOnly))
            ->assertOk();

        $this->assertSoftDeleted('teachers', ['id' => $teacherPastOnly->id]);
        $this->assertDatabaseHas('users', ['id' => $teacherPastOnly->user_id, 'deleted_at' => null]);
        $this->assertDatabaseHas('students', ['user_id' => $teacherPastOnly->user_id, 'deleted_at' => null]);

        // Re-creating same document while teacher is trashed returns 422 hinting restore
        $this->actingAs($admin)
            ->postJson(route('api.admin.teachers.store'), [
                'document' => '48222222',
                'specialty' => 'Word',
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['document']);

        // Coord cannot restore (403)
        $this->actingAs($coord)
            ->patchJson(route('api.admin.teachers.restore', $teacherPastOnly->id))
            ->assertForbidden();

        // Admin restores soft-deleted teacher (200)
        $this->actingAs($admin)
            ->patchJson(route('api.admin.teachers.restore', $teacherPastOnly->id))
            ->assertOk()
            ->assertJsonPath('data.id', $teacherPastOnly->id)
            ->assertJsonPath('data.is_active', true);

        $this->assertDatabaseHas('teachers', ['id' => $teacherPastOnly->id, 'deleted_at' => null]);

        // Restoring an already active teacher returns 422
        $this->actingAs($admin)
            ->patchJson(route('api.admin.teachers.restore', $teacherPastOnly->id))
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['teacher']);
    } finally {
        Carbon::setTestNow();
    }
});
