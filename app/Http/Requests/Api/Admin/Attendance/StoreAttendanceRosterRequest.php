<?php

declare(strict_types=1);

namespace App\Http\Requests\Api\Admin\Attendance;

use App\Enums\AttendanceStatus;
use App\Models\Staff;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;

class StoreAttendanceRosterRequest extends FormRequest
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
            'date' => ['nullable', 'date_format:Y-m-d', 'before_or_equal:'.$todayInPeru],
            'entries' => ['required', 'array', 'min:1'],
            'entries.*.student_id' => ['required', 'integer', 'distinct', Rule::exists('students', 'id')->whereNull('deleted_at')],
            'entries.*.status' => ['required', Rule::enum(AttendanceStatus::class)],
            'entries.*.origin_scheduled_course_id' => ['nullable', 'integer', Rule::exists('scheduled_courses', 'id')->whereNull('deleted_at')],
            'entries.*.notes' => ['nullable', 'string', 'max:500'],
        ];
    }
}
