<?php

declare(strict_types=1);

namespace App\Http\Resources\Admin;

use App\Models\Enrollment;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin Enrollment
 */
class EnrollmentResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $guardian = $this->relationLoaded('guardian') ? $this->guardian : null;

        return [
            'id' => $this->id,
            'scheduled_course_id' => $this->scheduled_course_id,
            'student_id' => $this->student_id,
            'student_name' => $this->whenLoaded('student', fn () => $this->student->user?->full_name),
            'student_document' => $this->whenLoaded('student', fn () => $this->student->user?->document),
            'student_document_type' => $this->whenLoaded('student', fn () => $this->student->user?->document_type->value),
            'student_career_id' => $this->student_career_id,
            'module_id' => $this->module_id,
            'course_id' => $this->whenLoaded('scheduledCourse', fn () => $this->scheduledCourse->course_id),
            'course_name' => $this->whenLoaded('scheduledCourse', fn () => $this->scheduledCourse->course->name),
            'branch_id' => $this->whenLoaded('scheduledCourse', fn () => $this->scheduledCourse->branch_id),
            'branch_name' => $this->whenLoaded('scheduledCourse', fn () => $this->scheduledCourse->branch->name),
            'guardian_id' => $this->guardian_id,
            'guardian' => $this->whenLoaded('guardian', fn (): ?array => $guardian !== null ? [
                'id' => $guardian->id,
                'full_name' => $guardian->full_name,
                'document' => $guardian->document,
                'phone' => $guardian->phone,
                'email' => $guardian->email,
            ] : null),
            'enrollment_date' => $this->enrollment_date->format('Y-m-d'),
            'status' => $this->status->value,
            'notes' => $this->notes,
        ];
    }
}
