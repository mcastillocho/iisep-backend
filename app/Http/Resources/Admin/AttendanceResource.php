<?php

declare(strict_types=1);

namespace App\Http\Resources\Admin;

use App\Models\Attendance;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin Attendance
 */
class AttendanceResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'scheduled_course_id' => $this->scheduled_course_id,
            'student_id' => $this->student_id,
            'student_name' => $this->whenLoaded('student', fn () => $this->student->user?->full_name),
            'student_document' => $this->whenLoaded('student', fn () => $this->student->user?->document),
            'date' => $this->date->format('Y-m-d'),
            'status' => $this->status->value,
            'status_label' => $this->status->label(),
            'registered_at' => $this->registered_at?->timezone('America/Lima')->format('H:i'),
            'registered_by' => $this->registered_by,
            'is_cross_attendance' => $this->origin_scheduled_course_id !== null,
            'origin_scheduled_course_id' => $this->origin_scheduled_course_id,
            'origin_course_name' => $this->whenLoaded('originScheduledCourse', fn () => $this->originScheduledCourse?->course->name),
            'notes' => $this->notes,
        ];
    }
}
