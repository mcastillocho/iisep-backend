<?php

declare(strict_types=1);

namespace App\Http\Resources\Admin;

use App\Models\Enrollment;
use App\Models\StudentCareer;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin StudentCareer
 */
class StudentCareerResource extends JsonResource
{
    /**
     * @var array<string, mixed>|null
     */
    protected ?array $progress = null;

    /**
     * @param  array<string, mixed>  $progress
     */
    public function withProgress(array $progress): static
    {
        $this->progress = $progress;

        return $this;
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'student_id' => $this->student_id,
            'student_name' => $this->whenLoaded('student', fn () => $this->student->user?->full_name),
            'student_document' => $this->whenLoaded('student', fn () => $this->student->user?->document),
            'student_document_type' => $this->whenLoaded('student', fn () => $this->student->user?->document_type->value),
            'career_id' => $this->career_id,
            'career_name' => $this->whenLoaded('career', fn () => $this->career->name),
            'career_duration_in_weeks' => $this->whenLoaded('career', fn () => $this->career->duration_in_weeks),
            'branch_id' => $this->branch_id,
            'branch_name' => $this->whenLoaded('branch', fn () => $this->branch->name),
            'admission_date' => $this->admission_date->format('Y-m-d'),
            'status' => $this->status->value,
            'status_label' => $this->status->label(),
            'enrollments_count' => $this->whenCounted('enrollments'),
            'progress' => $this->when($this->progress !== null, fn () => $this->progress),
            'enrollments' => $this->whenLoaded('enrollments', fn (): array => array_values(
                $this->enrollments->map(fn (Enrollment $enr): array => [
                    'id' => $enr->id,
                    'scheduled_course_id' => $enr->scheduled_course_id,
                    'course_id' => $enr->scheduledCourse->course_id,
                    'course_name' => $enr->scheduledCourse->course->name,
                    'module_id' => $enr->module_id,
                    'branch_id' => $enr->scheduledCourse->branch_id,
                    'branch_name' => $enr->scheduledCourse->branch->name,
                    'enrollment_date' => $enr->enrollment_date->format('Y-m-d'),
                    'status' => $enr->status->value,
                    'notes' => $enr->notes,
                ])->all()
            )),
        ];
    }
}
