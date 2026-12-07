<?php

declare(strict_types=1);

namespace App\Http\Requests\Api\Admin\ScheduledCourse;

use App\Enums\DayOfWeek;
use App\Models\Staff;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreScheduledCourseRequest extends FormRequest
{
    public function authorize(): bool
    {
        $staff = $this->user()?->staff;
        if (! $staff instanceof Staff) {
            return false;
        }

        $targetBranchId = $this->filled('branch_id')
            ? (int) $this->input('branch_id')
            : ($staff->branch_id ?? 0);

        return $staff->isAdmin() || $staff->isCoordinador($targetBranchId);
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $staff = $this->user()?->staff;
        $isAdmin = $staff instanceof Staff && $staff->isAdmin();
        $effectiveBranchId = $this->effectiveBranchId();

        return [
            'course_id' => ['required', 'integer', Rule::exists('courses', 'id')->whereNull('deleted_at')],
            'branch_id' => [
                Rule::requiredIf($isAdmin),
                'nullable',
                'integer',
                Rule::exists('branches', 'id')->whereNull('deleted_at')->where('is_active', true),
            ],
            'classroom_id' => ['required', 'integer', Rule::exists('classrooms', 'id')->where('branch_id', $effectiveBranchId)->whereNull('deleted_at')],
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
            'start_time.regex' => 'La hora de inicio debe tener formato válido HH:MM (ej. 08:00).',
            'end_time.regex' => 'La hora de finalización debe tener formato válido HH:MM (ej. 10:00).',
        ];
    }

    public function effectiveBranchId(): int
    {
        $staff = $this->user()?->staff;
        if ($staff instanceof Staff && ! $staff->isAdmin()) {
            return (int) $staff->branch_id;
        }

        return $this->filled('branch_id') ? (int) $this->input('branch_id') : 0;
    }
}
