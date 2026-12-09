<?php

declare(strict_types=1);

namespace App\Http\Requests\Api\Teacher\Attendance;

use App\Enums\AttendanceStatus;
use App\Models\Attendance;
use App\Models\Teacher;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateTeacherAttendanceRequest extends FormRequest
{
    public function authorize(): bool
    {
        $teacher = $this->user()?->teacher;
        if (! $teacher instanceof Teacher) {
            return false;
        }

        $attendance = $this->route('attendance');
        if (! $attendance instanceof Attendance) {
            return false;
        }

        $teacherId = $attendance->scheduledCourse()->withTrashed()->value('teacher_id');

        return $teacherId !== null && (int) $teacherId === $teacher->id;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'status' => ['required', Rule::enum(AttendanceStatus::class)],
            'notes' => ['sometimes', 'nullable', 'string', 'max:500'],
        ];
    }
}
