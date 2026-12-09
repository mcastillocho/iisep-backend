<?php

declare(strict_types=1);

namespace App\Http\Resources\Portal;

use App\Models\Student;
use App\Models\StudentCareer;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin Student
 */
class GuardianWardResource extends JsonResource
{
    /**
     * @param  list<array<string, mixed>>|null  $enrollmentsPayload
     */
    public function __construct(
        Student $resource,
        protected int $guardianUserId,
        protected ?array $enrollmentsPayload = null,
    ) {
        parent::__construct($resource);
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $user = $this->user;
        $isPrimaryGuardian = $this->guardian_id === $this->guardianUserId;

        $payload = [
            'student_id' => $this->id,
            'user_id' => $this->user_id,
            'full_name' => $user->full_name ?? '',
            'first_name' => $user->first_name ?? '',
            'paternal_surname' => $user->paternal_surname ?? '',
            'maternal_surname' => $user->maternal_surname ?? null,
            'document_type' => $user?->document_type->value,
            'document' => $user->document ?? '',
            'birth_date' => $user?->birth_date?->format('Y-m-d'),
            'email' => $user->email ?? null,
            'phone' => $user->phone ?? null,
            'is_primary_guardian' => $isPrimaryGuardian,
            'can_enroll' => $isPrimaryGuardian,
            'active_enrollments_count' => (int) ($this->getAttribute('active_enrollments_count') ?? 0),
            'pre_enrollments_count' => (int) ($this->getAttribute('pre_enrollments_count') ?? 0),
            'careers' => $this->relationLoaded('studentCareers')
                ? array_values($this->studentCareers->map(static fn (StudentCareer $sc): array => [
                    'id' => $sc->id,
                    'career_id' => $sc->career_id,
                    'career_name' => $sc->relationLoaded('career') ? $sc->career->name : null,
                    'branch_id' => $sc->branch_id,
                    'branch_name' => $sc->relationLoaded('branch') ? $sc->branch->name : null,
                    'admission_date' => $sc->admission_date->format('Y-m-d'),
                    'status' => $sc->status->value,
                ])->all())
                : [],
        ];

        if ($this->enrollmentsPayload !== null) {
            $payload['enrollments'] = $this->enrollmentsPayload;
        }

        return $payload;
    }
}
