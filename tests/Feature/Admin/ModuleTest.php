<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\Enums\DocumentType;
use App\Models\Branch;
use App\Models\Course;
use App\Models\Module;
use App\Models\Staff;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

function makeModuleRestStaff(string $username, string $position, ?int $branchId): User
{
    $user = User::create([
        'first_name' => ucfirst($username),
        'paternal_surname' => 'Module',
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

test('modulos api enforces admin writes, blocks workshops and course theft, and filters assignable courses', function () {
    $branch = Branch::create(['name' => 'Sede Comas', 'code' => 'COM', 'is_active' => true]);
    $admin = makeModuleRestStaff('mod_admin', 'admin', null);
    $coord = makeModuleRestStaff('mod_coord', 'coord', $branch->id);

    $freeCourse1 = Course::create(['name' => 'Word Pro', 'duration_in_weeks' => 4, 'is_workshop' => false]);
    $freeCourse2 = Course::create(['name' => 'Excel Pro', 'duration_in_weeks' => 4, 'is_workshop' => false]);
    $workshop = Course::create(['name' => 'Taller Barbería', 'duration_in_weeks' => 2, 'is_workshop' => true]);

    // 401 JSON without Accept header
    $this->get('/api/admin/modulos')
        ->assertUnauthorized()
        ->assertHeader('content-type', 'application/json');

    // Coord blocked on write (403)
    $this->actingAs($coord)
        ->postJson(route('api.admin.modules.store'), ['name' => 'X', 'duration_in_weeks' => 8])
        ->assertForbidden();

    // Assignable courses excludes workshops
    $this->actingAs($admin)
        ->getJson(route('api.admin.modules.assignable-courses'))
        ->assertOk()
        ->assertJsonCount(2, 'courses');

    // Assigning a workshop to a module fails with 422
    $this->actingAs($admin)
        ->postJson(route('api.admin.modules.store'), [
            'name' => 'Módulo Inválido',
            'duration_in_weeks' => 8,
            'course_ids' => [$workshop->id],
        ])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['course_ids']);

    // Admin creates module 1 with freeCourse1
    $res1 = $this->actingAs($admin)
        ->postJson(route('api.admin.modules.store'), [
            'name' => 'Módulo Ofimática',
            'description' => 'Productividad',
            'duration_in_weeks' => 8,
            'course_ids' => [$freeCourse1->id],
        ])
        ->assertCreated()
        ->assertJsonPath('data.courses_count', 1);

    $mod1 = Module::findOrFail((int) $res1->json('data.id'));

    // Creating module 2 stealing freeCourse1 fails with 422
    $this->actingAs($admin)
        ->postJson(route('api.admin.modules.store'), [
            'name' => 'Módulo Dos',
            'duration_in_weeks' => 8,
            'course_ids' => [$freeCourse1->id],
        ])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['course_ids']);

    // Staff (coord) can list & show modules
    $this->actingAs($coord)
        ->getJson(route('api.admin.modules.index', ['search' => 'Ofimática']))
        ->assertOk()
        ->assertJsonCount(1, 'data');

    $this->actingAs($coord)
        ->getJson(route('api.admin.modules.show', $mod1))
        ->assertOk()
        ->assertJsonPath('data.courses.0.id', $freeCourse1->id);

    // Update module 1 swapping course1 -> course2 releases course1
    $this->actingAs($admin)
        ->putJson(route('api.admin.modules.update', $mod1), [
            'name' => 'Módulo Ofimática Avanzada',
            'duration_in_weeks' => 10,
            'course_ids' => [$freeCourse2->id],
        ])
        ->assertOk()
        ->assertJsonPath('data.courses_count', 1)
        ->assertJsonPath('data.courses.0.id', $freeCourse2->id);

    expect($freeCourse1->fresh()->module_id)->toBeNull()
        ->and($freeCourse2->fresh()->module_id)->toBe($mod1->id);

    // Destroy blocked while courses are attached (422)
    $this->actingAs($admin)
        ->deleteJson(route('api.admin.modules.destroy', $mod1))
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['module']);

    // Detach courses then delete succeeds
    $this->actingAs($admin)
        ->putJson(route('api.admin.modules.update', $mod1), [
            'name' => 'Módulo Ofimática Avanzada',
            'duration_in_weeks' => 10,
            'course_ids' => [],
        ])
        ->assertOk();

    $this->actingAs($admin)
        ->deleteJson(route('api.admin.modules.destroy', $mod1))
        ->assertOk();

    $this->assertSoftDeleted('modules', ['id' => $mod1->id]);
});
