<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\Enums\AttendanceStatus;
use App\Enums\DayOfWeek;
use App\Enums\DocumentType;
use App\Enums\EnrollmentStatus;
use App\Enums\StudentCareerStatus;
use App\Models\Attendance;
use App\Models\Branch;
use App\Models\Career;
use App\Models\Classroom;
use App\Models\Course;
use App\Models\CourseSchedule;
use App\Models\Enrollment;
use App\Models\Module;
use App\Models\ScheduledCourse;
use App\Models\Staff;
use App\Models\Student;
use App\Models\StudentCareer;
use App\Models\Teacher;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;

uses(RefreshDatabase::class);

function makeKpiStaff(string $username, string $position, ?int $branchId): User
{
    $user = User::create([
        'first_name' => ucfirst($username),
        'paternal_surname' => 'Kpi',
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

function makeKpiStudent(string $document): Student
{
    $user = User::create([
        'first_name' => 'Alumno',
        'paternal_surname' => 'Kpi',
        'document' => $document,
        'document_type' => DocumentType::DNI,
        'username' => 'alu_kpi_'.$document,
        'password' => 'password',
    ]);

    return Student::create(['user_id' => $user->id]);
}

function makeKpiTeacher(string $document): Teacher
{
    $user = User::create([
        'first_name' => 'Docente',
        'paternal_surname' => 'Kpi',
        'document' => $document,
        'document_type' => DocumentType::DNI,
        'username' => 'doc_kpi_'.$document,
        'password' => 'password',
    ]);

    return Teacher::create(['user_id' => $user->id, 'specialty' => 'General']);
}

test('resumen kpi endpoint enforces auth and staff permissions and returns flat key-value metrics', function () {
    Carbon::setTestNow(Carbon::create(2026, 12, 6, 11, 0, 0, 'America/Lima'));

    try {
        $branch1 = Branch::create(['name' => 'Sede Comas', 'code' => 'COM', 'is_active' => true]);
        $branch2 = Branch::create(['name' => 'Sede Puente Piedra', 'code' => 'PUP', 'is_active' => true]);
        Branch::create(['name' => 'Sede Inactiva', 'code' => 'INA', 'is_active' => false]);

        $admin = makeKpiStaff('kpi_admin', 'admin', null);
        $coord1 = makeKpiStaff('kpi_coord1', 'coord', $branch1->id);
        $recep2 = makeKpiStaff('kpi_recep2', 'recep', $branch2->id);

        $st1 = makeKpiStudent('78001111');
        $st2 = makeKpiStudent('78002222');
        $st3 = makeKpiStudent('78003333');

        $t1 = makeKpiTeacher('48001111');
        $t2 = makeKpiTeacher('48002222');

        $room1 = Classroom::create(['branch_id' => $branch1->id, 'name' => 'Lab Comas', 'capacity' => 20]);
        $room2 = Classroom::create(['branch_id' => $branch2->id, 'name' => 'Lab PUP', 'capacity' => 10]);

        $career1 = Career::create(['name' => 'Computación', 'duration_in_weeks' => 48]);
        $career2 = Career::create(['name' => 'Gastronomía', 'duration_in_weeks' => 48]);
        $career1->branches()->attach([$branch1->id, $branch2->id]);
        $career2->branches()->attach([$branch2->id]);

        $mod = Module::create(['name' => 'Módulo Base', 'duration_in_weeks' => 8]);
        $course = Course::create(['module_id' => $mod->id, 'name' => 'Excel', 'duration_in_weeks' => 4, 'is_workshop' => false]);
        $workshop = Course::create(['name' => 'Barbería Express', 'duration_in_weeks' => 2, 'is_workshop' => true]);

        // 2 active openings (1 per branch) + 1 upcoming opening in branch1
        $open1 = ScheduledCourse::create(['branch_id' => $branch1->id, 'course_id' => $course->id, 'teacher_id' => $t1->id, 'start_date' => '2026-12-01', 'end_date' => '2026-12-30']);
        $open2 = ScheduledCourse::create(['branch_id' => $branch2->id, 'course_id' => $workshop->id, 'teacher_id' => $t2->id, 'start_date' => '2026-12-01', 'end_date' => '2026-12-30']);
        ScheduledCourse::create(['branch_id' => $branch1->id, 'course_id' => $course->id, 'teacher_id' => $t1->id, 'start_date' => '2026-12-20', 'end_date' => '2027-01-20']);

        CourseSchedule::create(['scheduled_course_id' => $open1->id, 'classroom_id' => $room1->id, 'day_of_week' => DayOfWeek::LUNES, 'start_time' => '09:00:00', 'end_time' => '11:00:00']);
        CourseSchedule::create(['scheduled_course_id' => $open2->id, 'classroom_id' => $room2->id, 'day_of_week' => DayOfWeek::MARTES, 'start_time' => '09:00:00', 'end_time' => '11:00:00']);

        // Enrollments: 2 active + 1 preinscrito in branch1 (2+1 = 3 / 20), 1 completado in branch2
        Enrollment::create(['scheduled_course_id' => $open1->id, 'student_id' => $st1->id, 'enrollment_date' => '2026-12-01', 'status' => EnrollmentStatus::ACTIVO]);
        Enrollment::create(['scheduled_course_id' => $open1->id, 'student_id' => $st2->id, 'enrollment_date' => '2026-12-01', 'status' => EnrollmentStatus::PREINSCRITO]);
        Enrollment::create(['scheduled_course_id' => $open2->id, 'student_id' => $st3->id, 'enrollment_date' => '2026-12-01', 'status' => EnrollmentStatus::COMPLETADO]);

        // Student careers
        StudentCareer::create(['student_id' => $st1->id, 'career_id' => $career1->id, 'branch_id' => $branch1->id, 'admission_date' => '2026-11-01', 'status' => StudentCareerStatus::ACTIVO]);
        StudentCareer::create(['student_id' => $st2->id, 'career_id' => $career1->id, 'branch_id' => $branch1->id, 'admission_date' => '2026-11-01', 'status' => StudentCareerStatus::EN_RESERVA]);
        StudentCareer::create(['student_id' => $st3->id, 'career_id' => $career2->id, 'branch_id' => $branch2->id, 'admission_date' => '2026-11-01', 'status' => StudentCareerStatus::EGRESADO]);

        // Attendances on 2026-12-06: 1 presente + 1 tardanza (cross) in branch1, 1 falta in branch2
        Attendance::create(['scheduled_course_id' => $open1->id, 'student_id' => $st1->id, 'date' => '2026-12-06', 'status' => AttendanceStatus::PRESENTE]);
        Attendance::create(['scheduled_course_id' => $open1->id, 'student_id' => $st3->id, 'date' => '2026-12-06', 'status' => AttendanceStatus::TARDANZA, 'origin_scheduled_course_id' => $open2->id]);
        Attendance::create(['scheduled_course_id' => $open2->id, 'student_id' => $st3->id, 'date' => '2026-12-06', 'status' => AttendanceStatus::FALTA]);

        // 1. Unauthenticated without Accept header -> 401 JSON
        $this->get('/api/admin/kpi')
            ->assertUnauthorized()
            ->assertHeader('content-type', 'application/json');

        // 2. Non-staff -> 403
        $this->actingAs($st1->user)
            ->getJson(route('api.admin.kpi'))
            ->assertForbidden();

        // 3. Admin global view (flat key-value JSON)
        $this->actingAs($admin)
            ->getJson(route('api.admin.kpi'))
            ->assertOk()
            ->assertExactJson([
                'date' => '2026-12-06',
                'branch_id' => null,
                'active_branches' => 2,
                'active_classrooms' => 2,
                'total_classroom_capacity' => 30,
                'active_careers' => 2,
                'active_modules' => 1,
                'active_courses' => 1,
                'active_workshops' => 1,
                'active_scheduled_courses' => 2,
                'upcoming_scheduled_courses' => 1,
                'active_enrollments' => 1,
                'pre_enrollments' => 1,
                'completed_enrollments' => 1,
                'occupancy_percentage' => 6.7,
                'total_students' => 3,
                'active_student_careers' => 1,
                'reserved_student_careers' => 1,
                'graduated_student_careers' => 1,
                'active_teachers' => 2,
                'active_staff' => 3,
                'today_attendances_total' => 3,
                'today_attendances_present' => 2,
                'today_attendances_late' => 1,
                'today_attendances_absent' => 1,
                'today_attendances_justified' => 0,
                'today_cross_attendances' => 1,
                'today_attendance_rate' => 66.7,
            ]);

        // 4. Branch staff (coord1) automatically scoped to branch1
        $this->actingAs($coord1)
            ->getJson(route('api.admin.kpi'))
            ->assertOk()
            ->assertJsonPath('branch_id', $branch1->id)
            ->assertJsonPath('active_branches', 1)
            ->assertJsonPath('active_classrooms', 1)
            ->assertJsonPath('total_classroom_capacity', 20)
            ->assertJsonPath('active_careers', 1)
            ->assertJsonPath('active_scheduled_courses', 1)
            ->assertJsonPath('upcoming_scheduled_courses', 1)
            ->assertJsonPath('occupancy_percentage', 10)
            ->assertJsonPath('total_students', 2)
            ->assertJsonPath('active_teachers', 1)
            ->assertJsonPath('active_staff', 1)
            ->assertJsonPath('today_attendances_total', 2)
            ->assertJsonPath('today_attendances_present', 2)
            ->assertJsonPath('today_attendance_rate', 100);

        // 5. Branch staff blocked from requesting another branch's KPIs (403)
        $this->actingAs($recep2)
            ->getJson(route('api.admin.kpi', ['branch_id' => $branch1->id]))
            ->assertForbidden();

        // 6. Admin can filter by branch_id and custom date
        $this->actingAs($admin)
            ->getJson(route('api.admin.kpi', ['branch_id' => $branch2->id, 'date' => '2026-12-05']))
            ->assertOk()
            ->assertJsonPath('branch_id', $branch2->id)
            ->assertJsonPath('date', '2026-12-05')
            ->assertJsonPath('today_attendances_total', 0)
            ->assertJsonPath('today_attendance_rate', 0);
    } finally {
        Carbon::setTestNow();
    }
});
