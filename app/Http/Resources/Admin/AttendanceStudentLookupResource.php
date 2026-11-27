<?php

declare(strict_types=1);

namespace App\Http\Resources\Admin;

use App\Models\Enrollment;
use App\Models\Student;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin Student
 */
class AttendanceStudentLookupResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'student_id' => $this->id,
            'document' => $this->user?->document,
            'document_type' => $this->user?->document_type->value,
            'full_name' => $this->user?->full_name,
            'enrollments' => array_values($this->enrollments->map(fn (Enrollment $enr) => [
                'enrollment_id' => $enr->id,
                'scheduled_course_id' => $enr->scheduled_course_id,
                'course_name' => $enr->scheduledCourse->course->name,
                'module_name' => $enr->scheduledCourse->course->module?->name,
                'career_name' => $enr->scheduledCourse->course->module?->careers->first()?->name,
                'branch_id' => $enr->scheduledCourse->branch_id,
                'branch_name' => $enr->scheduledCourse->branch->name,
                'status' => $enr->status->value,
            ])->all()),
            'attendances_on_date' => AttendanceResource::collection($this->whenLoaded('attendances')),
        ];
    }
}
