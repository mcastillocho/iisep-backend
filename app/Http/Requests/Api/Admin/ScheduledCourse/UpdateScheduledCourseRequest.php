<?php

declare(strict_types=1);

namespace App\Http\Requests\Api\Admin\ScheduledCourse;

use App\Enums\DayOfWeek;
use App\Models\ScheduledCourse;
use App\Models\Staff;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateScheduledCourseRequest extends FormRequest
{
    public function authorize(): bool
    {
        $staff = $this->user()?->staff;
        if (! $staff instanceof Staff) {
            return false;
        }

        $scheduledCourse = $this->route('scheduledCourse');
        if (! $scheduledCourse instanceof ScheduledCourse) {
            return $staff->isAdmin();
        }

        $targetBranchId = $this->targetBranchId();

        return $staff->isAdmin()
            || ($staff->isCoordinador($scheduledCourse->branch_id) && $staff->isCoordinador($targetBranchId));
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $targetBranchId = $this->targetBranchId();

        return [
            'course_id' => ['required', 'integer', Rule::exists('courses', 'id')->whereNull('deleted_at')],
            'branch_id' => ['sometimes', 'integer', Rule::exists('branches', 'id')->whereNull('deleted_at')->where('is_active', true)],
            'classroom_id' => ['required', 'integer', Rule::exists('classrooms', 'id')->where('branch_id', $targetBranchId)->whereNull('deleted_at')],
            'teacher_id' => ['nullable', 'integer', Rule::exists('teachers', 'id')->whereNull('deleted_at')],
            'start_date' => ['required', 'date_format:Y-m-d'],
            'days' => ['required', 'array', 'min:1', 'max:7'],
            'days.*' => ['required', 'distinct', Rule::enum(DayOfWeek::class)],
            'start_time' => ['required', 'string', 'regex:/^([01]\d|2[0-3]):[0-5]\d(:[0-5]\d)?$/'],
            'end_time' => ['required', 'string', 'regex:/^([01]\d|2[0-3]):[0-5]\d(:[0-5]\d)?$/'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'classroom_id.exists' => 'El aula seleccionada no existe o no pertenece a la sede indicada.',
            'days.min' => 'Debe seleccionar al menos 1 día de clase por semana.',
            'days.*.distinct' => 'No se pueden repetir días de la semana en el mismo horario.',
        ];
    }

    public function targetBranchId(): int
    {
        $scheduledCourse = $this->route('scheduledCourse');
        $fallback = $scheduledCourse instanceof ScheduledCourse ? $scheduledCourse->branch_id : 0;

        return $this->filled('branch_id') ? (int) $this->input('branch_id') : $fallback;
    }
}
