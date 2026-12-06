<?php

declare(strict_types=1);

use App\Enums\DocumentType;
use App\Enums\StaffPosition;
use App\Models\Branch;
use App\Models\Staff;
use App\Models\Student;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;

uses(RefreshDatabase::class);

function makeWebUser(string $username, string $document): User
{
    return User::query()->create([
        'first_name' => 'Usuario',
        'paternal_surname' => 'Prueba',
        'document_type' => DocumentType::DNI,
        'document' => $document,
        'email' => "{$username}@iisep.test",
        'username' => $username,
        'password' => 'secret123',
    ]);
}

function makeWebStaffUser(string $username, string $document, ?int $branchId = null, string $position = StaffPosition::ADMIN->value): User
{
    $user = makeWebUser($username, $document);

    Staff::query()->create([
        'user_id' => $user->id,
        'branch_id' => $branchId,
        'position' => $position,
    ]);

    return $user->fresh('staff');
}

it('redirige a login a invitados en todas las páginas administrativas', function (string $uri) {
    $this->get($uri)->assertRedirect('/login');
})->with([
    '/admin',
    '/admin/sedes',
    '/admin/oferta-academica',
    '/admin/matriculas',
    '/admin/alumnos',
    '/admin/asistencias',
]);

it('bloquea con 403 a usuarios no-staff en todas las páginas administrativas', function (string $uri) {
    $studentUser = makeWebUser('web_est_block', '71110001');
    Student::query()->create(['user_id' => $studentUser->id]);

    $this->actingAs($studentUser)->get($uri)->assertForbidden();
})->with([
    '/admin',
    '/admin/sedes',
    '/admin/oferta-academica',
    '/admin/matriculas',
    '/admin/alumnos',
    '/admin/asistencias',
]);

it('renderiza los shells Inertia para el administrador global sin volcar catálogos pesados', function () {
    $admin = makeWebStaffUser('web_admin_global', '71110002', null, StaffPosition::ADMIN->value);
    $branch = Branch::query()->create([
        'name' => 'Sede Comas',
        'code' => 'COM',
        'is_active' => true,
    ]);

    $this->actingAs($admin)
        ->get('/admin')
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page->component('Admin/Index'));

    $this->actingAs($admin)
        ->get('/admin/sedes')
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('Admin/SedesAulas')
            ->where('branchId', null)
            ->where('initialEditing', false)
        );

    $this->actingAs($admin)
        ->get("/admin/sedes/{$branch->id}?edit=1")
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('Admin/SedesAulas')
            ->where('branchId', $branch->id)
            ->where('initialEditing', true)
        );

    $this->actingAs($admin)
        ->get('/admin/oferta-academica')
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page->component('Admin/OfertaAcademica'));

    $this->actingAs($admin)
        ->get('/admin/matriculas')
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('Admin/Matriculas')
            ->where('initialTab', 'inscripciones')
        );

    $this->actingAs($admin)
        ->get('/admin/matriculas?tab=aperturas')
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('Admin/Matriculas')
            ->where('initialTab', 'aperturas')
        );

    $this->actingAs($admin)
        ->get('/admin/asistencias')
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page->component('Admin/Asistencias'));
});

it('respeta el alcance por sede en las páginas Web para personal asignado a una sede', function () {
    $branchA = Branch::query()->create(['name' => 'Sede Comas', 'code' => 'COM', 'is_active' => true]);
    $branchB = Branch::query()->create(['name' => 'Sede Puente Piedra', 'code' => 'PUP', 'is_active' => true]);

    $coordA = makeWebStaffUser('web_coord_a', '71110003', $branchA->id, StaffPosition::COORD->value);

    $this->actingAs($coordA)
        ->get('/admin/sedes')
        ->assertRedirect(route('admin.sedes.show', ['branch' => $branchA->id]));

    $this->actingAs($coordA)
        ->get("/admin/sedes/{$branchA->id}")
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('Admin/SedesAulas')
            ->where('branchId', $branchA->id)
        );

    $this->actingAs($coordA)
        ->get("/admin/sedes/{$branchB->id}")
        ->assertForbidden();
});
