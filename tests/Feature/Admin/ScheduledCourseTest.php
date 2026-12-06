<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\Enums\AttendanceStatus;
use App\Enums\DocumentType;
use App\Enums\EnrollmentStatus;
use App\Models\Attendance;
use App\Models\Branch;
use App\Models\Classroom;
use App\Models\Course;
use App\Models\Enrollment;
use App\Models\ScheduledCourse;
use App\Models\Staff;
use App\Models\Student;
use App\Models\Teacher;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;

uses(RefreshDatabase::class);

function makeScRestStaff(string $username, string $position, ?int $branchId): User
{
    $user = User::create([
        'first_name' => ucfirst($username),
        'paternal_surname' => 'Sched',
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

test('cursos-aperturados api enforces permissions, auto end_date, schedule conflicts, capacity lock, and safe delete', function () {
    Carbon::setTestNow(Carbon::create(2026, 12, 6, 10, 0, 0, 'America/Lima'));

    try {
        $branch1 = Branch::create(['name' => 'Sede Comas', 'code' => 'COM', 'is_active' => true]);
        $branch2 = Branch::create(['name' => 'Sede Puente Piedra', 'code' => 'PUP', 'is_active' => true]);

        $admin = makeScRestStaff('scr_admin', 'admin', null);
        $coord1 = makeScRestStaff('scr_coord1', 'coord', $branch1->id);
        $secre1 = makeScRestStaff('scr_secre1', 'secre', $branch1->id);

        $room1 = Classroom::create(['branch_id' => $branch1->id, 'name' => 'Lab 1', 'capacity' => 20]);
        $smallRoom = Classroom::create(['branch_id' => $branch1->id, 'name' => 'Sala Mini', 'capacity' => 1]);
        $room2 = Classroom::create(['branch_id' => $branch2->id, 'name' => 'Lab PUP', 'capacity' => 20]);

        $course = Course::create(['name' => 'Redes LAN', 'duration_in_weeks' => 4, 'is_workshop' => false]);
        $otherCourse = Course::create(['name' => 'Excel Pro', 'duration_in_weeks' => 4, 'is_workshop' => false]);

        $teacherUser = User::create([
            'first_name' => 'Marco',
            'paternal_surname' => 'Rojas',
            'document' => '49100001',
            'document_type' => DocumentType::DNI,
            'username' => 'doc_scr_1',
            'password' => 'password',
        ]);
        $teacher = Teacher::create(['user_id' => $teacherUser->id, 'specialty' => 'TI']);

        // 401 JSON without Accept header
        $this->get('/api/admin/cursos-aperturados')
            ->assertUnauthorized()
            ->assertHeader('content-type', 'application/json');

        // Secre blocked on store (403)
        $this->actingAs($secre1)
            ->postJson(route('api.admin.scheduled-courses.store'), [
                'course_id' => $course->id,
                'classroom_id' => $room1->id,
                'start_date' => '2026-12-01',
                'days' => ['lunes'],
                'start_time' => '09:00',
                'end_time' => '11:00',
            ])
            ->assertForbidden();

        // Coord1 creates multi-day opening -> auto end_date = 2026-12-01 + 4 weeks = 2026-12-29
        $res = $this->actingAs($coord1)
            ->postJson(route('api.admin.scheduled-courses.store'), [
                'course_id' => $course->id,
                'classroom_id' => $room1->id,
                'teacher_id' => $teacher->id,
                'start_date' => '2026-12-01',
                'days' => ['lunes', 'miercoles'],
                'start_time' => '09:00',
                'end_time' => '11:00',
            ])
            ->assertCreated()
            ->assertJsonPath('data.end_date', '2026-12-29')
            ->assertJsonCount(2, 'data.schedules');

        $sc = ScheduledCourse::findOrFail((int) $res->json('data.id'));

        // Classroom conflict rejected (422)
        $this->actingAs($coord1)
            ->postJson(route('api.admin.scheduled-courses.store'), [
                'course_id' => $otherCourse->id,
                'classroom_id' => $room1->id,
                'start_date' => '2026-12-10',
                'days' => ['lunes'],
                'start_time' => '10:00',
                'end_time' => '12:00',
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['classroom_id']);

        // Cross-branch teacher conflict rejected (422)
        $this->actingAs($admin)
            ->postJson(route('api.admin.scheduled-courses.store'), [
                'course_id' => $otherCourse->id,
                'branch_id' => $branch2->id,
                'classroom_id' => $room2->id,
                'teacher_id' => $teacher->id,
                'start_date' => '2026-12-10',
                'days' => ['miercoles'],
                'start_time' => '10:00',
                'end_time' => '12:00',
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['teacher_id']);

        // Index + status=vigente + show
        $this->actingAs($coord1)
            ->getJson(route('api.admin.scheduled-courses.index', ['status' => 'vigente']))
            ->assertOk()
            ->assertJsonCount(1, 'data');

        $this->actingAs($coord1)
            ->getJson(route('api.admin.scheduled-courses.show', $sc))
            ->assertOk()
            ->assertJsonPath('data.classroom_id', $room1->id);

        // Attach 2 active enrollments -> cannot shrink to capacity 1 classroom or change course_id or destroy
        $st1 = Student::create(['user_id' => User::create(['first_name' => 'A', 'paternal_surname' => 'B', 'document' => '79200001', 'document_type' => DocumentType::DNI, 'username' => 's_scr_1', 'password' => 'p'])->id]);
        $st2 = Student::create(['user_id' => User::create(['first_name' => 'C', 'paternal_surname' => 'D', 'document' => '79200002', 'document_type' => DocumentType::DNI, 'username' => 's_scr_2', 'password' => 'p'])->id]);

        Enrollment::create(['scheduled_course_id' => $sc->id, 'student_id' => $st1->id, 'enrollment_date' => '2026-12-01', 'status' => EnrollmentStatus::ACTIVO]);
        Enrollment::create(['scheduled_course_id' => $sc->id, 'student_id' => $st2->id, 'enrollment_date' => '2026-12-01', 'status' => EnrollmentStatus::ACTIVO]);

        $this->actingAs($coord1)
            ->putJson(route('api.admin.scheduled-courses.update', $sc), [
                'course_id' => $course->id,
                'classroom_id' => $smallRoom->id,
                'start_date' => '2026-12-01',
                'days' => ['lunes'],
                'start_time' => '09:00',
                'end_time' => '11:00',
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['classroom_id']);

        $this->actingAs($coord1)
            ->deleteJson(route('api.admin.scheduled-courses.destroy', $sc))
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['scheduled_course']);

        // Attendance check on destroy
        $scAtt = ScheduledCourse::create(['branch_id' => $branch1->id, 'course_id' => $otherCourse->id, 'start_date' => '2026-12-01', 'end_date' => '2026-12-29']);
        Attendance::create(['scheduled_course_id' => $scAtt->id, 'student_id' => $st1->id, 'date' => '2026-12-05', 'status' => AttendanceStatus::PRESENTE]);

        $this->actingAs($coord1)
            ->deleteJson(route('api.admin.scheduled-courses.destroy', $scAtt))
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['scheduled_course']);

        // Empty opening deletes cleanly
        $scEmpty = ScheduledCourse::create(['branch_id' => $branch1->id, 'course_id' => $otherCourse->id, 'start_date' => '2026-12-01', 'end_date' => '2026-12-29']);
        $this->actingAs($coord1)
            ->deleteJson(route('api.admin.scheduled-courses.destroy', $scEmpty))
            ->assertOk();
        $this->assertSoftDeleted('scheduled_courses', ['id' => $scEmpty->id]);
    } finally {
        Carbon::setTestNow();
    }
});
