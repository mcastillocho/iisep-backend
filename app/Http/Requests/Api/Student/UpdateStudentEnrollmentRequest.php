<?php

declare(strict_types=1);

namespace App\Http\Requests\Api\Student;

use App\Models\Enrollment;
use App\Models\Student;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateStudentEnrollmentRequest extends FormRequest
{
    public function authorize(): bool
    {
        $student = $this->user()?->student;
        if (! $student instanceof Student || $student->guardian_id !== null) {
            return false;
        }

        $enrollment = $this->route('enrollment');
        if (! $enrollment instanceof Enrollment) {
            return false;
        }

        return $enrollment->student_id === $student->id && $enrollment->guardian_id === null;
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
