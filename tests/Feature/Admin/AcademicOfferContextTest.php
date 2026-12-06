<?php

declare(strict_types=1);

use App\Enums\DocumentType;
use App\Enums\StaffPosition;
use App\Models\Branch;
use App\Models\Career;
use App\Models\Course;
use App\Models\Module;
use App\Models\ScheduledCourse;
use App\Models\Staff;
use App\Models\Student;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

function makeOfferContextUser(string $username, string $document): User
{
    return User::query()->create([
        'first_name' => 'Usuario',
        'paternal_surname' => 'Oferta',
        'document_type' => DocumentType::DNI,
        'document' => $document,
        'email' => "{$username}@iisep.test",
        'username' => $username,
        'password' => 'secret123',
    ]);
}

it('exige autenticación y rol staff para /api/admin/oferta-academica/contexto', function () {
    $this->get('/api/admin/oferta-academica/contexto')
        ->assertUnauthorized()
        ->assertJsonStructure(['message']);

    $studentUser = makeOfferContextUser('offer_ctx_student', '74440001');
    Student::query()->create(['user_id' => $studentUser->id]);

    $this->actingAs($studentUser)
        ->getJson('/api/admin/oferta-academica/contexto')
        ->assertForbidden();
});

it('devuelve en un solo JSON sedes, carreras, módulos y cursos con sus dependencias', function () {
    $branchA = Branch::query()->create(['name' => 'Sede Comas', 'code' => 'COM', 'is_active' => true]);
    $branchB = Branch::query()->create(['name' => 'Sede Puente Piedra', 'code' => 'PUP', 'is_active' => true]);
    Branch::query()->create(['name' => 'Sede Inactiva', 'code' => 'INA', 'is_active' => false]);

    $career = Career::query()->create(['name' => 'Gastronomía', 'description' => 'Arte culinario', 'duration_in_weeks' => 48]);
    $career->branches()->attach([$branchA->id, $branchB->id]);

    $mod1 = Module::query()->create(['name' => 'Cocina Peruana', 'duration_in_weeks' => 12]);
    $mod2 = Module::query()->create(['name' => 'Pastelería', 'duration_in_weeks' => 10]);
    $career->modules()->attach([
        $mod2->id => ['order' => 2],
        $mod1->id => ['order' => 1],
    ]);

    $course = Course::query()->create([
        'module_id' => $mod1->id,
        'name' => 'Cocina Criolla',
        'duration_in_weeks' => 6,
        'is_workshop' => false,
    ]);
    $workshop = Course::query()->create([
        'module_id' => null,
        'name' => 'Taller de Ceviches',
        'duration_in_weeks' => 2,
        'is_workshop' => true,
    ]);

    ScheduledCourse::query()->create([
        'branch_id' => $branchA->id,
        'course_id' => $course->id,
        'start_date' => '2026-12-01',
        'end_date' => '2027-01-12',
    ]);

    $admin = makeOfferContextUser('offer_ctx_admin', '74440002');
    Staff::query()->create(['user_id' => $admin->id, 'branch_id' => null, 'position' => StaffPosition::ADMIN->value]);

    $this->actingAs($admin)
        ->getJson('/api/admin/oferta-academica/contexto')
        ->assertOk()
        ->assertJsonCount(2, 'branches')
        ->assertJsonCount(1, 'careers')
        ->assertJsonPath('careers.0.modules.0.id', $mod1->id)
        ->assertJsonPath('careers.0.modules.0.order', 1)
        ->assertJsonPath('careers.0.modules.1.id', $mod2->id)
        ->assertJsonPath('careers.0.modules.1.order', 2)
        ->assertJsonPath('careers.0.available_branch_ids', [$branchA->id, $branchB->id])
        ->assertJsonCount(2, 'modules')
        ->assertJsonPath('modules.0.courses_count', 1)
        ->assertJsonPath('modules.0.has_dependencies', true)
        ->assertJsonPath('modules.0.careers_associated', ['Gastronomía'])
        ->assertJsonCount(2, 'courses')
        ->assertJsonPath('courses.0.id', $course->id)
        ->assertJsonPath('courses.0.module_name', 'Cocina Peruana')
        ->assertJsonPath('courses.0.scheduled_courses_count', 1)
        ->assertJsonPath('courses.0.has_scheduled_courses', true)
        ->assertJsonPath('courses.1.id', $workshop->id)
        ->assertJsonPath('courses.1.is_workshop', true)
        ->assertJsonPath('courses.1.has_scheduled_courses', false);

    // Personal de sede solo recibe su sede asignada en `branches`
    $secreA = makeOfferContextUser('offer_ctx_secre', '74440003');
    Staff::query()->create(['user_id' => $secreA->id, 'branch_id' => $branchA->id, 'position' => StaffPosition::SECRE->value]);

    $this->actingAs($secreA)
        ->getJson('/api/admin/oferta-academica/contexto')
        ->assertOk()
        ->assertJsonCount(1, 'branches')
        ->assertJsonPath('branches.0.id', $branchA->id)
        ->assertJsonCount(1, 'careers')
        ->assertJsonCount(2, 'modules')
        ->assertJsonCount(2, 'courses');
});
