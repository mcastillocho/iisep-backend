<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\Enums\DocumentType;
use App\Models\Branch;
use App\Models\Staff;
use App\Models\Teacher;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;

uses(RefreshDatabase::class);

function makeStaffApiUser(string $username, string $position, ?int $branchId, ?string $document = null): User
{
    $doc = $document ?? (string) random_int(10000000, 99999999);

    $user = User::create([
        'first_name' => ucfirst($username),
        'paternal_surname' => 'Staff',
        'maternal_surname' => 'Test',
        'document' => $doc,
        'document_type' => DocumentType::DNI,
        'email' => $username.'@iisep.edu.pe',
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

test('staff api is strictly admin-only, enforces hardened isAdmin, and supports filters and pagination', function () {
    $branch1 = Branch::create(['name' => 'Sede Comas', 'code' => 'COM', 'is_active' => true]);
    $branch2 = Branch::create(['name' => 'Sede Puente Piedra', 'code' => 'PUP', 'is_active' => true]);

    $admin = makeStaffApiUser('stf_admin_idx', 'admin', null, '51000001');
    $coord = makeStaffApiUser('stf_coord_idx', 'coord', $branch1->id, '51000002');
    $secre = makeStaffApiUser('stf_secre_idx', 'secre', $branch2->id, '51000003');
    $recep = makeStaffApiUser('stf_recep_idx', 'recep', $branch1->id, '51000004');
    $malformedRecep = makeStaffApiUser('stf_bad_recep', 'recep', null, '51000005');

    // Hardened isAdmin(): recep with branch_id=null must NOT be treated as Admin
    expect($malformedRecep->staff->isAdmin())->toBeFalse()
        ->and($admin->staff->isAdmin())->toBeTrue();

    // Soft-deleted staff
    $inactiveUser = makeStaffApiUser('stf_inactive', 'secre', $branch1->id, '51000006');
    $inactiveUser->staff->delete();

    // Parallel role on coord
    Teacher::create(['user_id' => $coord->id, 'specialty' => 'Ofimática']);

    // 401 JSON without Accept header
    $this->get('/api/admin/staff')
        ->assertUnauthorized()
        ->assertHeader('content-type', 'application/json');

    // Non-admins blocked with 403
    $this->actingAs($coord)->getJson(route('api.admin.staff.index'))->assertForbidden();
    $this->actingAs($secre)->getJson(route('api.admin.staff.index'))->assertForbidden();
    $this->actingAs($recep)->getJson(route('api.admin.staff.index'))->assertForbidden();
    $this->actingAs($malformedRecep)->getJson(route('api.admin.staff.index'))->assertForbidden();

    // Admin lists active staff (5 active)
    $this->actingAs($admin)
        ->getJson(route('api.admin.staff.index'))
        ->assertOk()
        ->assertJsonCount(5, 'data');

    // Filter by branch_id & position
    $this->actingAs($admin)
        ->getJson(route('api.admin.staff.index', ['branch_id' => $branch1->id, 'position' => 'coord']))
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.user_id', $coord->id)
        ->assertJsonPath('data.0.level', 3);

    // Search + include_inactive + pagination
    $this->actingAs($admin)
        ->getJson(route('api.admin.staff.index', ['include_inactive' => 1]))
        ->assertOk()
        ->assertJsonCount(6, 'data');

    $this->actingAs($admin)
        ->getJson(route('api.admin.staff.index', ['search' => '51000003']))
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.user_id', $secre->id);

    $this->actingAs($admin)
        ->getJson(route('api.admin.staff.index', ['per_page' => 2]))
        ->assertOk()
        ->assertJsonCount(2, 'data')
        ->assertJsonPath('meta.total', 5);

    // Show returns parallel roles
    $this->actingAs($admin)
        ->getJson(route('api.admin.staff.show', $coord->staff))
        ->assertOk()
        ->assertJsonPath('data.is_teacher', true)
        ->assertJsonPath('data.is_student', false)
        ->assertJsonPath('data.branch_name', 'Sede Comas');
});

test('admin can create staff enforcing position-branch invariants and linking existing users safely', function () {
    $branch = Branch::create(['name' => 'Sede Comas', 'code' => 'COM', 'is_active' => true]);
    $inactiveBranch = Branch::create(['name' => 'Sede Cerrada', 'code' => 'CER', 'is_active' => false]);
    $admin = makeStaffApiUser('stf_admin_st', 'admin', null, '52000001');
    $coord = makeStaffApiUser('stf_coord_st', 'coord', $branch->id, '52000002');

    // Coord blocked (403)
    $this->actingAs($coord)
        ->postJson(route('api.admin.staff.store'), [
            'first_name' => 'Intento',
            'paternal_surname' => 'Coord',
            'document' => '52000099',
            'position' => 'recep',
            'branch_id' => $branch->id,
        ])
        ->assertForbidden();

    // Non-admin role without branch_id -> 422
    $this->actingAs($admin)
        ->postJson(route('api.admin.staff.store'), [
            'first_name' => 'Ana',
            'paternal_surname' => 'Rios',
            'document' => '52000010',
            'position' => 'recep',
        ])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['branch_id']);

    // Inactive branch rejected -> 422
    $this->actingAs($admin)
        ->postJson(route('api.admin.staff.store'), [
            'first_name' => 'Ana',
            'paternal_surname' => 'Rios',
            'document' => '52000010',
            'position' => 'secre',
            'branch_id' => $inactiveBranch->id,
        ])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['branch_id']);

    // Create branch staff with auto username/password
    $this->actingAs($admin)
        ->postJson(route('api.admin.staff.store'), [
            'first_name' => 'Ana',
            'paternal_surname' => 'Rios',
            'maternal_surname' => 'Luz',
            'document' => '52000010',
            'position' => 'recep',
            'branch_id' => $branch->id,
        ])
        ->assertCreated()
        ->assertJsonPath('linked_existing_user', false)
        ->assertJsonPath('data.username', 'stf_52000010')
        ->assertJsonPath('data.position', 'recep')
        ->assertJsonPath('data.level', 1)
        ->assertJsonPath('data.is_global', false);

    $createdUser = User::where('document', '52000010')->firstOrFail();
    expect(Hash::check('52000010', $createdUser->password))->toBeTrue();

    // Create admin forces branch_id = null even if branch_id is sent
    $this->actingAs($admin)
        ->postJson(route('api.admin.staff.store'), [
            'first_name' => 'Carlos',
            'paternal_surname' => 'Director',
            'document' => '52000011',
            'position' => 'admin',
            'branch_id' => $branch->id,
            'username' => 'cdirector',
            'password' => 'superClave123',
        ])
        ->assertCreated()
        ->assertJsonPath('data.position', 'admin')
        ->assertJsonPath('data.branch_id', null)
        ->assertJsonPath('data.is_global', true);

    // Link existing Teacher as Staff without overwriting credentials
    $teacherUser = User::create([
        'first_name' => 'Docente Original',
        'paternal_surname' => 'Vega',
        'document' => '52000012',
        'document_type' => DocumentType::DNI,
        'username' => 'dvega_orig',
        'password' => 'claveDoc123',
    ]);
    Teacher::create(['user_id' => $teacherUser->id, 'specialty' => 'Redes']);

    $this->actingAs($admin)
        ->postJson(route('api.admin.staff.store'), [
            'document' => '52000012',
            'position' => 'coord',
            'branch_id' => $branch->id,
        ])
        ->assertCreated()
        ->assertJsonPath('linked_existing_user', true)
        ->assertJsonPath('data.username', 'dvega_orig')
        ->assertJsonPath('data.first_name', 'Docente Original')
        ->assertJsonPath('data.is_teacher', true);

    expect(Hash::check('claveDoc123', $teacherUser->fresh()->password))->toBeTrue();

    // Duplicate staff rejected -> 422
    $this->actingAs($admin)
        ->postJson(route('api.admin.staff.store'), [
            'document' => '52000012',
            'position' => 'secre',
            'branch_id' => $branch->id,
        ])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['document']);
});

