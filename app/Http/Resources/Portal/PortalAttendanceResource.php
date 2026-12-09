<?php

declare(strict_types=1);

namespace App\Http\Resources\Portal;

use App\Models\Attendance;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin Attendance
 */
class PortalAttendanceResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $scheduledCourse = $this->relationLoaded('scheduledCourse') ? $this->scheduledCourse : null;
        $originCourse = $this->relationLoaded('originScheduledCourse') ? $this->originScheduledCourse : null;

        return [
            'id' => $this->id,
            'scheduled_course_id' => $this->scheduled_course_id,
            'course_name' => $scheduledCourse !== null && $scheduledCourse->relationLoaded('course')
                ? $scheduledCourse->course->name
                : null,
            'branch_name' => $scheduledCourse !== null && $scheduledCourse->relationLoaded('branch')
                ? $scheduledCourse->branch->name
                : null,
            'date' => $this->date->format('Y-m-d'),
            'status' => $this->status->value,
            'status_label' => $this->status->label(),
            'registered_at' => $this->registered_at?->timezone('America/Lima')->format('H:i'),
            'notes' => $this->notes,
            'is_cross_attendance' => $this->origin_scheduled_course_id !== null,
            'origin_scheduled_course_id' => $this->origin_scheduled_course_id,
            'origin_course_name' => $originCourse !== null && $originCourse->relationLoaded('course')
                ? $originCourse->course->name
                : null,
        ];
    }
}
