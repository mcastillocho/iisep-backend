<?php

declare(strict_types=1);

namespace App\Http\Resources\Portal;

use App\Enums\EnrollmentStatus;
use App\Models\Attendance;
use App\Models\CourseSchedule;
use App\Models\Enrollment;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin Enrollment
 */
class PortalEnrollmentResource extends JsonResource
{
    /**
     * @param  array{total: int, presente: int, tardanza: int, falta: int, justificado: int}  $attendanceSummary
     * @param  Collection<int, Attendance>|null  $attendances
     */
    public function __construct(
        Enrollment $resource,
        protected bool $canManage,
        protected array $attendanceSummary = [
            'total' => 0,
            'presente' => 0,
            'tardanza' => 0,
            'falta' => 0,
            'justificado' => 0,
        ],
        protected ?Collection $attendances = null,
    ) {
        parent::__construct($resource);
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $scheduledCourse = $this->relationLoaded('scheduledCourse') ? $this->scheduledCourse : null;
        $schedules = $scheduledCourse !== null && $scheduledCourse->relationLoaded('schedules')
            ? $scheduledCourse->schedules
            : null;
        $firstSchedule = $schedules?->first();

        $payload = [
            'id' => $this->id,
            'student_id' => $this->student_id,
            'scheduled_course_id' => $this->scheduled_course_id,
            'student_career_id' => $this->student_career_id,
            'module_id' => $this->module_id,
            'guardian_id' => $this->guardian_id,
            'has_guardian' => $this->guardian_id !== null,
            'enrollment_date' => $this->enrollment_date->format('Y-m-d'),
            'status' => $this->status->value,
            'status_label' => $this->status->label(),
            'notes' => $this->notes,
            'can_modify' => $this->canManage && $this->status === EnrollmentStatus::PREINSCRITO,
            'branch_id' => $scheduledCourse?->branch_id,
            'branch_name' => $scheduledCourse !== null && $scheduledCourse->relationLoaded('branch')
                ? $scheduledCourse->branch->name
                : null,
            'course_id' => $scheduledCourse?->course_id,
            'course_name' => $scheduledCourse !== null && $scheduledCourse->relationLoaded('course')
                ? $scheduledCourse->course->name
                : null,
            'module_name' => $scheduledCourse !== null && $scheduledCourse->relationLoaded('course')
                ? $scheduledCourse->course->module?->name
                : null,
            'is_workshop' => $scheduledCourse !== null && $scheduledCourse->relationLoaded('course')
                ? (bool) $scheduledCourse->course->is_workshop
                : false,
            'teacher_name' => $scheduledCourse !== null && $scheduledCourse->relationLoaded('teacher')
                ? $scheduledCourse->teacher?->user?->full_name
                : null,
            'classroom_name' => $firstSchedule?->classroom?->name,
            'start_date' => $scheduledCourse?->start_date->format('Y-m-d'),
            'end_date' => $scheduledCourse?->end_date->format('Y-m-d'),
            'schedules' => $schedules !== null ? array_values(
                $schedules->map(static fn (CourseSchedule $schedule): array => [
                    'id' => $schedule->id,
                    'classroom_id' => $schedule->classroom_id,
                    'classroom_name' => $schedule->classroom?->name,
                    'day_of_week' => $schedule->day_of_week->value,
                    'day_label' => $schedule->day_of_week->label(),
                    'start_time' => substr((string) $schedule->start_time, 0, 5),
                    'end_time' => substr((string) $schedule->end_time, 0, 5),
                ])->all()
            ) : [],
            'attendance_summary' => $this->attendanceSummary,
        ];

        if ($this->attendances !== null) {
            $payload['attendances'] = PortalAttendanceResource::collection($this->attendances)->resolve($request);
        }

        return $payload;
    }
}
