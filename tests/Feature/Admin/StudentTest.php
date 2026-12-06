<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\Enums\DocumentType;
use App\Enums\EnrollmentStatus;
use App\Models\Branch;
use App\Models\Course;
use App\Models\Enrollment;
use App\Models\ScheduledCourse;
use App\Models\Staff;
use App\Models\Student;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

function makeStuRestStaff(string $username, string $position, ?int $branchId): User
{
    $user = User::create([
        'first_name' => ucfirst($username),
        'paternal_surname' => 'Stud',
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

test('alumnos api supports read-only buscar-dni, branch isolation, anti-idor, atomic guardian validation, and safe delete', function () {
    $branch1 = Branch::create(['name' => 'Sede Comas', 'code' => 'COM', 'is_active' => true]);
    $branch2 = Branch::create(['name' => 'Sede Puente Piedra', 'code' => 'PUP', 'is_active' => true]);

    $admin = makeStuRestStaff('st_admin', 'admin', null);
    $coord1 = makeStuRestStaff('st_coord1', 'coord', $branch1->id);
    $secre1 = makeStuRestStaff('st_secre1', 'secre', $branch1->id);
    $recep1 = makeStuRestStaff('st_recep1', 'recep', $branch1->id);

    // 401 JSON without Accept header
    $this->get('/api/admin/alumnos')
        ->assertUnauthorized()
        ->assertHeader('content-type', 'application/json');

    // Read-only buscar-dni on admin DNI never mutates students table
    $studentsBefore = Student::count();
    $this->actingAs($recep1)
        ->getJson(route('api.admin.students.search', ['document' => $admin->document]))
        ->assertOk()
        ->assertJsonPath('found', true)
        ->assertJsonPath('student_id', null);
    expect(Student::count())->toBe($studentsBefore);

    // Recep blocked on store (403)
    $this->actingAs($recep1)
        ->postJson(route('api.admin.students.store'), [
            'first_name' => 'No',
            'paternal_surname' => 'Permitido',
            'document' => '79400001',
        ])
        ->assertForbidden();

    // Atomic guardian pre-validation: invalid guardian leaves ZERO orphan User
    $usersBefore = User::count();
    $this->actingAs($secre1)
        ->postJson(route('api.admin.students.store'), [
            'first_name' => 'Renzo',
            'paternal_surname' => 'Palacios',
            'document' => '79400001',
            'has_guardian' => true,
            'guardian_document' => '10998877',
            // missing guardian_first_name & guardian_paternal_surname
        ])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['guardian_first_name', 'guardian_paternal_surname']);
    expect(User::count())->toBe($usersBefore);

    // Secre creates student with new guardian (201)
    $res = $this->actingAs($secre1)
        ->postJson(route('api.admin.students.store'), [
            'first_name' => 'Renzo',
            'paternal_surname' => 'Palacios',
            'maternal_surname' => 'Rios',
            'document_type' => 'dni',
            'document' => '79400001',
            'email' => 'renzo@iisep.edu.pe',
            'has_guardian' => true,
            'guardian_document' => '10998877',
            'guardian_first_name' => 'Elena',
            'guardian_paternal_surname' => 'Rios',
        ])
        ->assertCreated()
        ->assertJsonPath('data.username', 'est_79400001')
        ->assertJsonPath('data.guardian.document', '10998877');

    $student1 = Student::findOrFail((int) $res->json('data.id'));

    // Update student document syncs auto username est_79400001 -> est_79400099
    $this->actingAs($secre1)
        ->putJson(route('api.admin.students.update', $student1), [
            'first_name' => 'Renzo',
            'paternal_surname' => 'Palacios',
            'document_type' => 'dni',
            'document' => '79400099',
        ])
        ->assertOk()
        ->assertJsonPath('data.username', 'est_79400099');

    // Student exclusively enrolled in branch2 -> anti-IDOR blocks secre1 on show & update (403)
    $course = Course::create(['name' => 'Cocina', 'duration_in_weeks' => 4, 'is_workshop' => true]);
    $open2 = ScheduledCourse::create(['branch_id' => $branch2->id, 'course_id' => $course->id, 'start_date' => '2026-12-01', 'end_date' => '2026-12-29']);
    $u2 = User::create(['first_name' => 'Solo', 'paternal_surname' => 'Pup', 'document' => '79400002', 'document_type' => DocumentType::DNI, 'username' => 'est_pup_2', 'password' => 'password']);
    $student2 = Student::create(['user_id' => $u2->id]);
    Enrollment::create(['scheduled_course_id' => $open2->id, 'student_id' => $student2->id, 'enrollment_date' => '2026-12-01', 'status' => EnrollmentStatus::ACTIVO]);

    $this->actingAs($secre1)
        ->getJson(route('api.admin.students.show', $student2))
        ->assertForbidden();

    $this->actingAs($secre1)
        ->putJson(route('api.admin.students.update', $student2), [
            'first_name' => 'Hack',
            'paternal_surname' => 'Pup',
            'document' => '79400002',
        ])
        ->assertForbidden();

    // Admin sees both in index, secre1 sees only student1
    $this->actingAs($admin)->getJson(route('api.admin.students.index'))->assertOk()->assertJsonCount(2, 'data');
    $this->actingAs($secre1)->getJson(route('api.admin.students.index'))->assertOk()->assertJsonCount(1, 'data');

    // Delete: Secre blocked (403); Admin blocked on student2 with active enrollment (422); Coord1 deletes unassigned student1 (200)
    $this->actingAs($secre1)
        ->deleteJson(route('api.admin.students.destroy', $student1))
        ->assertForbidden();

    $this->actingAs($admin)
        ->deleteJson(route('api.admin.students.destroy', $student2))
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['student']);

    $this->actingAs($coord1)
        ->deleteJson(route('api.admin.students.destroy', $student1))
        ->assertOk();

    $this->assertSoftDeleted('students', ['id' => $student1->id]);
    $this->assertDatabaseHas('users', ['id' => $student1->user_id, 'deleted_at' => null]);
});
