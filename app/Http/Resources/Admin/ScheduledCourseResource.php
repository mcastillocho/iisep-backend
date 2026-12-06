<?php

declare(strict_types=1);

namespace App\Http\Resources\Admin;

use App\Models\CourseSchedule;
use App\Models\ScheduledCourse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin ScheduledCourse
 */
class ScheduledCourseResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $firstSchedule = $this->relationLoaded('schedules') ? $this->schedules->first() : null;
        $classroom = $firstSchedule?->classroom;

        return [
            'id' => $this->id,
            'branch_id' => $this->branch_id,
            'branch_name' => $this->whenLoaded('branch', fn () => $this->branch->name),
            'course_id' => $this->course_id,
            'course_name' => $this->whenLoaded('course', fn () => $this->course->name),
            'module_id' => $this->whenLoaded('course', fn () => $this->course->module_id),
            'module_name' => $this->whenLoaded('course', fn () => $this->course->module?->name),
            'is_workshop' => $this->whenLoaded('course', fn (): bool => (bool) $this->course->is_workshop),
            'teacher_id' => $this->teacher_id,
            'teacher_name' => $this->whenLoaded('teacher', fn () => $this->teacher?->user?->full_name),
            'classroom_id' => $classroom?->id,
            'classroom_name' => $classroom?->name,
            'capacity' => $classroom?->capacity,
            'start_date' => $this->start_date->format('Y-m-d'),
            'end_date' => $this->end_date->format('Y-m-d'),
            'active_enrollments_count' => $this->whenCounted('enrollments'),
            'schedules' => $this->whenLoaded('schedules', fn (): array => array_values(
                $this->schedules->map(fn (CourseSchedule $schedule): array => [
                    'id' => $schedule->id,
                    'classroom_id' => $schedule->classroom_id,
                    'classroom_name' => $schedule->classroom?->name,
                    'day_of_week' => $schedule->day_of_week->value,
                    'day_label' => $schedule->day_of_week->label(),
                    'start_time' => substr((string) $schedule->start_time, 0, 5),
                    'end_time' => substr((string) $schedule->end_time, 0, 5),
                ])->all()
            )),
        ];
    }
}
