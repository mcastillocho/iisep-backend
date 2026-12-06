<?php

declare(strict_types=1);

namespace App\Http\Resources\Admin;

use App\Models\Student;
use App\Models\StudentCareer;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin Student
 */
class StudentResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $guardian = $this->relationLoaded('guardian') ? $this->guardian : null;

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
            'guardian_id' => $this->guardian_id,
            'guardian' => $this->whenLoaded('guardian', fn (): ?array => $guardian !== null ? [
                'id' => $guardian->id,
                'first_name' => $guardian->first_name,
                'paternal_surname' => $guardian->paternal_surname,
                'maternal_surname' => $guardian->maternal_surname,
                'full_name' => $guardian->full_name,
                'document' => $guardian->document,
                'phone' => $guardian->phone,
                'email' => $guardian->email,
            ] : null),
            'enrollments_count' => $this->whenCounted('enrollments'),
            'student_careers' => $this->whenLoaded('studentCareers', fn (): array => array_values(
                $this->studentCareers->map(fn (StudentCareer $sc): array => [
                    'id' => $sc->id,
                    'career_id' => $sc->career_id,
                    'career_name' => $sc->career->name,
                    'branch_id' => $sc->branch_id,
                    'branch_name' => $sc->branch->name,
                    'admission_date' => $sc->admission_date->format('Y-m-d'),
                    'status' => $sc->status->value,
                    'status_label' => $sc->status->label(),
                ])->all()
            )),
            'enrollments' => EnrollmentResource::collection($this->whenLoaded('enrollments')),
        ];
    }
}
