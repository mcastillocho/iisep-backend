<?php

declare(strict_types=1);

namespace App\Http\Resources\Admin;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @property array<string, int|float|string|null> $resource
 */
class SummaryKpiResource extends JsonResource
{
    /**
     * @return array<string, int|float|string|null>
     */
    public function toArray(Request $request): array
    {
        return [
            'date' => (string) $this->resource['date'],
            'branch_id' => $this->resource['branch_id'] !== null ? (int) $this->resource['branch_id'] : null,
            'active_branches' => (int) $this->resource['active_branches'],
            'active_classrooms' => (int) $this->resource['active_classrooms'],
            'total_classroom_capacity' => (int) $this->resource['total_classroom_capacity'],
            'active_careers' => (int) $this->resource['active_careers'],
            'active_modules' => (int) $this->resource['active_modules'],
            'active_courses' => (int) $this->resource['active_courses'],
            'active_workshops' => (int) $this->resource['active_workshops'],
            'active_scheduled_courses' => (int) $this->resource['active_scheduled_courses'],
            'upcoming_scheduled_courses' => (int) $this->resource['upcoming_scheduled_courses'],
            'active_enrollments' => (int) $this->resource['active_enrollments'],
            'pre_enrollments' => (int) $this->resource['pre_enrollments'],
            'completed_enrollments' => (int) $this->resource['completed_enrollments'],
            'occupancy_percentage' => (float) $this->resource['occupancy_percentage'],
            'total_students' => (int) $this->resource['total_students'],
            'active_student_careers' => (int) $this->resource['active_student_careers'],
            'reserved_student_careers' => (int) $this->resource['reserved_student_careers'],
            'graduated_student_careers' => (int) $this->resource['graduated_student_careers'],
            'active_teachers' => (int) $this->resource['active_teachers'],
            'active_staff' => (int) $this->resource['active_staff'],
            'today_attendances_total' => (int) $this->resource['today_attendances_total'],
            'today_attendances_present' => (int) $this->resource['today_attendances_present'],
            'today_attendances_late' => (int) $this->resource['today_attendances_late'],
            'today_attendances_absent' => (int) $this->resource['today_attendances_absent'],
            'today_attendances_justified' => (int) $this->resource['today_attendances_justified'],
            'today_cross_attendances' => (int) $this->resource['today_cross_attendances'],
            'today_attendance_rate' => (float) $this->resource['today_attendance_rate'],
        ];
    }
}