test('update modifies staff, prevents self-demotion and last-admin lockout', function () {
    $branch1 = Branch::create(['name' => 'Sede Comas', 'code' => 'COM', 'is_active' => true]);
    $branch2 = Branch::create(['name' => 'Sede Puente Piedra', 'code' => 'PUP', 'is_active' => true]);

    $admin1 = makeStaffApiUser('stf_admin1_u', 'admin', null, '53000001');
    $admin2 = makeStaffApiUser('stf_admin2_u', 'admin', null, '53000002');
    $secre = makeStaffApiUser('stf_53000003', 'secre', $branch1->id, '53000003');

    // Admin cannot demote themselves -> 422
    $this->actingAs($admin1)
        ->putJson(route('api.admin.staff.update', $admin1->staff), [
            'first_name' => $admin1->first_name,
            'paternal_surname' => $admin1->paternal_surname,
            'document' => $admin1->document,
            'position' => 'coord',
            'branch_id' => $branch1->id,
        ])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['position']);

    // Admin1 CAN demote Admin2 when 2 admins exist
    $this->actingAs($admin1)
        ->putJson(route('api.admin.staff.update', $admin2->staff), [
            'first_name' => 'Admin Dos',
            'paternal_surname' => 'Demoted',
            'document' => '53000002',
            'position' => 'coord',
            'branch_id' => $branch2->id,
        ])
        ->assertOk()
        ->assertJsonPath('data.position', 'coord')
        ->assertJsonPath('data.branch_id', $branch2->id);

    // Promote secre to admin (clears branch_id to null) & sync auto username when document changes
    $this->actingAs($admin1)
        ->putJson(route('api.admin.staff.update', $secre->staff), [
            'first_name' => 'Milagros',
            'paternal_surname' => 'Castro',
            'document' => '53999999',
            'position' => 'admin',
            'branch_id' => $branch1->id,
            'password' => 'claveNueva99',
        ])
        ->assertOk()
        ->assertJsonPath('data.position', 'admin')
        ->assertJsonPath('data.branch_id', null)
        ->assertJsonPath('data.username', 'stf_53999999');

    expect(Hash::check('claveNueva99', $secre->fresh()->password))->toBeTrue();
});

