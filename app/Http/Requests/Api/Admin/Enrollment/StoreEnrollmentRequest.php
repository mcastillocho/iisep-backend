<?php

declare(strict_types=1);

namespace App\Http\Requests\Api\Admin\Enrollment;

use App\Enums\DocumentType;
use App\Enums\EnrollmentStatus;
use App\Models\Staff;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;

class StoreEnrollmentRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->staff instanceof Staff;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $todayInPeru = Carbon::now('America/Lima')->toDateString();

        return [
            'scheduled_course_id' => ['required', 'integer', Rule::exists('scheduled_courses', 'id')->whereNull('deleted_at')],
            'student_id' => ['nullable', 'integer', Rule::exists('students', 'id')->whereNull('deleted_at')],
            'student_document' => ['required_without:student_id', 'nullable', 'string', 'max:20'],
            'document_type' => ['nullable', Rule::enum(DocumentType::class)],
            'first_name' => ['nullable', 'string', 'max:100'],
            'paternal_surname' => ['nullable', 'string', 'max:100'],
            'maternal_surname' => ['nullable', 'string', 'max:100'],
            'birth_date' => ['nullable', 'date_format:Y-m-d', 'before_or_equal:'.$todayInPeru],
            'phone' => ['nullable', 'string', 'max:30'],
            'email' => ['nullable', 'email', 'max:255'],
            'has_guardian' => ['nullable', 'boolean'],
            'guardian_document' => ['nullable', 'string', 'max:20'],
            'guardian_first_name' => ['nullable', 'string', 'max:100'],
            'guardian_paternal_surname' => ['nullable', 'string', 'max:100'],
            'guardian_maternal_surname' => ['nullable', 'string', 'max:100'],
            'guardian_phone' => ['nullable', 'string', 'max:30'],
            'guardian_email' => ['nullable', 'email', 'max:255'],
            'enrollment_date' => ['nullable', 'date_format:Y-m-d'],
            'status' => ['nullable', Rule::enum(EnrollmentStatus::class)],
            'notes' => ['nullable', 'string', 'max:1000'],
        ];
    }
}
