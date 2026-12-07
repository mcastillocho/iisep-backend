<?php

declare(strict_types=1);

namespace App\Http\Requests\Api\Admin\StudentCareer;

use App\Enums\StudentCareerStatus;
use App\Models\Staff;
use App\Models\StudentCareer;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;

class UpdateStudentCareerRequest extends FormRequest
{
    public function authorize(): bool
    {
        $staff = $this->user()?->staff;
        if (! $staff instanceof Staff) {
            return false;
        }

        if (! $staff->isAdmin() && ! $staff->isCoordinador() && ! $staff->isSecretaria()) {
            return false;
        }

        $studentCareer = $this->route('studentCareer');
        if ($studentCareer instanceof StudentCareer) {
            if (! $staff->isAdmin() && $staff->branch_id !== $studentCareer->branch_id) {
                return false;
            }

            if ($staff->isCoordinador() && $studentCareer->status === StudentCareerStatus::TITULADO) {
                return false;
            }

            if (
                $staff->isSecretaria()
                && ! in_array($studentCareer->status, [StudentCareerStatus::ACTIVO, StudentCareerStatus::EN_RESERVA], true)
            ) {
                return false;
            }
        }

        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $todayInPeru = Carbon::now('America/Lima')->toDateString();

        return [
            'status' => ['required', Rule::enum(StudentCareerStatus::class)],
            'admission_date' => ['sometimes', 'date_format:Y-m-d', 'before_or_equal:'.$todayInPeru],
            'branch_id' => [
                'sometimes',
                'integer',
                Rule::exists('branches', 'id')->whereNull('deleted_at')->where('is_active', true),
            ],
        ];
    }
}
