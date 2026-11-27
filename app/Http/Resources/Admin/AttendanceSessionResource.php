<?php

declare(strict_types=1);

namespace App\Http\Resources\Admin;

use App\Enums\AttendanceStatus;
use App\Enums\DayOfWeek;
use App\Models\Attendance;
use App\Models\CourseSchedule;
use App\Models\Enrollment;
use App\Models\ScheduledCourse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Carbon;

/**
 * @mixin ScheduledCourse
 */
class AttendanceSessionResource extends JsonResource
{
    public function __construct(
        ScheduledCourse $resource,
        protected string $targetDate,
        protected Carbon $nowInPeru,
    ) {
        parent::__construct($resource);
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $schedules = $this->schedules;
        $firstSchedule = $schedules->first();
        $classroom = $firstSchedule?->classroom;

        $daysLabels = array_values($schedules
            ->map(fn (CourseSchedule $s) => $s->day_of_week->label())
            ->unique()
            ->all());

        $targetCarbon = Carbon::parse($this->targetDate, 'America/Lima');
        $targetDayEnum = self::carbonToDayOfWeek($targetCarbon);
        $todayStr = $this->nowInPeru->toDateString();
        $nowTime = $this->nowInPeru->format('H:i:s');

        $matchingSchedule = $schedules->first(fn (CourseSchedule $s) => $s->day_of_week === $targetDayEnum) ?? $firstSchedule;

        $startTime = $matchingSchedule !== null ? substr((string) $matchingSchedule->start_time, 0, 5) : null;
        $endTime = $matchingSchedule !== null ? substr((string) $matchingSchedule->end_time, 0, 5) : null;
        $timeRange = $matchingSchedule !== null ? "{$startTime} - {$endTime}" : 'Por definir';

        $hasScheduleOnTargetDay = $schedules->contains(fn (CourseSchedule $s) => $s->day_of_week === $targetDayEnum);
        $isToday = $this->targetDate === $todayStr && $hasScheduleOnTargetDay;
        $isPast = $this->targetDate < $todayStr;
        $isCurrentlyActive = $isToday
            && $matchingSchedule !== null
            && (string) $matchingSchedule->start_time <= $nowTime
            && (string) $matchingSchedule->end_time >= $nowTime;

        /** @var array<int, Attendance> $attendancesByStudent */
        $attendancesByStudent = [];
        foreach ($this->attendances as $attendance) {
            $attendancesByStudent[$attendance->student_id] = $attendance;
        }

        $entries = [];
        $seenStudentIds = [];

        // 1. Estudiantes matriculados regularmente en esta apertura
        foreach ($this->enrollments as $enrollment) {
            /** @var Enrollment $enrollment */
            $studentId = $enrollment->student_id;
            $seenStudentIds[$studentId] = true;
            $attendance = $attendancesByStudent[$studentId] ?? null;

            $entries[] = [
                'attendance_id' => $attendance?->id,
                'student_id' => $studentId,
                'full_name' => $enrollment->student->user->full_name ?? '',
                'document_number' => $enrollment->student->user->document ?? '',
                'career_name' => $this->course->module?->careers->first()?->name,
                'is_cross_attendance' => false,
                'origin_scheduled_course_id' => null,
                'origin_course_name' => null,
                'status' => $attendance ? $attendance->status->value : AttendanceStatus::FALTA->value,
                'registered_at' => $attendance?->registered_at?->timezone('America/Lima')->format('H:i'),
                'notes' => $attendance?->notes,
            ];
        }

        // 2. Estudiantes que asistieron por excepción / asistencia cruzada en esta fecha
        foreach ($this->attendances as $attendance) {
            if (isset($seenStudentIds[$attendance->student_id])) {
                continue;
            }

            $entries[] = [
                'attendance_id' => $attendance->id,
                'student_id' => $attendance->student_id,
                'full_name' => $attendance->student->user->full_name ?? '',
                'document_number' => $attendance->student->user->document ?? '',
                'career_name' => $attendance->originScheduledCourse?->course->module?->careers->first()?->name,
                'is_cross_attendance' => true,
                'origin_scheduled_course_id' => $attendance->origin_scheduled_course_id,
                'origin_course_name' => $attendance->originScheduledCourse?->course->name,
                'status' => $attendance->status->value,
                'registered_at' => $attendance->registered_at?->timezone('America/Lima')->format('H:i'),
                'notes' => $attendance->notes,
            ];
        }

        $summary = [
            'total' => count($entries),
            'presente' => 0,
            'tardanza' => 0,
            'falta' => 0,
            'justificado' => 0,
        ];

        foreach ($entries as $entry) {
            $summary[$entry['status']]++;
        }

        return [
            'id' => $this->id,
            'course_id' => $this->course_id,
            'course_name' => $this->course->name,
            'career_name' => $this->course->module?->careers->first()?->name,
            'module_name' => $this->course->module?->name,
            'branch_id' => $this->branch_id,
            'branch_name' => $this->branch->name,
            'classroom_id' => $classroom?->id,
            'classroom_name' => $classroom->name ?? 'Ambiente sin asignar',
            'teacher_name' => $this->teacher?->user->full_name ?? 'Docente por asignar',
            'date' => $this->targetDate,
            'day_of_week' => self::formatDaysList($daysLabels) ?: 'Por definir',
            'start_time' => $startTime,
            'end_time' => $endTime,
            'time_range' => $timeRange,
            'is_currently_active' => $isCurrentlyActive,
            'is_today' => $isToday,
            'is_past' => $isPast,
            'summary' => $summary,
            'students' => $entries,
        ];
    }

    public static function carbonToDayOfWeek(Carbon $date): DayOfWeek
    {
        return match ($date->dayOfWeekIso) {
            1 => DayOfWeek::LUNES,
            2 => DayOfWeek::MARTES,
            3 => DayOfWeek::MIERCOLES,
            4 => DayOfWeek::JUEVES,
            5 => DayOfWeek::VIERNES,
            6 => DayOfWeek::SABADO,
            default => DayOfWeek::DOMINGO,
        };
    }

    /**
     * @param  list<string>  $days
     */
    private static function formatDaysList(array $days): string
    {
        $count = count($days);
        if ($count === 0) {
            return '';
        }
        if ($count === 1) {
            return $days[0];
        }
        if ($count === 2) {
            return "{$days[0]} y {$days[1]}";
        }

        $last = array_pop($days);

        return implode(', ', $days).' y '.$last;
    }
}