test('destroy and restore enforce anti-self-delete, preserve parallel roles, and handle inactive branch on restore', function () {
    $branch1 = Branch::create(['name' => 'Sede Comas', 'code' => 'COM', 'is_active' => true]);
    $branch2 = Branch::create(['name' => 'Sede Puente Piedra', 'code' => 'PUP', 'is_active' => true]);

    $admin = makeStaffApiUser('stf_admin_d', 'admin', null, '54000001');
    $coord = makeStaffApiUser('stf_coord_d', 'coord', $branch1->id, '54000002');
    Teacher::create(['user_id' => $coord->id, 'specialty' => 'Diseño']);

    // Admin cannot delete themselves -> 422
    $this->actingAs($admin)
        ->deleteJson(route('api.admin.staff.destroy', $admin->staff))
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['staff']);

    // Admin soft-deletes coord -> User and Teacher remain active
    $this->actingAs($admin)
        ->deleteJson(route('api.admin.staff.destroy', $coord->staff))
        ->assertOk();

    $this->assertSoftDeleted('staff', ['id' => $coord->staff->id]);
    $this->assertDatabaseHas('users', ['id' => $coord->id, 'deleted_at' => null]);
    $this->assertDatabaseHas('teachers', ['user_id' => $coord->id, 'deleted_at' => null]);

    // If original branch is deactivated, restore requires a new active branch_id
    $branch1->update(['is_active' => false]);
    $branch1->delete();

    $this->actingAs($admin)
        ->patchJson(route('api.admin.staff.restore', $coord->staff->id))
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['branch_id']);

    // Restoring with an active branch_id succeeds and reassigns branch
    $this->actingAs($admin)
        ->patchJson(route('api.admin.staff.restore', $coord->staff->id), [
            'branch_id' => $branch2->id,
        ])
        ->assertOk()
        ->assertJsonPath('data.is_active', true)
        ->assertJsonPath('data.branch_id', $branch2->id);

    // Restoring already active staff -> 422
    $this->actingAs($admin)
        ->patchJson(route('api.admin.staff.restore', $coord->staff->id))
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['staff']);
});
