<?php

declare(strict_types=1);

namespace App\Services;

use App\Enums\EnrollmentStatus;
use App\Enums\StudentCareerStatus;
use App\Models\Career;
use App\Models\Course;
use App\Models\Enrollment;
use App\Models\Module;
use App\Models\StudentCareer;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\Pivot;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class StudentCareerProgressService
{
    /**
     * Carga un expediente de carrera con módulos, cursos no-taller y matrículas para calcular progreso.
     * Reutilizable en /api/admin, /api/estudiante y /api/apoderado.
     */
    public function loadWithCurricularRelations(int $studentCareerId): StudentCareer
    {
        return StudentCareer::query()
            ->select(['id', 'student_id', 'career_id', 'branch_id', 'admission_date', 'status'])
            ->whereKey($studentCareerId)
            ->with([
                'student:id,user_id',
                'student.user:id,first_name,paternal_surname,maternal_surname,document,document_type',
                'career:id,name,duration_in_weeks',
                'career.modules' => function ($q): void {
                    $q->select(['modules.id', 'modules.name', 'modules.duration_in_weeks'])
                        ->orderBy('career_module.order')
                        ->orderBy('modules.id');
                },
                'career.modules.courses' => function ($q): void {
                    $q->select(['id', 'module_id', 'name', 'duration_in_weeks'])
                        ->where('is_workshop', false)
                        ->orderBy('id');
                },
                'branch:id,name',
                'enrollments' => function ($q): void {
                    $q->select(['id', 'scheduled_course_id', 'student_id', 'student_career_id', 'module_id', 'enrollment_date', 'status', 'notes'])
                        ->whereHas('scheduledCourse', fn (Builder $sc) => $sc->whereHas('course')->whereHas('branch'))
                        ->orderByDesc('enrollment_date')
                        ->orderByDesc('id');
                },
                'enrollments.scheduledCourse:id,branch_id,course_id',
                'enrollments.scheduledCourse.branch:id,name',
                'enrollments.scheduledCourse.course:id,name',
            ])
            ->withCount('enrollments')
            ->firstOrFail();
    }

    /**
     * Calcula el avance curricular real del estudiante sobre los módulos y cursos de la carrera.
     *
     * @return array<string, mixed>
     */
    public function buildProgress(StudentCareer $studentCareer): array
    {
        $modules = $studentCareer->career->modules;
        $courseIds = [];

        foreach ($modules as $module) {
            foreach ($module->courses as $course) {
                $courseIds[] = $course->id;
            }
        }

        /** @var array<int, array{status: string, enrollment_id: int, priority: int}> $bestByCourse */
        $bestByCourse = [];

        if ($courseIds !== []) {
            $studentEnrollments = Enrollment::query()
                ->select(['id', 'scheduled_course_id', 'student_id', 'student_career_id', 'status'])
                ->where('student_id', $studentCareer->student_id)
                ->whereHas('scheduledCourse', fn (Builder $sc) => $sc->whereIn('course_id', $courseIds))
                ->with(['scheduledCourse:id,course_id'])
                ->get();

            foreach ($studentEnrollments as $enr) {
                $courseId = $enr->scheduledCourse->course_id;
                [$labelStatus, $priority] = match ($enr->status) {
                    EnrollmentStatus::COMPLETADO => ['completado', 4],
                    EnrollmentStatus::CONVALIDADO => ['convalidado', 3],
                    EnrollmentStatus::ACTIVO, EnrollmentStatus::PREINSCRITO => ['en_curso', 2],
                    EnrollmentStatus::RETIRADO, EnrollmentStatus::ANULADO => ['pendiente', 1],
                };

                if (! isset($bestByCourse[$courseId]) || $priority > $bestByCourse[$courseId]['priority']) {
                    $bestByCourse[$courseId] = [
                        'status' => $labelStatus,
                        'enrollment_id' => $enr->id,
                        'priority' => $priority,
                    ];
                }
            }
        }

        $totalCourses = 0;
        $completedCourses = 0;
        $inProgressCourses = 0;
        $completedModules = 0;
        $modulesOutput = [];

        foreach ($modules as $module) {
            /** @var Module $module */
            $moduleCourses = [];
            $moduleTotal = 0;
            $moduleCompleted = 0;

            foreach ($module->courses as $course) {
                /** @var Course $course */
                $totalCourses++;
                $moduleTotal++;

                $record = $bestByCourse[$course->id] ?? null;
                $courseStatus = $record !== null ? $record['status'] : 'pendiente';
                $enrollmentId = ($record !== null && $courseStatus !== 'pendiente') ? $record['enrollment_id'] : null;

                if ($courseStatus === 'completado' || $courseStatus === 'convalidado') {
                    $completedCourses++;
                    $moduleCompleted++;
                } elseif ($courseStatus === 'en_curso') {
                    $inProgressCourses++;
                }

                $moduleCourses[] = [
                    'id' => $course->id,
                    'name' => $course->name,
                    'duration_in_weeks' => $course->duration_in_weeks,
                    'status' => $courseStatus,
                    'enrollment_id' => $enrollmentId,
                ];
            }

            $isModuleCompleted = $moduleTotal > 0 && $moduleCompleted === $moduleTotal;
            if ($isModuleCompleted) {
                $completedModules++;
            }

            $pivot = $module->getRelationValue('pivot');
            $pivotOrder = $pivot instanceof Pivot ? $pivot->getAttribute('order') : null;

            $modulesOutput[] = [
                'id' => $module->id,
                'name' => $module->name,
                'order' => $pivotOrder !== null ? (int) $pivotOrder : null,
                'duration_in_weeks' => $module->duration_in_weeks,
                'is_completed' => $isModuleCompleted,
                'courses' => $moduleCourses,
            ];
        }

        $pendingCourses = $totalCourses - $completedCourses - $inProgressCourses;
        $percentage = $totalCourses > 0 ? round(($completedCourses / $totalCourses) * 100, 1) : 0.0;

        return [
            'total_modules' => $modules->count(),
            'completed_modules' => $completedModules,
            'total_courses' => $totalCourses,
            'completed_courses' => $completedCourses,
            'in_progress_courses' => $inProgressCourses,
            'pending_courses' => $pendingCourses,
            'completion_percentage' => $percentage,
            'modules' => $modulesOutput,
        ];
    }

    /**
     * Admite un estudiante a una carrera o reactiva su expediente si estaba retirado.
     *
     * @return array{0: StudentCareer, 1: bool}
     */
    public function admitOrReactivate(
        int $studentId,
        int $careerId,
        int $branchId,
        string $admissionDate,
        StudentCareerStatus $status,
        bool $allowCrossBranchReactivation,
    ): array {
        $this->assertCareerAvailableInBranch($careerId, $branchId);

        /** @var array{0: StudentCareer, 1: bool} $result */
        $result = DB::transaction(function () use (
            $studentId,
            $careerId,
            $branchId,
            $admissionDate,
            $status,
            $allowCrossBranchReactivation
        ): array {
            $existing = StudentCareer::query()
                ->where('student_id', $studentId)
                ->where('career_id', $careerId)
                ->first();

            if ($existing !== null) {
                if ($existing->status !== StudentCareerStatus::RETIRADO) {
                    throw ValidationException::withMessages([
                        'career_id' => 'El estudiante ya cuenta con un expediente vigente en esta carrera.',
                    ]);
                }

                if (! $allowCrossBranchReactivation && $existing->branch_id !== $branchId) {
                    abort(403, 'El expediente retirado pertenece a otra sede; solo Dirección General puede trasladarlo.');
                }

                $existing->update([
                    'branch_id' => $branchId,
                    'admission_date' => $admissionDate,
                    'status' => $status,
                ]);

                return [$existing, true];
            }

            $created = StudentCareer::query()->create([
                'student_id' => $studentId,
                'career_id' => $careerId,
                'branch_id' => $branchId,
                'admission_date' => $admissionDate,
                'status' => $status,
            ]);

            return [$created, false];
        });

        return $result;
    }

    public function assertCareerAvailableInBranch(int $careerId, int $branchId): void
    {
        $isAvailable = Career::query()
            ->whereKey($careerId)
            ->whereHas('branches', fn (Builder $q) => $q->where('branches.id', $branchId))
            ->exists();

        if (! $isAvailable) {
            throw ValidationException::withMessages([
                'career_id' => 'La carrera seleccionada no está habilitada para dictarse en esta sede.',
            ]);
        }
    }
}
