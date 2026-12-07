<?php

declare(strict_types=1);

namespace App\Http\Requests\Api\Admin\Attendance;

use App\Enums\AttendanceStatus;
use App\Models\Attendance;
use App\Models\Staff;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateAttendanceRequest extends FormRequest
{
    public function authorize(): bool
    {
        $staff = $this->user()?->staff;
        if (! $staff instanceof Staff) {
            return false;
        }

        $attendance = $this->route('attendance');
        if ($attendance instanceof Attendance) {
            $branchId = $attendance->scheduledCourse()->withTrashed()->value('branch_id');
            if ($branchId === null) {
                abort(404);
            }

            return $staff->isAdmin() || $staff->branch_id === (int) $branchId;
        }

        return true;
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
