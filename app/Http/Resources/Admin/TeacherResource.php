<?php

declare(strict_types=1);

namespace App\Http\Resources\Admin;

use App\Models\CourseSchedule;
use App\Models\ScheduledCourse;
use App\Models\Teacher;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin Teacher
 */
class TeacherResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'user_id' => $this->user_id,
            'first_name' => $this->user?->first_name,
            'paternal_surname' => $this->user?->paternal_surname,
            'maternal_surname' => $this->user?->maternal_surname,
            'full_name' => $this->user?->full_name,
            'document_type' => $this->user?->document_type->value,
            'document' => $this->user?->document,
            'birth_date' => $this->user?->birth_date?->format('Y-m-d'),
            'email' => $this->user?->email,
            'phone' => $this->user?->phone,
            'username' => $this->user?->username,
            'specialty' => $this->specialty,
            'is_active' => $this->deleted_at === null,
            'deleted_at' => $this->deleted_at?->toIso8601String(),
            'active_courses_count' => $this->whenCounted('scheduledCourses'),
            'scheduled_courses' => $this->whenLoaded('scheduledCourses', fn (): array => array_values(
                $this->scheduledCourses->map(fn (ScheduledCourse $sc): array => [
                    'id' => $sc->id,
                    'branch_id' => $sc->branch_id,
                    'branch_name' => $sc->branch->name,
                    'course_id' => $sc->course_id,
                    'course_name' => $sc->course->name,
                    'start_date' => $sc->start_date->format('Y-m-d'),
                    'end_date' => $sc->end_date->format('Y-m-d'),
                    'schedules' => array_values($sc->schedules->map(fn (CourseSchedule $s): array => [
                        'day_of_week' => $s->day_of_week->value,
                        'day_label' => $s->day_of_week->label(),
                        'start_time' => substr((string) $s->start_time, 0, 5),
                        'end_time' => substr((string) $s->end_time, 0, 5),
                        'classroom_name' => $s->classroom?->name,
                    ])->all()),
                ])->all()
            )),
        ];
    }
}
