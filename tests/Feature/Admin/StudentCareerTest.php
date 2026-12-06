<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\Enums\DocumentType;
use App\Enums\EnrollmentStatus;
use App\Enums\StudentCareerStatus;
use App\Models\Branch;
use App\Models\Career;
use App\Models\Course;
use App\Models\Enrollment;
use App\Models\Module;
use App\Models\ScheduledCourse;
use App\Models\Staff;
use App\Models\Student;
use App\Models\StudentCareer;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;

uses(RefreshDatabase::class);

function makeStudentCareerStaff(string $username, string $position, ?int $branchId): User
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

function makeStudentCareerStudent(string $firstName, string $surname, string $document): Student
{
    $user = User::create([
        'first_name' => $firstName,
        'paternal_surname' => $surname,
        'maternal_surname' => 'Alu',
        'document' => $document,
        'document_type' => DocumentType::DNI,
        'username' => 'est_sc_'.$document,
        'password' => 'password',
    ]);

    return Student::create(['user_id' => $user->id]);
}

test('student-careers index and show enforce branch scope, filters, pagination, and compute curricular progress', function () {
    Carbon::setTestNow(Carbon::create(2026, 12, 6, 10, 0, 0, 'America/Lima'));

    try {
        $branch1 = Branch::create(['name' => 'Sede Comas', 'code' => 'COM', 'is_active' => true]);
        $branch2 = Branch::create(['name' => 'Sede Puente Piedra', 'code' => 'PUP', 'is_active' => true]);

        $admin = makeStudentCareerStaff('sc_admin_idx', 'admin', null);
        $recep1 = makeStudentCareerStaff('sc_recep_idx', 'recep', $branch1->id);

        $career = Career::create(['name' => 'Computación e Informática', 'duration_in_weeks' => 48]);
        $career->branches()->attach([$branch1->id, $branch2->id]);

        $mod1 = Module::create(['name' => 'Módulo Ofimática', 'duration_in_weeks' => 8]);
        $mod2 = Module::create(['name' => 'Módulo Hardware', 'duration_in_weeks' => 8]);
        $career->modules()->attach([
            $mod1->id => ['order' => 1],
            $mod2->id => ['order' => 2],
        ]);

        $c1 = Course::create(['module_id' => $mod1->id, 'name' => 'Word Empresarial', 'duration_in_weeks' => 4, 'is_workshop' => false]);
        $c2 = Course::create(['module_id' => $mod1->id, 'name' => 'Excel Avanzado', 'duration_in_weeks' => 4, 'is_workshop' => false]);
        $c3 = Course::create(['module_id' => $mod2->id, 'name' => 'Ensamblaje PC', 'duration_in_weeks' => 4, 'is_workshop' => false]);
        $c4 = Course::create(['module_id' => $mod2->id, 'name' => 'Redes LAN', 'duration_in_weeks' => 4, 'is_workshop' => false]);

        $st1 = makeStudentCareerStudent('Diego', 'Mendoza', '76001111');
        $st2 = makeStudentCareerStudent('Laura', 'Quispe', '76002222');

        $sc1 = StudentCareer::create([
            'student_id' => $st1->id,
            'career_id' => $career->id,
            'branch_id' => $branch1->id,
            'admission_date' => '2026-03-01',
            'status' => StudentCareerStatus::ACTIVO,
        ]);
        $sc2 = StudentCareer::create([
            'student_id' => $st2->id,
            'career_id' => $career->id,
            'branch_id' => $branch2->id,
            'admission_date' => '2026-04-01',
            'status' => StudentCareerStatus::EN_RESERVA,
        ]);

        // Enrollments for st1: c1 completado, c2 convalidado (mod1 complete!), c3 activo (en_curso), c4 pendiente
        $open1 = ScheduledCourse::create(['branch_id' => $branch1->id, 'course_id' => $c1->id, 'start_date' => '2026-03-01', 'end_date' => '2026-03-30']);
        $open2 = ScheduledCourse::create(['branch_id' => $branch1->id, 'course_id' => $c2->id, 'start_date' => '2026-04-01', 'end_date' => '2026-04-30']);
        $open3 = ScheduledCourse::create(['branch_id' => $branch1->id, 'course_id' => $c3->id, 'start_date' => '2026-12-01', 'end_date' => '2026-12-30']);

        Enrollment::create(['scheduled_course_id' => $open1->id, 'student_id' => $st1->id, 'student_career_id' => $sc1->id, 'module_id' => $mod1->id, 'enrollment_date' => '2026-03-01', 'status' => EnrollmentStatus::COMPLETADO]);
        Enrollment::create(['scheduled_course_id' => $open2->id, 'student_id' => $st1->id, 'student_career_id' => $sc1->id, 'module_id' => $mod1->id, 'enrollment_date' => '2026-04-01', 'status' => EnrollmentStatus::CONVALIDADO]);
        Enrollment::create(['scheduled_course_id' => $open3->id, 'student_id' => $st1->id, 'student_career_id' => $sc1->id, 'module_id' => $mod2->id, 'enrollment_date' => '2026-12-01', 'status' => EnrollmentStatus::ACTIVO]);

        // 401 JSON without Accept header
        $this->get('/api/admin/student-careers')
            ->assertUnauthorized()
            ->assertHeader('content-type', 'application/json');

        // Non-staff gets 403
        $this->actingAs($st1->user)
            ->getJson(route('api.admin.student-careers.index'))
            ->assertForbidden();

        // Branch staff sees only own branch
        $this->actingAs($recep1)
            ->getJson(route('api.admin.student-careers.index'))
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $sc1->id)
            ->assertJsonPath('data.0.enrollments_count', 3);

        // Branch staff blocked from requesting other branch
        $this->actingAs($recep1)
            ->getJson(route('api.admin.student-careers.index', ['branch_id' => $branch2->id]))
            ->assertForbidden();

        // Branch staff blocked from viewing other branch's record
        $this->actingAs($recep1)
            ->getJson(route('api.admin.student-careers.show', $sc2))
            ->assertForbidden();

        // Admin sees both with pagination & search
        $this->actingAs($admin)
            ->getJson(route('api.admin.student-careers.index', ['per_page' => 1]))
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('meta.total', 2);

        $this->actingAs($admin)
            ->getJson(route('api.admin.student-careers.index', ['search' => '76002222']))
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $sc2->id);

        // Show returns accurate curricular progress breakdown
        $this->actingAs($recep1)
            ->getJson(route('api.admin.student-careers.show', $sc1))
            ->assertOk()
            ->assertJsonPath('data.progress.total_modules', 2)
            ->assertJsonPath('data.progress.completed_modules', 1)
            ->assertJsonPath('data.progress.total_courses', 4)
            ->assertJsonPath('data.progress.completed_courses', 2)
            ->assertJsonPath('data.progress.in_progress_courses', 1)
            ->assertJsonPath('data.progress.pending_courses', 1)
            ->assertJsonPath('data.progress.completion_percentage', 50)
            ->assertJsonPath('data.progress.modules.0.is_completed', true)
            ->assertJsonPath('data.progress.modules.1.is_completed', false)
            ->assertJsonPath('data.progress.modules.1.courses.0.status', 'en_curso')
            ->assertJsonPath('data.progress.modules.1.courses.1.status', 'pendiente');
    } finally {
        Carbon::setTestNow();
    }
});

