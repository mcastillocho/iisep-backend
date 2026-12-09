<?php

declare(strict_types=1);

namespace App\Http\Requests\Api\Guardian;

use App\Models\Enrollment;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateGuardianEnrollmentRequest extends FormRequest
{
    public function authorize(): bool
    {
        $user = $this->user();
        $enrollment = $this->route('enrollment');

        if ($user === null || ! $enrollment instanceof Enrollment) {
            return false;
        }

        if ($enrollment->guardian_id === $user->id) {
            return true;
        }

        $studentGuardianId = $enrollment->student()->withTrashed()->value('guardian_id');

        return $studentGuardianId !== null && (int) $studentGuardianId === $user->id;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'scheduled_course_id' => ['sometimes', 'integer', Rule::exists('scheduled_courses', 'id')->whereNull('deleted_at')],
            'notes' => ['sometimes', 'nullable', 'string', 'max:1000'],
        ];
    }
}
