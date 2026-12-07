<?php

declare(strict_types=1);

namespace App\Services;

use App\Enums\DayOfWeek;
use App\Enums\EnrollmentStatus;
use App\Models\Classroom;
use App\Models\Course;
use App\Models\CourseSchedule;
use App\Models\ScheduledCourse;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class ScheduledCourseService
{
    /**
     * Crea una apertura de curso multi-día calculando end_date y validando choques de aula/docente.
     *
     * @param  list<string>  $days
     */
    public function createOpening(
        int $branchId,
        int $courseId,
        int $classroomId,
        ?int $teacherId,
        string $startDateInput,
        array $days,
        string $startTimeInput,
        string $endTimeInput,
    ): ScheduledCourse {
        $startTime = $this->normalizeTime($startTimeInput);
        $endTime = $this->normalizeTime($endTimeInput);

        if ($startTime >= $endTime) {
            throw ValidationException::withMessages([
                'end_time' => 'La hora de finalización debe ser posterior a la hora de inicio.',
            ]);
        }

        $course = Course::query()->select(['id', 'duration_in_weeks'])->findOrFail($courseId);
        $durationWeeks = (int) ($course->duration_in_weeks ?: 4);
        $startDate = Carbon::parse($startDateInput, 'America/Lima')->toDateString();
        $calculatedEndDate = Carbon::parse($startDate, 'America/Lima')->addWeeks($durationWeeks)->toDateString();

        $this->assertNoScheduleConflicts($classroomId, $teacherId, $days, $startTime, $endTime, $startDate, $calculatedEndDate, null);

        /** @var ScheduledCourse $created */
        $created = DB::transaction(function () use (
            $branchId,
            $course,
            $teacherId,
            $classroomId,
            $startDate,
            $calculatedEndDate,
            $days,
            $startTime,
            $endTime
        ): ScheduledCourse {
            $scheduledCourse = ScheduledCourse::query()->create([
                'branch_id' => $branchId,
                'course_id' => $course->id,
                'teacher_id' => $teacherId,
                'start_date' => $startDate,
                'end_date' => $calculatedEndDate,
            ]);

            foreach ($days as $dayVal) {
                CourseSchedule::query()->create([
                    'scheduled_course_id' => $scheduledCourse->id,
                    'classroom_id' => $classroomId,
                    'day_of_week' => DayOfWeek::from($dayVal),
                    'start_time' => $startTime,
                    'end_time' => $endTime,
                ]);
            }

            return $scheduledCourse;
        });

        return $created;
    }

    /**
     * Actualiza una apertura y recrea sus horarios validando matrículas existentes, aforo y choques.
     *
     * @param  list<string>  $days
     */
    public function updateOpening(
        ScheduledCourse $scheduledCourse,
        int $targetBranchId,
        int $targetCourseId,
        int $targetClassroomId,
        ?int $teacherId,
        string $startDateInput,
        array $days,
        string $startTimeInput,
        string $endTimeInput,
    ): ScheduledCourse {
        $startTime = $this->normalizeTime($startTimeInput);
        $endTime = $this->normalizeTime($endTimeInput);

        if ($startTime >= $endTime) {
            throw ValidationException::withMessages([
                'end_time' => 'La hora de finalización debe ser posterior a la hora de inicio.',
            ]);
        }

        if ($scheduledCourse->enrollments()->exists()) {
            if ($targetBranchId !== $scheduledCourse->branch_id) {
                throw ValidationException::withMessages([
                    'branch_id' => 'No es posible cambiar la sede de un curso aperturado que ya cuenta con alumnos matriculados.',
                ]);
            }

            if ($targetCourseId !== $scheduledCourse->course_id) {
                throw ValidationException::withMessages([
                    'course_id' => 'No es posible cambiar el curso de una apertura que ya cuenta con alumnos matriculados.',
                ]);
            }

            $newClassroom = Classroom::query()->select(['id', 'name', 'capacity'])->findOrFail($targetClassroomId);
            $activeEnrollmentsCount = $scheduledCourse->enrollments()
                ->whereIn('status', [EnrollmentStatus::ACTIVO->value, EnrollmentStatus::PREINSCRITO->value])
                ->count();

            if ($newClassroom->capacity !== null && $activeEnrollmentsCount > $newClassroom->capacity) {
                throw ValidationException::withMessages([
                    'classroom_id' => "El aula \"{$newClassroom->name}\" tiene aforo para {$newClassroom->capacity} alumnos, pero esta apertura ya cuenta con {$activeEnrollmentsCount} matrículas vigentes.",
                ]);
            }
        }

        $course = Course::query()->select(['id', 'duration_in_weeks'])->findOrFail($targetCourseId);
        $durationWeeks = (int) ($course->duration_in_weeks ?: 4);
        $startDate = Carbon::parse($startDateInput, 'America/Lima')->toDateString();
        $calculatedEndDate = Carbon::parse($startDate, 'America/Lima')->addWeeks($durationWeeks)->toDateString();

        $this->assertNoScheduleConflicts($targetClassroomId, $teacherId, $days, $startTime, $endTime, $startDate, $calculatedEndDate, $scheduledCourse->id);

        DB::transaction(function () use (
            $scheduledCourse,
            $targetBranchId,
            $targetCourseId,
            $targetClassroomId,
            $teacherId,
            $startDate,
            $calculatedEndDate,
            $days,
            $startTime,
            $endTime
        ): void {
            $scheduledCourse->update([
                'branch_id' => $targetBranchId,
                'course_id' => $targetCourseId,
                'teacher_id' => $teacherId,
                'start_date' => $startDate,
                'end_date' => $calculatedEndDate,
            ]);

            $scheduledCourse->schedules()->forceDelete();

            foreach ($days as $dayVal) {
                CourseSchedule::query()->create([
                    'scheduled_course_id' => $scheduledCourse->id,
                    'classroom_id' => $targetClassroomId,
                    'day_of_week' => DayOfWeek::from($dayVal),
                    'start_time' => $startTime,
                    'end_time' => $endTime,
                ]);
            }
        });

        return $scheduledCourse;
    }

    /**
     * Elimina lógicamente una apertura y sus horarios bloqueando si tiene matrículas o asistencias.
     */
    public function deleteOpening(ScheduledCourse $scheduledCourse): void
    {
        if ($scheduledCourse->enrollments()->exists()) {
            throw ValidationException::withMessages([
                'scheduled_course' => 'No es posible eliminar este curso aperturado porque ya cuenta con alumnos matriculados.',
            ]);
        }

        if ($scheduledCourse->attendances()->exists() || $scheduledCourse->originAttendances()->exists()) {
            throw ValidationException::withMessages([
                'scheduled_course' => 'No es posible eliminar este curso aperturado porque tiene registros de asistencia asociados.',
            ]);
        }

        DB::transaction(function () use ($scheduledCourse): void {
            $scheduledCourse->schedules()->delete();
            $scheduledCourse->delete();
        });
    }

    /**
     * @param  list<string>  $days
     */
    public function assertNoScheduleConflicts(
        int $classroomId,
        ?int $teacherId,
        array $days,
        string $startTime,
        string $endTime,
        string $startDate,
        string $endDate,
        ?int $ignoreScheduledCourseId
    ): void {
        $classroomConflict = CourseSchedule::query()
            ->select(['id', 'scheduled_course_id', 'classroom_id', 'day_of_week', 'start_time', 'end_time'])
            ->where('classroom_id', $classroomId)
            ->whereIn('day_of_week', $days)
            ->where('start_time', '<', $endTime)
            ->where('end_time', '>', $startTime)
            ->whereHas('scheduledCourse', function (Builder $q) use ($startDate, $endDate, $ignoreScheduledCourseId): void {
                $q->whereDate('start_date', '<=', $endDate)
                    ->whereDate('end_date', '>=', $startDate);

                if ($ignoreScheduledCourseId !== null) {
                    $q->whereKeyNot($ignoreScheduledCourseId);
                }
            })
            ->with(['scheduledCourse:id,course_id', 'scheduledCourse.course:id,name'])
            ->first();

        if ($classroomConflict !== null) {
            $conflictCourse = $classroomConflict->scheduledCourse->course->name;
            $conflictDay = $classroomConflict->day_of_week->label();
            $cStart = substr((string) $classroomConflict->start_time, 0, 5);
            $cEnd = substr((string) $classroomConflict->end_time, 0, 5);

            throw ValidationException::withMessages([
                'classroom_id' => "Cruce de horario en el aula: ya está ocupada por \"{$conflictCourse}\" el día {$conflictDay} ({$cStart} - {$cEnd}).",
            ]);
        }

        if ($teacherId !== null) {
            $teacherConflict = CourseSchedule::query()
                ->select(['id', 'scheduled_course_id', 'classroom_id', 'day_of_week', 'start_time', 'end_time'])
                ->whereIn('day_of_week', $days)
                ->where('start_time', '<', $endTime)
                ->where('end_time', '>', $startTime)
                ->whereHas('scheduledCourse', function (Builder $q) use ($teacherId, $startDate, $endDate, $ignoreScheduledCourseId): void {
                    $q->where('teacher_id', $teacherId)
                        ->whereDate('start_date', '<=', $endDate)
                        ->whereDate('end_date', '>=', $startDate);

                    if ($ignoreScheduledCourseId !== null) {
                        $q->whereKeyNot($ignoreScheduledCourseId);
                    }
                })
                ->with(['scheduledCourse:id,course_id', 'scheduledCourse.course:id,name'])
                ->first();

            if ($teacherConflict !== null) {
                $conflictCourse = $teacherConflict->scheduledCourse->course->name;
                $conflictDay = $teacherConflict->day_of_week->label();
                $cStart = substr((string) $teacherConflict->start_time, 0, 5);
                $cEnd = substr((string) $teacherConflict->end_time, 0, 5);

                throw ValidationException::withMessages([
                    'teacher_id' => "Cruce de horario del docente: ya dicta \"{$conflictCourse}\" el día {$conflictDay} ({$cStart} - {$cEnd}).",
                ]);
            }
        }
    }

    private function normalizeTime(string $time): string
    {
        return strlen($time) === 5 ? $time.':00' : $time;
    }
}