test('store validates branch_career availability, role hierarchy, duplicate prevention, and retirado reactivation', function () {
    Carbon::setTestNow(Carbon::create(2026, 12, 6, 10, 0, 0, 'America/Lima'));

    try {
        $branch1 = Branch::create(['name' => 'Sede Comas', 'code' => 'COM', 'is_active' => true]);
        $branch2 = Branch::create(['name' => 'Sede Puente Piedra', 'code' => 'PUP', 'is_active' => true]);

        $admin = makeStudentCareerStaff('sc_admin_st', 'admin', null);
        $coord1 = makeStudentCareerStaff('sc_coord_st', 'coord', $branch1->id);
        $secre1 = makeStudentCareerStaff('sc_secre_st', 'secre', $branch1->id);
        $recep1 = makeStudentCareerStaff('sc_recep_st', 'recep', $branch1->id);

        $careerComasOnly = Career::create(['name' => 'Logística', 'duration_in_weeks' => 36]);
        $careerComasOnly->branches()->attach([$branch1->id]);

        $student = makeStudentCareerStudent('Sofia', 'Rios', '76111222');

        // Recep blocked (403)
        $this->actingAs($recep1)
            ->postJson(route('api.admin.student-careers.store'), [
                'student_id' => $student->id,
                'career_id' => $careerComasOnly->id,
            ])
            ->assertForbidden();

        // Secre cannot admit with status egresado (403)
        $this->actingAs($secre1)
            ->postJson(route('api.admin.student-careers.store'), [
                'student_id' => $student->id,
                'career_id' => $careerComasOnly->id,
                'status' => 'egresado',
            ])
            ->assertForbidden();

        // Admin cannot admit in a branch where the career is not offered (422)
        $this->actingAs($admin)
            ->postJson(route('api.admin.student-careers.store'), [
                'student_id' => $student->id,
                'career_id' => $careerComasOnly->id,
                'branch_id' => $branch2->id,
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['career_id']);

        // Secre admits student in own branch (default branch_id = staff.branch_id, status = activo) -> 201
        $this->actingAs($secre1)
            ->postJson(route('api.admin.student-careers.store'), [
                'student_id' => $student->id,
                'career_id' => $careerComasOnly->id,
            ])
            ->assertCreated()
            ->assertJsonPath('reactivated', false)
            ->assertJsonPath('data.branch_id', $branch1->id)
            ->assertJsonPath('data.status', 'activo');

        // Duplicate active admission rejected (422)
        $this->actingAs($secre1)
            ->postJson(route('api.admin.student-careers.store'), [
                'student_id' => $student->id,
                'career_id' => $careerComasOnly->id,
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['career_id']);

        // Coord sets student as retirado, then Secre re-admits cleanly -> reactivates (200)
        $sc = StudentCareer::firstOrFail();
        $this->actingAs($coord1)
            ->putJson(route('api.admin.student-careers.update', $sc), ['status' => 'retirado'])
            ->assertOk();

        $this->actingAs($secre1)
            ->postJson(route('api.admin.student-careers.store'), [
                'student_id' => $student->id,
                'career_id' => $careerComasOnly->id,
                'status' => 'activo',
            ])
            ->assertOk()
            ->assertJsonPath('reactivated', true)
            ->assertJsonPath('data.id', $sc->id)
            ->assertJsonPath('data.status', 'activo');
    } finally {
        Carbon::setTestNow();
    }
});

test('update enforces hierarchical status rules and admin-only branch transfer', function () {
    $branch1 = Branch::create(['name' => 'Sede Comas', 'code' => 'COM', 'is_active' => true]);
    $branch2 = Branch::create(['name' => 'Sede Puente Piedra', 'code' => 'PUP', 'is_active' => true]);
    $branch3 = Branch::create(['name' => 'Sede Los Olivos', 'code' => 'LSO', 'is_active' => true]);

    $admin = makeStudentCareerStaff('sc_admin_upd', 'admin', null);
    $coord1 = makeStudentCareerStaff('sc_coord_upd', 'coord', $branch1->id);
    $secre1 = makeStudentCareerStaff('sc_secre_upd', 'secre', $branch1->id);

    $career = Career::create(['name' => 'Gastronomía', 'duration_in_weeks' => 48]);
    $career->branches()->attach([$branch1->id, $branch2->id]); // Not in branch3

    $student = makeStudentCareerStudent('Mateo', 'Flores', '76222333');
    $sc = StudentCareer::create([
        'student_id' => $student->id,
        'career_id' => $career->id,
        'branch_id' => $branch1->id,
        'admission_date' => '2026-05-01',
        'status' => StudentCareerStatus::ACTIVO,
    ]);

    // Secre can switch activo -> en_reserva
    $this->actingAs($secre1)
        ->putJson(route('api.admin.student-careers.update', $sc), ['status' => 'en_reserva'])
        ->assertOk()
        ->assertJsonPath('data.status', 'en_reserva');

    // Secre cannot set retirado or egresado (403)
    $this->actingAs($secre1)
        ->putJson(route('api.admin.student-careers.update', $sc), ['status' => 'retirado'])
        ->assertForbidden();

    // Coord can set egresado, cannot set titulado (403), cannot transfer branch (403)
    $this->actingAs($coord1)
        ->putJson(route('api.admin.student-careers.update', $sc), ['status' => 'titulado'])
        ->assertForbidden();

    $this->actingAs($coord1)
        ->putJson(route('api.admin.student-careers.update', $sc), [
            'status' => 'activo',
            'branch_id' => $branch2->id,
        ])
        ->assertForbidden();

    $this->actingAs($coord1)
        ->putJson(route('api.admin.student-careers.update', $sc), ['status' => 'egresado'])
        ->assertOk()
        ->assertJsonPath('data.status', 'egresado');

    // Secre cannot alter an already egresado record (403)
    $this->actingAs($secre1)
        ->putJson(route('api.admin.student-careers.update', $sc), ['status' => 'activo'])
        ->assertForbidden();

    // Admin sets titulado and transfers to branch2 (where career IS offered)
    $this->actingAs($admin)
        ->putJson(route('api.admin.student-careers.update', $sc), [
            'status' => 'titulado',
            'branch_id' => $branch2->id,
        ])
        ->assertOk()
        ->assertJsonPath('data.status', 'titulado')
        ->assertJsonPath('data.branch_id', $branch2->id);

    // Admin blocked from transferring to branch3 where career is NOT offered (422)
    $this->actingAs($admin)
        ->putJson(route('api.admin.student-careers.update', $sc), [
            'status' => 'titulado',
            'branch_id' => $branch3->id,
        ])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['career_id']);
});

test('only admin can delete student-career without enrollments and partial index allows re-admission', function () {
    $branch = Branch::create(['name' => 'Sede Comas', 'code' => 'COM', 'is_active' => true]);
    $admin = makeStudentCareerStaff('sc_admin_del', 'admin', null);
    $coord = makeStudentCareerStaff('sc_coord_del', 'coord', $branch->id);

    $career = Career::create(['name' => 'Barbería', 'duration_in_weeks' => 24]);
    $career->branches()->attach([$branch->id]);

    $stWithEnr = makeStudentCareerStudent('Luis', 'Paredes', '76333111');
    $stEmpty = makeStudentCareerStudent('Rosa', 'Campos', '76333222');

    $scWithEnr = StudentCareer::create([
        'student_id' => $stWithEnr->id,
        'career_id' => $career->id,
        'branch_id' => $branch->id,
        'admission_date' => '2026-06-01',
        'status' => StudentCareerStatus::ACTIVO,
    ]);
    $scEmpty = StudentCareer::create([
        'student_id' => $stEmpty->id,
        'career_id' => $career->id,
        'branch_id' => $branch->id,
        'admission_date' => '2026-06-01',
        'status' => StudentCareerStatus::ACTIVO,
    ]);

    $course = Course::create(['name' => 'Corte Clásico', 'duration_in_weeks' => 4, 'is_workshop' => false]);
    $open = ScheduledCourse::create(['branch_id' => $branch->id, 'course_id' => $course->id, 'start_date' => '2026-06-01', 'end_date' => '2026-06-30']);
    Enrollment::create([
        'scheduled_course_id' => $open->id,
        'student_id' => $stWithEnr->id,
        'student_career_id' => $scWithEnr->id,
        'enrollment_date' => '2026-06-01',
        'status' => EnrollmentStatus::ACTIVO,
    ]);

    // Coord blocked (403)
    $this->actingAs($coord)
        ->deleteJson(route('api.admin.student-careers.destroy', $scEmpty))
        ->assertForbidden();

    // Admin blocked when enrollments exist (422)
    $this->actingAs($admin)
        ->deleteJson(route('api.admin.student-careers.destroy', $scWithEnr))
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['student_career']);

    // Admin deletes empty record -> soft-deleted
    $this->actingAs($admin)
        ->deleteJson(route('api.admin.student-careers.destroy', $scEmpty))
        ->assertOk();
    $this->assertSoftDeleted('student_careers', ['id' => $scEmpty->id]);

    // Re-admission works cleanly thanks to partial unique index uq_student_career
    $this->actingAs($admin)
        ->postJson(route('api.admin.student-careers.store'), [
            'student_id' => $stEmpty->id,
            'career_id' => $career->id,
            'branch_id' => $branch->id,
        ])
        ->assertCreated()
        ->assertJsonPath('data.student_id', $stEmpty->id);
});

