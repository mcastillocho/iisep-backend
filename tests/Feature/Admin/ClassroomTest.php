<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\Enums\DayOfWeek;
use App\Enums\DocumentType;
use App\Models\Branch;
use App\Models\Classroom;
use App\Models\Course;
use App\Models\CourseSchedule;
use App\Models\ScheduledCourse;
use App\Models\Staff;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;

uses(RefreshDatabase::class);

function makeClassroomRestStaff(string $username, string $position, ?int $branchId): User
{
    $user = User::create([
        'first_name' => ucfirst($username),
        'paternal_surname' => 'Classroom',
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

test('aulas api enforces permissions, uniqueness, schedule lookup, transfer block, and soft delete', function () {
    Carbon::setTestNow(Carbon::create(2026, 12, 6, 10, 0, 0, 'America/Lima'));

    try {
        $branch1 = Branch::create(['name' => 'Sede Comas', 'code' => 'COM', 'is_active' => true]);
        $branch2 = Branch::create(['name' => 'Sede Puente Piedra', 'code' => 'PUP', 'is_active' => true]);

        $admin = makeClassroomRestStaff('cl_admin', 'admin', null);
        $coord1 = makeClassroomRestStaff('cl_coord1', 'coord', $branch1->id);
        $secre1 = makeClassroomRestStaff('cl_secre1', 'secre', $branch1->id);
        $recep1 = makeClassroomRestStaff('cl_recep1', 'recep', $branch1->id);

        // Secre & Recep cannot create classrooms (403)
        $this->actingAs($secre1)
            ->postJson(route('api.admin.classrooms.store'), ['name' => 'Aula X', 'branch_id' => $branch1->id, 'capacity' => 20])
            ->assertForbidden();

        // Coord creates classroom in own branch (201)
        $createdRes = $this->actingAs($coord1)
            ->postJson(route('api.admin.classrooms.store'), ['name' => 'Lab Redes', 'capacity' => 24])
            ->assertCreated()
            ->assertJsonPath('data.branch_id', $branch1->id)
            ->assertJsonPath('data.capacity', 24);

        $roomId = (int) $createdRes->json('data.id');
        $room = Classroom::findOrFail($roomId);

        // Duplicate name in same branch -> 422
        $this->actingAs($coord1)
            ->postJson(route('api.admin.classrooms.store'), ['name' => 'Lab Redes', 'capacity' => 20])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['name']);

        // List & show scoped to branch
        $this->actingAs($recep1)
            ->getJson(route('api.admin.classrooms.index', ['per_page' => 10]))
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('meta.total', 1);

        $this->actingAs($recep1)
            ->getJson(route('api.admin.classrooms.index', ['branch_id' => $branch2->id]))
            ->assertForbidden();

        // Secre can ONLY update capacity (name ignored)
        $this->actingAs($secre1)
            ->putJson(route('api.admin.classrooms.update', $room), ['name' => 'Hack Name', 'capacity' => 28])
            ->assertOk()
            ->assertJsonPath('data.name', 'Lab Redes')
            ->assertJsonPath('data.capacity', 28);

        // Attach active schedule + a soft-deleted scheduled course
        $course = Course::create(['name' => 'Cableado', 'duration_in_weeks' => 4, 'is_workshop' => false]);
        $scActive = ScheduledCourse::create(['branch_id' => $branch1->id, 'course_id' => $course->id, 'start_date' => '2026-12-01', 'end_date' => '2026-12-30']);
        $scDeleted = ScheduledCourse::create(['branch_id' => $branch1->id, 'course_id' => $course->id, 'start_date' => '2026-12-01', 'end_date' => '2026-12-30']);

        CourseSchedule::create(['scheduled_course_id' => $scActive->id, 'classroom_id' => $room->id, 'day_of_week' => DayOfWeek::LUNES, 'start_time' => '09:00:00', 'end_time' => '11:00:00']);
        CourseSchedule::create(['scheduled_course_id' => $scDeleted->id, 'classroom_id' => $room->id, 'day_of_week' => DayOfWeek::MARTES, 'start_time' => '09:00:00', 'end_time' => '11:00:00']);
        $scDeleted->delete();

        // Horarios excludes soft-deleted scheduled course
        $this->actingAs($recep1)
            ->getJson(route('api.admin.classrooms.schedules', $room))
            ->assertOk()
            ->assertJsonCount(1, 'schedules')
            ->assertJsonPath('schedules.0.course_name', 'Cableado')
            ->assertJsonPath('schedules.0.status', 'en_curso');

        // Admin blocked from transferring classroom with schedules (422) & deleting (422)
        $this->actingAs($admin)
            ->putJson(route('api.admin.classrooms.update', $room), ['name' => 'Lab Redes', 'capacity' => 28, 'branch_id' => $branch2->id])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['branch_id']);

        $this->actingAs($admin)
            ->deleteJson(route('api.admin.classrooms.destroy', $room))
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['classroom']);

        // Create empty classroom, transfer to branch2 as Admin, then soft-delete & reuse name
        $emptyRoom = Classroom::create(['branch_id' => $branch1->id, 'name' => 'Aula Temporal', 'capacity' => 15]);

        $this->actingAs($admin)
            ->putJson(route('api.admin.classrooms.update', $emptyRoom), ['name' => 'Aula Temporal', 'capacity' => 18, 'branch_id' => $branch2->id])
            ->assertOk()
            ->assertJsonPath('data.branch_id', $branch2->id);

        $this->actingAs($admin)
            ->deleteJson(route('api.admin.classrooms.destroy', $emptyRoom))
            ->assertOk();

        $this->assertSoftDeleted('classrooms', ['id' => $emptyRoom->id]);

        // Name reuse in branch2 succeeds thanks to partial unique index
        $this->actingAs($admin)
            ->postJson(route('api.admin.classrooms.store'), ['name' => 'Aula Temporal', 'branch_id' => $branch2->id, 'capacity' => 20])
            ->assertCreated();
    } finally {
        Carbon::setTestNow();
    }
});
