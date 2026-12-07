<?php

declare(strict_types=1);

namespace App\Http\Requests\Api\Admin\StudentCareer;

use App\Enums\StudentCareerStatus;
use App\Models\Staff;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;

class StoreStudentCareerRequest extends FormRequest
{
    public function authorize(): bool
    {
        $staff = $this->user()?->staff;

        return $staff instanceof Staff
            && ($staff->isAdmin() || $staff->isCoordinador() || $staff->isSecretaria());
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $staff = $this->user()?->staff;
        $isAdmin = $staff instanceof Staff && $staff->isAdmin();
        $todayInPeru = Carbon::now('America/Lima')->toDateString();

        return [
            'student_id' => ['required', 'integer', Rule::exists('students', 'id')->whereNull('deleted_at')],
            'career_id' => ['required', 'integer', Rule::exists('careers', 'id')->whereNull('deleted_at')],
            'branch_id' => [
                Rule::requiredIf($isAdmin),
                'nullable',
                'integer',
                Rule::exists('branches', 'id')->whereNull('deleted_at')->where('is_active', true),
            ],
            'admission_date' => ['nullable', 'date_format:Y-m-d', 'before_or_equal:'.$todayInPeru],
            'status' => ['nullable', Rule::enum(StudentCareerStatus::class)],
        ];
    }
}
