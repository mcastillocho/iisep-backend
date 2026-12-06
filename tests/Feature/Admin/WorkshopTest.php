<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\Enums\DocumentType;
use App\Models\Branch;
use App\Models\Course;
use App\Models\Module;
use App\Models\ScheduledCourse;
use App\Models\Staff;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;

uses(RefreshDatabase::class);

function makeWorkshopRestStaff(string $username, string $position, ?int $branchId): User
{
    $user = User::create([
        'first_name' => ucfirst($username),
        'paternal_surname' => 'Workshop',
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

test('talleres api supports filters, auto-unlinking, active-cycle structural lock, and safe delete', function () {
    Carbon::setTestNow(Carbon::create(2026, 12, 6, 10, 0, 0, 'America/Lima'));

    try {
        $branch = Branch::create(['name' => 'Sede Comas', 'code' => 'COM', 'is_active' => true]);
        $admin = makeWorkshopRestStaff('wk_admin', 'admin', null);
        $coord = makeWorkshopRestStaff('wk_coord', 'coord', $branch->id);

        $mod1 = Module::create(['name' => 'Módulo 1', 'duration_in_weeks' => 8]);
        $mod2 = Module::create(['name' => 'Módulo 2', 'duration_in_weeks' => 8]);

        // 401 JSON without Accept header
        $this->get('/api/admin/talleres')
            ->assertUnauthorized()
            ->assertHeader('content-type', 'application/json');

        // Coord blocked on write (403)
        $this->actingAs($coord)
            ->postJson(route('api.admin.workshops.store'), ['name' => 'No', 'duration_in_weeks' => 4])
            ->assertForbidden();

        // Creating a workshop forces module_id = null even if module_id was sent
        $resWk = $this->actingAs($admin)
            ->postJson(route('api.admin.workshops.store'), [
                'name' => 'Barbería Práctica',
                'duration_in_weeks' => 4,
                'is_workshop' => true,
                'module_id' => $mod1->id,
            ])
            ->assertCreated()
            ->assertJsonPath('data.is_workshop', true)
            ->assertJsonPath('data.module_id', null);

        $workshop = Course::findOrFail((int) $resWk->json('data.id'));

        // Creating a modular course binds module_id
        $resCourse = $this->actingAs($admin)
            ->postJson(route('api.admin.workshops.store'), [
                'name' => 'Ensamblaje PC',
                'duration_in_weeks' => 4,
                'is_workshop' => false,
                'module_id' => $mod1->id,
            ])
            ->assertCreated()
            ->assertJsonPath('data.is_workshop', false)
            ->assertJsonPath('data.module_id', $mod1->id);

        $course = Course::findOrFail((int) $resCourse->json('data.id'));

        // Staff filters by is_workshop and module_id
        $this->actingAs($coord)
            ->getJson(route('api.admin.workshops.index', ['is_workshop' => 1]))
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $workshop->id);

        $this->actingAs($coord)
            ->getJson(route('api.admin.workshops.show', $course))
            ->assertOk()
            ->assertJsonPath('data.module_name', 'Módulo 1');

        // Direct module reassignment succeeds when no active scheduled courses exist
        $this->actingAs($admin)
            ->putJson(route('api.admin.workshops.update', $course), [
                'name' => 'Ensamblaje PC',
                'duration_in_weeks' => 4,
                'is_workshop' => false,
                'module_id' => $mod2->id,
            ])
            ->assertOk()
            ->assertJsonPath('data.module_id', $mod2->id);

        // Attach active scheduled course -> structural change (module_id or is_workshop) is blocked (422)
        ScheduledCourse::create([
            'branch_id' => $branch->id,
            'course_id' => $course->id,
            'start_date' => '2026-12-01',
            'end_date' => '2026-12-30',
        ]);

        $this->actingAs($admin)
            ->putJson(route('api.admin.workshops.update', $course), [
                'name' => 'Ensamblaje PC',
                'duration_in_weeks' => 4,
                'is_workshop' => true,
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['module_id']);

        // Non-structural edit (name/description) still allowed during active course
        $this->actingAs($admin)
            ->putJson(route('api.admin.workshops.update', $course), [
                'name' => 'Ensamblaje PC Pro',
                'duration_in_weeks' => 4,
                'is_workshop' => false,
                'module_id' => $mod2->id,
            ])
            ->assertOk()
            ->assertJsonPath('data.name', 'Ensamblaje PC Pro');

        // Destroy blocked when scheduledCourses exist (422), allowed when empty
        $this->actingAs($admin)
            ->deleteJson(route('api.admin.workshops.destroy', $course))
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['workshop']);

        $this->actingAs($admin)
            ->deleteJson(route('api.admin.workshops.destroy', $workshop))
            ->assertOk();

        $this->assertSoftDeleted('courses', ['id' => $workshop->id]);
    } finally {
        Carbon::setTestNow();
    }
});
