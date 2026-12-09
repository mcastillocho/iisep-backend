<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin User
 */
class ProfileResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $staff = $this->relationLoaded('staff') ? $this->staff : null;
        $teacher = $this->relationLoaded('teacher') ? $this->teacher : null;
        $student = $this->relationLoaded('student') ? $this->student : null;

        $representedStudentsCount = $this->getAttribute('students_as_guardian_count') !== null
            ? (int) $this->getAttribute('students_as_guardian_count')
            : $this->studentsAsGuardian()->count();

        $guardianEnrollmentsCount = $this->getAttribute('guardian_enrollments_count') !== null
            ? (int) $this->getAttribute('guardian_enrollments_count')
            : $this->guardianEnrollments()->count();

        $isGuardian = $representedStudentsCount > 0 || $guardianEnrollmentsCount > 0;

        $roles = [];
        if ($staff !== null) {
            $roles[] = 'staff';
        }
        if ($teacher !== null) {
            $roles[] = 'teacher';
        }
        if ($student !== null) {
            $roles[] = 'student';
        }
        if ($isGuardian) {
            $roles[] = 'guardian';
        }

        return [
            'id' => $this->id,
            'first_name' => $this->first_name,
            'paternal_surname' => $this->paternal_surname,
            'maternal_surname' => $this->maternal_surname,
            'full_name' => $this->full_name,
            'document_type' => $this->document_type->value,
            'document' => $this->document,
            'birth_date' => $this->birth_date?->format('Y-m-d'),
            'email' => $this->email,
            'phone' => $this->phone,
            'username' => $this->username,
            'roles' => $roles,
            'staff' => $staff !== null ? [
                'id' => $staff->id,
                'position' => $staff->position,
                'position_label' => $staff->positionEnum()?->label() ?? $staff->position,
                'level' => $staff->level(),
                'is_global' => $staff->branch_id === null,
                'branch_id' => $staff->branch_id,
                'branch_name' => $staff->relationLoaded('branch') ? $staff->branch?->name : null,
            ] : null,
            'teacher' => $teacher !== null ? [
                'id' => $teacher->id,
                'specialty' => $teacher->specialty,
            ] : null,
            'student' => $student !== null ? [
                'id' => $student->id,
                'guardian_id' => $student->guardian_id,
                'can_self_enroll' => $student->guardian_id === null,
            ] : null,
            'guardian' => $isGuardian ? [
                'represented_students_count' => $representedStudentsCount,
                'guardian_enrollments_count' => $guardianEnrollmentsCount,
            ] : null,
        ];
    }
}
