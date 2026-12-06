<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\Enums\AttendanceStatus;
use App\Enums\DayOfWeek;
use App\Enums\DocumentType;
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
use App\Models\Staff;
use App\Models\Student;
use App\Models\StudentCareer;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

function makeEnrRestStaff(string $username, string $position, ?int $branchId): User
{
    $user = User::create([
        'first_name' => ucfirst($username),
        'paternal_surname' => 'Enroll',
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

test('matriculas api enforces hierarchy, capacity, auto student_career link, safe guardian, reactivation, and attendance delete block', function () {
    $branch1 = Branch::create(['name' => 'Sede Comas', 'code' => 'COM', 'is_active' => true]);
    $branch2 = Branch::create(['name' => 'Sede Puente Piedra', 'code' => 'PUP', 'is_active' => true]);

    $admin = makeEnrRestStaff('enr_admin', 'admin', null);
    $coord1 = makeEnrRestStaff('enr_coord1', 'coord', $branch1->id);
    $secre1 = makeEnrRestStaff('enr_secre1', 'secre', $branch1->id);
    $recep1 = makeEnrRestStaff('enr_recep1', 'recep', $branch1->id);

    $room1 = Classroom::create(['branch_id' => $branch1->id, 'name' => 'Lab 1', 'capacity' => 1]);
    $career = Career::create(['name' => 'Soporte TI', 'duration_in_weeks' => 32]);
    $career->branches()->attach([$branch1->id]);
    $module = Module::create(['name' => 'Módulo Hardware', 'duration_in_weeks' => 8]);
    $career->modules()->attach([$module->id => ['order' => 1]]);
    $course = Course::create(['module_id' => $module->id, 'name' => 'Ensamblaje', 'duration_in_weeks' => 4, 'is_workshop' => false]);

    $open1 = ScheduledCourse::create(['branch_id' => $branch1->id, 'course_id' => $course->id, 'start_date' => '2026-12-01', 'end_date' => '2026-12-29']);
    CourseSchedule::create(['scheduled_course_id' => $open1->id, 'classroom_id' => $room1->id, 'day_of_week' => DayOfWeek::LUNES, 'start_time' => '09:00:00', 'end_time' => '11:00:00']);

    $stuUser = User::create(['first_name' => 'Diego', 'paternal_surname' => 'Mendoza', 'document' => '79300001', 'document_type' => DocumentType::DNI, 'username' => 'est_enr_1', 'password' => 'password']);
    $student = Student::create(['user_id' => $stuUser->id]);
    $sc = StudentCareer::create(['student_id' => $student->id, 'career_id' => $career->id, 'branch_id' => $branch1->id, 'admission_date' => '2026-11-01', 'status' => StudentCareerStatus::ACTIVO]);

    // 401 JSON without Accept header
    $this->get('/api/admin/matriculas')
        ->assertUnauthorized()
        ->assertHeader('content-type', 'application/json');

    // Recep blocked from enrolling (403); Secre blocked from status=convalidado (403)
    $this->actingAs($recep1)
        ->postJson(route('api.admin.enrollments.store'), ['scheduled_course_id' => $open1->id, 'student_id' => $student->id])
        ->assertForbidden();

    $this->actingAs($secre1)
        ->postJson(route('api.admin.enrollments.store'), ['scheduled_course_id' => $open1->id, 'student_id' => $student->id, 'status' => 'convalidado'])
        ->assertForbidden();

    // Secre enrolls student with existing user as guardian (must NOT overwrite admin's name nor create Student row for admin!)
    $res = $this->actingAs($secre1)
        ->postJson(route('api.admin.enrollments.store'), [
            'scheduled_course_id' => $open1->id,
            'student_id' => $student->id,
            'status' => 'activo',
            'notes' => 'Matrícula regular',
            'has_guardian' => true,
            'guardian_document' => $admin->document,
            'guardian_first_name' => 'Intento Sobreescritura',
            'guardian_paternal_surname' => 'Hack',
        ])
        ->assertCreated()
        ->assertJsonPath('data.student_career_id', $sc->id)
        ->assertJsonPath('data.notes', 'Matrícula regular')
        ->assertJsonPath('data.guardian_id', $admin->id);

    expect($admin->fresh()->first_name)->not->toBe('Intento Sobreescritura')
        ->and(Student::where('user_id', $admin->id)->exists())->toBeFalse();

    $enrollment = Enrollment::findOrFail((int) $res->json('data.id'));

    // Capacity 1 reached -> second active student blocked with 422
    $this->actingAs($secre1)
        ->postJson(route('api.admin.enrollments.store'), [
            'scheduled_course_id' => $open1->id,
            'student_document' => '79300002',
            'first_name' => 'Lucia',
            'paternal_surname' => 'Perez',
            'status' => 'activo',
        ])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['scheduled_course_id']);

    // Coord sets retirado (allowed), cannot set anulado (403); then Secre re-enrolls cleanly -> 200 reactivated
    $this->actingAs($coord1)
        ->putJson(route('api.admin.enrollments.status', $enrollment), ['status' => 'anulado'])
        ->assertForbidden();

    $this->actingAs($coord1)
        ->putJson(route('api.admin.enrollments.status', $enrollment), ['status' => 'retirado', 'notes' => 'Retiro voluntario'])
        ->assertOk()
        ->assertJsonPath('data.status', 'retirado')
        ->assertJsonPath('data.notes', 'Retiro voluntario');

    $this->actingAs($secre1)
        ->postJson(route('api.admin.enrollments.store'), [
            'scheduled_course_id' => $open1->id,
            'student_id' => $student->id,
            'status' => 'activo',
            'notes' => 'Reingreso',
        ])
        ->assertOk()
        ->assertJsonPath('reactivated', true)
        ->assertJsonPath('data.id', $enrollment->id);

    // Index & show scoped to branch
    $this->actingAs($secre1)
        ->getJson(route('api.admin.enrollments.index', ['branch_id' => $branch2->id]))
        ->assertForbidden();

    $this->actingAs($secre1)
        ->getJson(route('api.admin.enrollments.show', $enrollment))
        ->assertOk()
        ->assertJsonPath('data.id', $enrollment->id);

    // Delete: Coord blocked (403), Admin blocked when attendance exists (422), succeeds when no attendance
    $this->actingAs($coord1)
        ->deleteJson(route('api.admin.enrollments.destroy', $enrollment))
        ->assertForbidden();

    $att = Attendance::create(['scheduled_course_id' => $open1->id, 'student_id' => $student->id, 'date' => '2026-12-05', 'status' => AttendanceStatus::PRESENTE]);

    $this->actingAs($admin)
        ->deleteJson(route('api.admin.enrollments.destroy', $enrollment))
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['enrollment']);

    $att->delete();

    $this->actingAs($admin)
        ->deleteJson(route('api.admin.enrollments.destroy', $enrollment))
        ->assertOk();

    $this->assertSoftDeleted('enrollments', ['id' => $enrollment->id]);
});
