<?php

declare(strict_types=1);

namespace App\Http\Resources\Admin;

use App\Models\Branch;
use App\Models\Career;
use App\Models\Classroom;
use App\Models\Course;
use App\Models\CourseSchedule;
use App\Models\Enrollment;
use App\Models\ScheduledCourse;
use App\Models\Student;
use App\Models\Teacher;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class EnrollmentContextResource extends JsonResource
{
    /**
     * @param  Collection<int, ScheduledCourse>  $scheduledCourses
     * @param  Collection<int, Branch>|null  $branches
     * @param  Collection<int, Career>|null  $careers
     * @param  Collection<int, Classroom>|null  $classrooms
     * @param  Collection<int, Teacher>|null  $teachers
     * @param  Collection<int, Course>|null  $courses
     * @param  Collection<int, Student>|null  $students
     */
    public function __construct(
        protected string $tab,
        protected string $scope,
        protected string $todayInPeru,
        protected Collection $scheduledCourses,
        protected ?Collection $branches = null,
        protected ?Collection $careers = null,
        protected ?Collection $classrooms = null,
        protected ?Collection $teachers = null,
        protected ?Collection $courses = null,
        protected ?Collection $students = null,
    ) {
        parent::__construct(null);
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $payload = [
            'tab' => $this->tab,
            'scope' => $this->scope,
        ];

        if ($this->branches !== null) {
            $payload['branches'] = $this->mapBranches($this->branches);
        }

        if ($this->careers !== null) {
            $payload['careers'] = $this->mapCareers($this->careers);
        }

        if ($this->classrooms !== null) {
            $payload['classrooms'] = $this->mapClassrooms($this->classrooms);
        }

        if ($this->courses !== null) {
            $payload['courses'] = $this->mapCourses($this->courses);
        }

        if ($this->teachers !== null) {
            $payload['teachers'] = $this->mapTeachers($this->teachers);
        }

        $payload['scheduled_courses'] = $this->mapScheduledCourses($this->scheduledCourses);

        if ($this->students !== null) {
            $payload['students'] = $this->mapStudents($this->students);
        }

        return $payload;
    }

    /**
     * @param  Collection<int, Branch>  $branches
     * @return list<array<string, mixed>>
     */
    private function mapBranches(Collection $branches): array
    {
        return array_values($branches->map(fn (Branch $b): array => [
            'id' => $b->id,
            'name' => $b->name,
            'code' => $b->code ?? 'SED-'.$b->id,
            'address' => $b->address ?? '',
            'phone' => $b->phone ?? '',
        ])->all());
    }

    /**
     * @param  Collection<int, Career>  $careers
     * @return list<array<string, mixed>>
     */
    private function mapCareers(Collection $careers): array
    {
        return array_values($careers->map(fn (Career $c): array => [
            'id' => $c->id,
            'name' => $c->name,
            'description' => $c->description,
        ])->all());
    }

    /**
     * @param  Collection<int, Classroom>  $classrooms
     * @return list<array<string, mixed>>
     */
    private function mapClassrooms(Collection $classrooms): array
    {
        return array_values($classrooms->map(fn (Classroom $c): array => [
            'id' => $c->id,
            'branch_id' => $c->branch_id,
            'branch_name' => $c->branch->name,
            'name' => $c->name,
            'capacity' => $c->capacity,
        ])->all());
    }

    /**
     * @param  Collection<int, Teacher>  $teachers
     * @return list<array<string, mixed>>
     */
    private function mapTeachers(Collection $teachers): array
    {
        return array_values($teachers->map(fn (Teacher $t): array => [
            'id' => $t->id,
            'full_name' => $t->user->full_name ?? 'Sin nombre',
            'specialty' => $t->specialty ?? '',
        ])->all());
    }

    /**
     * @param  Collection<int, Course>  $courses
     * @return list<array<string, mixed>>
     */
    private function mapCourses(Collection $courses): array
    {
        return array_values($courses->map(function (Course $c): array {
            $career = $c->module?->careers->first();

            return [
                'id' => $c->id,
                'name' => $c->name,
                'duration_in_weeks' => (int) ($c->duration_in_weeks ?: 4),
                'module_id' => $c->module_id,
                'module_name' => $c->module?->name,
                'career_id' => $career?->id,
                'career_name' => $career?->name,
                'is_workshop' => (bool) $c->is_workshop,
            ];
        })->all());
    }

    /**
     * @param  Collection<int, ScheduledCourse>  $scheduledCourses
     * @return list<array<string, mixed>>
     */
    private function mapScheduledCourses(Collection $scheduledCourses): array
    {
        return array_values($scheduledCourses->map(function (ScheduledCourse $sc): array {
            $firstSchedule = $sc->schedules->first();
            $classroom = $firstSchedule?->classroom;
            $career = $sc->course->module?->careers->first();

            $startDate = $sc->start_date->format('Y-m-d');
            $endDate = $sc->end_date->format('Y-m-d');

            $days = array_values($sc->schedules->map(fn (CourseSchedule $s): string => $s->day_of_week->value)->all());
            $dayLabels = array_values($sc->schedules->map(fn (CourseSchedule $s): string => $s->day_of_week->label())->unique()->all());

            $startTime = $firstSchedule !== null ? substr((string) $firstSchedule->start_time, 0, 5) : '18:00';
            $endTime = $firstSchedule !== null ? substr((string) $firstSchedule->end_time, 0, 5) : '20:00';

            $status = match (true) {
                $this->todayInPeru < $startDate => 'programado',
                $this->todayInPeru > $endDate => 'finalizado',
                default => 'en_curso',
            };

            return [
                'id' => $sc->id,
                'course_id' => $sc->course_id,
                'course_name' => $sc->course->name,
                'career_id' => $career?->id,
                'career_name' => $career?->name,
                'is_workshop' => (bool) $sc->course->is_workshop,
                'branch_id' => $sc->branch_id,
                'branch_name' => $sc->branch->name,
                'classroom_id' => $classroom->id ?? 0,
                'classroom_name' => $classroom->name ?? 'Sin aula',
                'teacher_id' => $sc->teacher_id,
                'teacher_name' => $sc->teacher?->user->full_name ?? 'Sin docente',
                'start_date' => $startDate,
                'end_date' => $endDate,
                'day_of_week' => $dayLabels !== [] ? implode(', ', $dayLabels) : 'Por definir',
                'days' => $days,
                'start_time' => $startTime,
                'end_time' => $endTime,
                'time_range' => $firstSchedule !== null ? "{$startTime} - {$endTime}" : 'Por definir',
                'capacity' => (int) ($classroom->capacity ?? 0),
                'enrolled_count' => (int) ($sc->enrollments_count ?? 0),
                'status' => $status,
            ];
        })->all());
    }

    /**
     * @param  Collection<int, Student>  $students
     * @return list<array<string, mixed>>
     */
    private function mapStudents(Collection $students): array
    {
        return array_values($students->map(function (Student $s): array {
            $user = $s->user;
            $guardian = $s->guardian;

            $enrollments = array_values($s->enrollments->map(function (Enrollment $e): array {
                $sc = $e->scheduledCourse;
                $course = $sc->course;
                $career = $course->module?->careers->first();
                $firstSchedule = $sc->schedules->first();
                $dayLabels = array_values($sc->schedules->map(fn (CourseSchedule $sch): string => $sch->day_of_week->label())->unique()->all());
                $timeRange = $firstSchedule !== null
                    ? substr((string) $firstSchedule->start_time, 0, 5).' - '.substr((string) $firstSchedule->end_time, 0, 5)
                    : 'Por definir';

                return [
                    'id' => $e->id,
                    'scheduled_course_id' => $e->scheduled_course_id,
                    'course_id' => $sc->course_id,
                    'course_name' => $course->name,
                    'career_id' => $career?->id,
                    'career_name' => $career?->name,
                    'is_workshop' => (bool) $course->is_workshop,
                    'branch_id' => $sc->branch_id,
                    'branch_name' => $sc->branch->name,
                    'classroom_name' => $firstSchedule->classroom->name ?? 'Sin aula',
                    'start_date' => $sc->start_date->format('Y-m-d'),
                    'end_date' => $sc->end_date->format('Y-m-d'),
                    'day_of_week' => $dayLabels !== [] ? implode(', ', $dayLabels) : 'Por definir',
                    'time_range' => $timeRange,
                    'enrollment_date' => $e->enrollment_date->format('Y-m-d'),
                    'status' => $e->status->value,
                    'notes' => $e->notes,
                ];
            })->all());

            return [
                'id' => $s->id,
                'user_id' => $s->user_id,
                'document' => $user->document ?? '',
                'document_type' => $user !== null ? $user->document_type->value : 'dni',
                'first_name' => $user->first_name ?? '',
                'paternal_surname' => $user->paternal_surname ?? '',
                'maternal_surname' => $user?->maternal_surname,
                'full_name' => $user->full_name ?? '',
                'birth_date' => $user?->birth_date?->format('Y-m-d'),
                'phone' => $user->phone ?? '',
                'email' => $user->email ?? '',
                'guardian' => $guardian !== null ? [
                    'id' => $guardian->id,
                    'document' => $guardian->document,
                    'first_name' => $guardian->first_name,
                    'paternal_surname' => $guardian->paternal_surname,
                    'maternal_surname' => $guardian->maternal_surname,
                    'full_name' => $guardian->full_name,
                    'phone' => $guardian->phone ?? '',
                    'email' => $guardian->email ?? '',
                ] : null,
                'enrollments' => $enrollments,
            ];
        })->all());
    }
}
