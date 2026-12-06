<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\Enums\DocumentType;
use App\Models\Branch;
use App\Models\Classroom;
use App\Models\Staff;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

function makeBranchRestStaff(string $username, string $position, ?int $branchId): User
{
    $user = User::create([
        'first_name' => ucfirst($username),
        'paternal_surname' => 'Branch',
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

test('sedes api lists, shows, creates, updates, soft-deletes with cascade, and restores selectively', function () {
    $branch1 = Branch::create(['name' => 'Sede Comas', 'code' => 'COM', 'address' => 'Av 1', 'phone' => '900111222', 'is_active' => true]);
    $branch2 = Branch::create(['name' => 'Sede Puente Piedra', 'code' => 'PUP', 'address' => 'Av 2', 'phone' => '900333444', 'is_active' => true]);

    $room1 = Classroom::create(['branch_id' => $branch1->id, 'name' => 'Lab 1', 'capacity' => 25]);
    $roomManualDel = Classroom::create(['branch_id' => $branch2->id, 'name' => 'Aula Vieja', 'capacity' => 15]);
    $roomManualDel->delete();
    $roomCascade = Classroom::create(['branch_id' => $branch2->id, 'name' => 'Aula Activa', 'capacity' => 30]);

    $admin = makeBranchRestStaff('ba_admin', 'admin', null);
    $coord1 = makeBranchRestStaff('ba_coord1', 'coord', $branch1->id);
    $secre1 = makeBranchRestStaff('ba_secre1', 'secre', $branch1->id);

    // 401 JSON without Accept header
    $this->get('/api/admin/sedes')
        ->assertUnauthorized()
        ->assertHeader('content-type', 'application/json');

    // Admin lists all branches with SQL aggregates
    $this->actingAs($admin)
        ->getJson(route('api.admin.branches.index'))
        ->assertOk()
        ->assertJsonCount(2, 'data')
        ->assertJsonPath('data.0.classrooms_count', 1)
        ->assertJsonPath('data.0.total_capacity', 25);

    // Branch staff sees only own branch, blocked on include_inactive & other branch show
    $this->actingAs($coord1)
        ->getJson(route('api.admin.branches.index'))
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.id', $branch1->id);

    $this->actingAs($coord1)
        ->getJson(route('api.admin.branches.index', ['include_inactive' => 1]))
        ->assertForbidden();

    $this->actingAs($coord1)
        ->getJson(route('api.admin.branches.show', $branch2))
        ->assertForbidden();

    // Show returns classrooms with schedules_count
    $this->actingAs($coord1)
        ->getJson(route('api.admin.branches.show', $branch1))
        ->assertOk()
        ->assertJsonPath('data.id', $branch1->id)
        ->assertJsonCount(1, 'data.classrooms')
        ->assertJsonPath('data.classrooms.0.id', $room1->id);

    // Coord cannot create branch (403); Admin creates with fallback code for numeric-only name
    $this->actingAs($coord1)
        ->postJson(route('api.admin.branches.store'), ['name' => 'Sede Nueva'])
        ->assertForbidden();

    $this->actingAs($admin)
        ->postJson(route('api.admin.branches.store'), ['name' => '2026'])
        ->assertCreated()
        ->assertJsonPath('data.code', 'SED');

    // Coord edits only address & phone (name/code unchanged); Secre gets 403
    $this->actingAs($secre1)
        ->putJson(route('api.admin.branches.update', $branch1), ['address' => 'X'])
        ->assertForbidden();

    $this->actingAs($coord1)
        ->putJson(route('api.admin.branches.update', $branch1), [
            'name' => 'Intento Cambio',
            'code' => 'XXX',
            'address' => 'Av Renovada 123',
            'phone' => '999000111',
        ])
        ->assertOk()
        ->assertJsonPath('data.name', 'Sede Comas')
        ->assertJsonPath('data.code', 'COM')
        ->assertJsonPath('data.address', 'Av Renovada 123')
        ->assertJsonPath('data.phone', '999000111');

    // Destroy blocked when branch1 has staff assigned (422)
    $this->actingAs($admin)
        ->deleteJson(route('api.admin.branches.destroy', $branch1))
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['branch']);

    // Destroy branch2 succeeds and cascades active classrooms (deleted_with_branch=true)
    $this->actingAs($admin)
        ->deleteJson(route('api.admin.branches.destroy', $branch2))
        ->assertOk();

    $this->assertSoftDeleted('branches', ['id' => $branch2->id]);
    expect($roomCascade->fresh()->deleted_with_branch)->toBeTrue()
        ->and($roomManualDel->fresh()->deleted_with_branch)->toBeFalse();

    // Admin sees inactive branch with restorable_classrooms_count = 1
    $this->actingAs($admin)
        ->getJson(route('api.admin.branches.index', ['include_inactive' => 1]))
        ->assertOk()
        ->assertJsonCount(3, 'data');

    // Restore branch2 restores ONLY roomCascade (not roomManualDel)
    $this->actingAs($admin)
        ->patchJson(route('api.admin.branches.restore', $branch2->id))
        ->assertOk()
        ->assertJsonPath('data.is_active', true)
        ->assertJsonPath('data.classrooms_count', 1);

    expect($roomCascade->fresh()->deleted_at)->toBeNull()
        ->and($roomManualDel->fresh()->deleted_at)->not->toBeNull();
});
