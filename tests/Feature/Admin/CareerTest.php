<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\Enums\DocumentType;
use App\Enums\StudentCareerStatus;
use App\Models\Branch;
use App\Models\Career;
use App\Models\Module;
use App\Models\Staff;
use App\Models\Student;
use App\Models\StudentCareer;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

function makeCareerRestStaff(string $username, string $position, ?int $branchId): User
{
    $user = User::create([
        'first_name' => ucfirst($username),
        'paternal_surname' => 'Career',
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

test('carreras api supports staff read, admin-only write, shared modules, and safe deletion', function () {
    $branch1 = Branch::create(['name' => 'Sede Comas', 'code' => 'COM', 'is_active' => true]);
    $branch2 = Branch::create(['name' => 'Sede Puente Piedra', 'code' => 'PUP', 'is_active' => true]);

    $admin = makeCareerRestStaff('car_admin', 'admin', null);
    $coord = makeCareerRestStaff('car_coord', 'coord', $branch1->id);

    $mod1 = Module::create(['name' => 'Módulo Ofimática', 'duration_in_weeks' => 8]);
    $mod2 = Module::create(['name' => 'Módulo Hardware', 'duration_in_weeks' => 10]);

    // 401 JSON without Accept header
    $this->get('/api/admin/carreras')
        ->assertUnauthorized()
        ->assertHeader('content-type', 'application/json');

    // Coord blocked from creating (403) and querying assignable-modules (403)
    $this->actingAs($coord)
        ->postJson(route('api.admin.careers.store'), ['name' => 'No Permitido'])
        ->assertForbidden();

    $this->actingAs($coord)
        ->getJson(route('api.admin.careers.assignable-modules'))
        ->assertForbidden();

    // Admin creates career auto-summing duration_in_weeks from modules (8+10 = 18)
    $res = $this->actingAs($admin)
        ->postJson(route('api.admin.careers.store'), [
            'name' => 'Computación e Informática',
            'description' => 'Carrera técnica oficial',
            'available_branch_ids' => [$branch1->id, $branch2->id],
            'modules' => [
                ['id' => $mod1->id, 'order' => 1],
                ['id' => $mod2->id, 'order' => 2],
            ],
        ])
        ->assertCreated()
        ->assertJsonPath('data.duration_in_weeks', 18)
        ->assertJsonCount(2, 'data.modules')
        ->assertJsonCount(2, 'data.branches');

    $career = Career::findOrFail((int) $res->json('data.id'));

    // Staff (coord) can list, filter by branch_id, and show
    $this->actingAs($coord)
        ->getJson(route('api.admin.careers.index', ['branch_id' => $branch1->id, 'search' => 'Computación']))
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.id', $career->id);

    $this->actingAs($coord)
        ->getJson(route('api.admin.careers.show', $career))
        ->assertOk()
        ->assertJsonPath('data.modules.0.order', 1);

    // Assignable modules excludes already assigned ones when career_id is passed, allows sharing across careers
    $mod3 = Module::create(['name' => 'Módulo Redes', 'duration_in_weeks' => 6]);
    $this->actingAs($admin)
        ->getJson(route('api.admin.careers.assignable-modules', ['career_id' => $career->id]))
        ->assertOk()
        ->assertJsonCount(1, 'modules')
        ->assertJsonPath('modules.0.id', $mod3->id);

    // Update career & sync branches/modules
    $this->actingAs($admin)
        ->putJson(route('api.admin.careers.update', $career), [
            'name' => 'Computación Aplicada',
            'description' => 'Actualizada',
            'branch_ids' => [$branch1->id],
            'modules' => [['id' => $mod1->id, 'order' => 1]],
        ])
        ->assertOk()
        ->assertJsonPath('data.name', 'Computación Aplicada')
        ->assertJsonPath('data.duration_in_weeks', 8)
        ->assertJsonCount(1, 'data.modules')
        ->assertJsonCount(1, 'data.branches');

    // Destroy blocked when studentCareers exist (422)
    $stuUser = User::create([
        'first_name' => 'Ana',
        'paternal_surname' => 'Rios',
        'document' => '79001111',
        'document_type' => DocumentType::DNI,
        'username' => 'est_car_1',
        'password' => 'password',
    ]);
    $student = Student::create(['user_id' => $stuUser->id]);
    $sc = StudentCareer::create([
        'student_id' => $student->id,
        'career_id' => $career->id,
        'branch_id' => $branch1->id,
        'admission_date' => '2026-12-01',
        'status' => StudentCareerStatus::ACTIVO,
    ]);

    $this->actingAs($admin)
        ->deleteJson(route('api.admin.careers.destroy', $career))
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['career']);

    // Removing studentCareer allows clean delete without deleting shared module
    $sc->delete();

    $this->actingAs($admin)
        ->deleteJson(route('api.admin.careers.destroy', $career))
        ->assertOk();

    $this->assertSoftDeleted('careers', ['id' => $career->id]);
    $this->assertDatabaseHas('modules', ['id' => $mod1->id, 'deleted_at' => null]);
});
