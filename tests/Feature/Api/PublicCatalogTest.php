<?php

declare(strict_types=1);

use App\Models\Branch;
use App\Models\Career;
use App\Models\Classroom;
use App\Models\Course;
use App\Models\Module;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

it('expone el catálogo público sin requerir autenticación y filtra solo sedes activas y talleres', function () {
    $branchActive = Branch::query()->create([
        'name' => 'Sede Comas',
        'code' => 'COM',
        'address' => 'Av. Túpac Amaru 3850',
        'phone' => '970 518 364',
        'is_active' => true,
    ]);
    $branchInactive = Branch::query()->create([
        'name' => 'Sede Inactiva',
        'code' => 'INA',
        'is_active' => false,
    ]);
    $branchDeleted = Branch::query()->create([
        'name' => 'Sede Eliminada',
        'code' => 'DEL',
        'is_active' => true,
    ]);
    $branchDeleted->delete();

    Classroom::query()->create(['branch_id' => $branchActive->id, 'name' => 'Lab 1', 'capacity' => 25]);
    Classroom::query()->create(['branch_id' => $branchActive->id, 'name' => 'Lab 2', 'capacity' => 20]);

    $career = Career::query()->create([
        'name' => 'Computación e Informática',
        'description' => 'Formación modular en sistemas y redes.',
        'duration_in_weeks' => 48,
    ]);
    $career->branches()->attach([$branchActive->id, $branchInactive->id]);

    $mod1 = Module::query()->create(['name' => 'Ofimática Empresarial', 'duration_in_weeks' => 8]);
    $mod2 = Module::query()->create(['name' => 'Soporte Técnico', 'duration_in_weeks' => 10]);
    $career->modules()->attach([
        $mod2->id => ['order' => 2],
        $mod1->id => ['order' => 1],
    ]);

    // Curso modular (NO debe aparecer en workshops)
    Course::query()->create([
        'module_id' => $mod1->id,
        'name' => 'Excel Avanzado',
        'duration_in_weeks' => 4,
        'is_workshop' => false,
    ]);

    // Taller libre (SÍ debe aparecer en workshops)
    $workshop = Course::query()->create([
        'module_id' => null,
        'name' => 'Barber Shop Pro',
        'description' => 'Cortes modernos y fade.',
        'duration_in_weeks' => 8,
        'is_workshop' => true,
    ]);

    // Sin autenticar y sin header Accept: application/json -> debe devolver 200 JSON igualmente
    $this->get('/api/catalogo')
        ->assertOk()
        ->assertJsonCount(1, 'branches')
        ->assertJsonPath('branches.0.id', $branchActive->id)
        ->assertJsonPath('branches.0.name', 'Sede Comas')
        ->assertJsonPath('branches.0.address', 'Av. Túpac Amaru 3850')
        ->assertJsonPath('branches.0.phone', '970 518 364')
        ->assertJsonPath('branches.0.classrooms_count', 2)
        ->assertJsonCount(1, 'careers')
        ->assertJsonPath('careers.0.name', 'Computación e Informática')
        ->assertJsonPath('careers.0.duration_in_weeks', 48)
        ->assertJsonCount(2, 'careers.0.modules')
        ->assertJsonPath('careers.0.modules.0.name', 'Ofimática Empresarial')
        ->assertJsonPath('careers.0.modules.1.name', 'Soporte Técnico')
        ->assertJsonCount(1, 'careers.0.branches')
        ->assertJsonPath('careers.0.branches.0.id', $branchActive->id)
        ->assertJsonCount(1, 'workshops')
        ->assertJsonPath('workshops.0.id', $workshop->id)
        ->assertJsonPath('workshops.0.name', 'Barber Shop Pro')
        ->assertJsonPath('workshops.0.duration_in_weeks', 8)
        ->assertJsonMissingPath('students')
        ->assertJsonMissingPath('staff');
});
