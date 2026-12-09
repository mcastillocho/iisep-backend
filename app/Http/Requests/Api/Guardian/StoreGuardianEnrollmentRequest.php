<?php

declare(strict_types=1);

namespace App\Http\Requests\Api\Guardian;

use App\Models\Student;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreGuardianEnrollmentRequest extends FormRequest
{
    public function authorize(): bool
    {
        $user = $this->user();
        $student = $this->route('student');

        return $user !== null
            && $student instanceof Student
            && $student->guardian_id === $user->id;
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
