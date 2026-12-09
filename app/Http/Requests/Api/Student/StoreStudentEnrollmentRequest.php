<?php

declare(strict_types=1);

namespace App\Http\Requests\Api\Student;

use App\Models\Student;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreStudentEnrollmentRequest extends FormRequest
{
    public function authorize(): bool
    {
        $student = $this->user()?->student;

        return $student instanceof Student && $student->guardian_id === null;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'scheduled_course_id' => ['required', 'integer', Rule::exists('scheduled_courses', 'id')->whereNull('deleted_at')],
            'notes' => ['nullable', 'string', 'max:1000'],
        ];
    }
}
