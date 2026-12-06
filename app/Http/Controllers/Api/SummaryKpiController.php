<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Enums\AttendanceStatus;
use App\Enums\EnrollmentStatus;
use App\Enums\StudentCareerStatus;
use App\Http\Controllers\Controller;
use App\Http\Resources\Admin\SummaryKpiResource;
use App\Models\Attendance;
use App\Models\Branch;
use App\Models\Career;
use App\Models\Classroom;
use App\Models\Course;
use App\Models\Enrollment;
use App\Models\Module;
use App\Models\ScheduledCourse;
use App\Models\Staff;
use App\Models\Student;
use App\Models\StudentCareer;
use App\Models\Teacher;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;

class SummaryKpiController extends Controller
{
    /**
     * Devuelve los KPIs consolidados en formato plano clave-valor respetando permisos y alcance de sede.
     */
    public function __invoke(Request $request): JsonResponse
    {
        $staff = $request->user()?->staff;
        abort_if(! $staff instanceof Staff, 403, 'Acceso restringido al personal administrativo.');

        $todayInPeru = Carbon::now('America/Lima')->toDateString();

        $validated = $request->validate([
            'branch_id' => ['nullable', 'integer', Rule::exists('branches', 'id')->whereNull('deleted_at')->where('is_active', true)],
            'date' => ['nullable', 'date_format:Y-m-d'],
        ]);

        $targetDate = isset($validated['date']) ? (string) $validated['date'] : $todayInPeru;
        $requestedBranchId = isset($validated['branch_id']) ? (int) $validated['branch_id'] : null;

        if (! $staff->isAdmin()) {
            abort_if($staff->branch_id === null, 403, 'Tu perfil administrativo no tiene una sede asignada.');

            if ($requestedBranchId !== null && $requestedBranchId !== $staff->branch_id) {
                abort(403, 'No tienes permisos para consultar KPIs de otra sede.');
            }

            $branchId = $staff->branch_id;
        } else {
            $branchId = $requestedBranchId;
        }

        // 1. Infraestructura
        $activeBranches = Branch::query()
            ->where('is_active', true)
            ->when($branchId !== null, fn (Builder $q) => $q->whereKey($branchId))
            ->count();

        $classroomBase = Classroom::query()
            ->whereHas('branch', fn (Builder $q) => $q->where('is_active', true))
            ->when($branchId !== null, fn (Builder $q) => $q->where('branch_id', $branchId));

        $activeClassrooms = (clone $classroomBase)->count();
        $totalClassroomCapacity = (int) ((clone $classroomBase)->sum('capacity') ?: 0);

        // 2. Oferta Académica
        $activeCareers = Career::query()
            ->when(
                $branchId !== null,
                fn (Builder $q) => $q->whereHas('branches', fn (Builder $b) => $b->where('branches.id', $branchId))
            )
            ->count();

        $activeModules = Module::query()->count();
        $activeCourses = Course::query()->where('is_workshop', false)->count();
        $activeWorkshops = Course::query()->where('is_workshop', true)->count();

        // 3. Aperturas y ocupación
        $scheduledBase = ScheduledCourse::query()
            ->whereHas('branch', fn (Builder $q) => $q->where('is_active', true))
            ->whereHas('course')
            ->when($branchId !== null, fn (Builder $q) => $q->where('branch_id', $branchId));

        $activeScheduledCoursesQuery = (clone $scheduledBase)
            ->whereDate('start_date', '<=', $targetDate)
            ->whereDate('end_date', '>=', $targetDate);

        $activeScheduledCourses = (clone $activeScheduledCoursesQuery)->count();
        $upcomingScheduledCourses = (clone $scheduledBase)
            ->whereDate('start_date', '>', $targetDate)
            ->count();

        // Ocupación de vacantes sobre aperturas vigentes en targetDate
        $activeScheduledRows = (clone $activeScheduledCoursesQuery)
            ->select(['id'])
            ->with([
                'schedules:id,scheduled_course_id,classroom_id',
                'schedules.classroom:id,capacity',
            ])
            ->withCount([
                'enrollments' => fn (Builder $q) => $q->whereIn('status', [
                    EnrollmentStatus::ACTIVO->value,
                    EnrollmentStatus::PREINSCRITO->value,
                ]),
            ])
            ->get();

        $occupiedSeatsSum = 0;
        $availableCapacitySum = 0;

        foreach ($activeScheduledRows as $sc) {
            $capacity = $sc->schedules->first()?->classroom?->capacity;
            if ($capacity !== null && $capacity > 0) {
                $availableCapacitySum += $capacity;
                $occupiedSeatsSum += (int) $sc->enrollments_count;
            }
        }

        $occupancyPercentage = $availableCapacitySum > 0
            ? round(min(100.0, ($occupiedSeatsSum / $availableCapacitySum) * 100), 1)
            : 0.0;

        // 4. Matrículas
        $enrollmentBase = Enrollment::query()
            ->whereHas('scheduledCourse', function (Builder $q) use ($branchId): void {
                $q->whereHas('branch', fn (Builder $b) => $b->where('is_active', true))
                    ->when($branchId !== null, fn (Builder $sc) => $sc->where('branch_id', $branchId));
            });

        $activeEnrollments = (clone $enrollmentBase)->where('status', EnrollmentStatus::ACTIVO->value)->count();
        $preEnrollments = (clone $enrollmentBase)->where('status', EnrollmentStatus::PREINSCRITO->value)->count();
        $completedEnrollments = (clone $enrollmentBase)
            ->whereIn('status', [EnrollmentStatus::COMPLETADO->value, EnrollmentStatus::CONVALIDADO->value])
            ->count();

        // 5. Estudiantes, expedientes de carrera, docentes y staff
        if ($branchId === null) {
            $totalStudents = Student::query()->count();
            $activeTeachers = Teacher::query()->count();
            $activeStaff = Staff::query()->count();
        } else {
            $totalStudents = Student::query()
                ->where(function (Builder $q) use ($branchId): void {
                    $q->whereHas('enrollments.scheduledCourse', fn (Builder $sc) => $sc->where('branch_id', $branchId))
                        ->orWhereHas('studentCareers', fn (Builder $sc) => $sc->where('branch_id', $branchId));
                })
                ->count();

            $activeTeachers = Teacher::query()
                ->whereHas('scheduledCourses', fn (Builder $sc) => $sc->where('branch_id', $branchId))
                ->count();

            $activeStaff = Staff::query()->where('branch_id', $branchId)->count();
        }

        $studentCareerBase = StudentCareer::query()
            ->whereHas('branch', fn (Builder $q) => $q->where('is_active', true))
            ->when($branchId !== null, fn (Builder $q) => $q->where('branch_id', $branchId));

        $activeStudentCareers = (clone $studentCareerBase)->where('status', StudentCareerStatus::ACTIVO->value)->count();
        $reservedStudentCareers = (clone $studentCareerBase)->where('status', StudentCareerStatus::EN_RESERVA->value)->count();
        $graduatedStudentCareers = (clone $studentCareerBase)
            ->whereIn('status', [StudentCareerStatus::EGRESADO->value, StudentCareerStatus::TITULADO->value])
            ->count();

        // 6. Asistencias de la fecha
        $attendanceBase = Attendance::query()
            ->whereDate('date', $targetDate)
            ->whereHas('scheduledCourse', function (Builder $q) use ($branchId): void {
                $q->whereHas('branch', fn (Builder $b) => $b->where('is_active', true))
                    ->when($branchId !== null, fn (Builder $sc) => $sc->where('branch_id', $branchId));
            });

        $todayAttendancesTotal = (clone $attendanceBase)->count();
        $todayAttendancesLate = (clone $attendanceBase)->where('status', AttendanceStatus::TARDANZA->value)->count();
        $todayAttendancesPresent = (clone $attendanceBase)
            ->whereIn('status', [AttendanceStatus::PRESENTE->value, AttendanceStatus::TARDANZA->value])
            ->count();
        $todayAttendancesAbsent = (clone $attendanceBase)->where('status', AttendanceStatus::FALTA->value)->count();
        $todayAttendancesJustified = (clone $attendanceBase)->where('status', AttendanceStatus::JUSTIFICADO->value)->count();
        $todayCrossAttendances = (clone $attendanceBase)->whereNotNull('origin_scheduled_course_id')->count();

        $todayAttendanceRate = $todayAttendancesTotal > 0
            ? round(($todayAttendancesPresent / $todayAttendancesTotal) * 100, 1)
            : 0.0;

        $kpis = [
            'date' => $targetDate,
            'branch_id' => $branchId,
            'active_branches' => $activeBranches,
            'active_classrooms' => $activeClassrooms,
            'total_classroom_capacity' => $totalClassroomCapacity,
            'active_careers' => $activeCareers,
            'active_modules' => $activeModules,
            'active_courses' => $activeCourses,
            'active_workshops' => $activeWorkshops,
            'active_scheduled_courses' => $activeScheduledCourses,
            'upcoming_scheduled_courses' => $upcomingScheduledCourses,
            'active_enrollments' => $activeEnrollments,
            'pre_enrollments' => $preEnrollments,
            'completed_enrollments' => $completedEnrollments,
            'occupancy_percentage' => $occupancyPercentage,
            'total_students' => $totalStudents,
            'active_student_careers' => $activeStudentCareers,
            'reserved_student_careers' => $reservedStudentCareers,
            'graduated_student_careers' => $graduatedStudentCareers,
            'active_teachers' => $activeTeachers,
            'active_staff' => $activeStaff,
            'today_attendances_total' => $todayAttendancesTotal,
            'today_attendances_present' => $todayAttendancesPresent,
            'today_attendances_late' => $todayAttendancesLate,
            'today_attendances_absent' => $todayAttendancesAbsent,
            'today_attendances_justified' => $todayAttendancesJustified,
            'today_cross_attendances' => $todayCrossAttendances,
            'today_attendance_rate' => $todayAttendanceRate,
        ];

        return response()->json((new SummaryKpiResource($kpis))->resolve($request));
    }
}
