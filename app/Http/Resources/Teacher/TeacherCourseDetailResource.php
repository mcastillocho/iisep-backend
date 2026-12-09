<?php

declare(strict_types=1);

namespace App\Http\Resources\Teacher;

use App\Http\Resources\Admin\ScheduledCourseResource;
use App\Models\Enrollment;
use App\Models\ScheduledCourse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin ScheduledCourse
 */
class TeacherCourseDetailResource extends JsonResource
{
    /**
     * @param  array<int, array{total: int, presente: int, tardanza: int, falta: int, justificado: int}>  $attendanceSummaries
     */
    public function __construct(
        ScheduledCourse $resource,
        protected array $attendanceSummaries,
        protected string $todayInPeru,
    ) {
        parent::__construct($resource);
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $base = (new ScheduledCourseResource($this->resource))->toArray($request);

        $startDate = $this->start_date->format('Y-m-d');
        $endDate = $this->end_date->format('Y-m-d');

        $status = match (true) {
            $startDate > $this->todayInPeru => 'programado',
            $endDate < $this->todayInPeru => 'finalizado',
            default => 'vigente',
        };

        $students = [];
        if ($this->relationLoaded('enrollments')) {
            foreach ($this->enrollments as $enrollment) {
                /** @var Enrollment $enrollment */
                $studentId = $enrollment->student_id;
                $user = $enrollment->student->user;

                $students[] = [
                    'enrollment_id' => $enrollment->id,
                    'student_id' => $studentId,
                    'full_name' => $user->full_name ?? '',
                    'document' => $user->document ?? '',
                    'email' => $user->email ?? null,
                    'phone' => $user->phone ?? null,
                    'enrollment_status' => $enrollment->status->value,
                    'enrollment_date' => $enrollment->enrollment_date->format('Y-m-d'),
                    'attendance_summary' => $this->attendanceSummaries[$studentId] ?? [
                        'total' => 0,
                        'presente' => 0,
                        'tardanza' => 0,
                        'falta' => 0,
                        'justificado' => 0,
                    ],
                ];
            }
        }

        return [
            ...$base,
            'status' => $status,
            'students' => $students,
        ];
    }
}