test('enrolling an admitted student in a career module course automatically links student_career_id', function () {
    $branch = Branch::create(['name' => 'Sede Comas', 'code' => 'COM', 'is_active' => true]);
    $secre = makeStudentCareerStaff('sc_secre_enr', 'secre', $branch->id);

    $career = Career::create(['name' => 'Soporte TI', 'duration_in_weeks' => 32]);
    $career->branches()->attach([$branch->id]);

    $module = Module::create(['name' => 'Módulo Sistemas', 'duration_in_weeks' => 8]);
    $career->modules()->attach([$module->id => ['order' => 1]]);

    $course = Course::create(['module_id' => $module->id, 'name' => 'Linux Básico', 'duration_in_weeks' => 4, 'is_workshop' => false]);
    $open = ScheduledCourse::create(['branch_id' => $branch->id, 'course_id' => $course->id, 'start_date' => '2026-12-01', 'end_date' => '2026-12-30']);

    $student = makeStudentCareerStudent('Jorge', 'Vargas', '76444555');
    $sc = StudentCareer::create([
        'student_id' => $student->id,
        'career_id' => $career->id,
        'branch_id' => $branch->id,
        'admission_date' => '2026-11-01',
        'status' => StudentCareerStatus::ACTIVO,
    ]);

    $this->actingAs($secre)
        ->post(route('admin.enrollments.store'), [
            'scheduled_course_id' => $open->id,
            'student_document' => '76444555',
            'status' => 'activo',
        ])
        ->assertSessionHasNoErrors();

    $enrollment = Enrollment::where('student_id', $student->id)
        ->where('scheduled_course_id', $open->id)
        ->firstOrFail();

    expect($enrollment->student_career_id)->toBe($sc->id)
        ->and($enrollment->module_id)->toBe($module->id);
});
