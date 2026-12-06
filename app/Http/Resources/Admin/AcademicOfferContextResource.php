<?php

declare(strict_types=1);

namespace App\Http\Resources\Admin;

use App\Models\Branch;
use App\Models\Career;
use App\Models\Course;
use App\Models\Module;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Relations\Pivot;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class AcademicOfferContextResource extends JsonResource
{
    /**
     * @param  Collection<int, Branch>  $branches
     * @param  Collection<int, Career>  $careers
     * @param  Collection<int, Module>  $modules
     * @param  Collection<int, Course>  $courses
     */
    public function __construct(
        protected Collection $branches,
        protected Collection $careers,
        protected Collection $modules,
        protected Collection $courses,
    ) {
        parent::__construct(null);
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'branches' => $this->mapBranches($this->branches),
            'careers' => $this->mapCareers($this->careers),
            'modules' => $this->mapModules($this->modules),
            'courses' => $this->mapCourses($this->courses),
        ];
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
        return array_values($careers->map(function (Career $c): array {
            $studentsCount = (int) ($c->student_careers_count ?? 0);

            return [
                'id' => $c->id,
                'name' => $c->name,
                'description' => $c->description ?? '',
                'duration_in_weeks' => $c->duration_in_weeks,
                'available_branch_ids' => array_values($c->branches->pluck('id')->map(fn ($id): int => (int) $id)->all()),
                'students_count' => $studentsCount,
                'has_dependencies' => $studentsCount > 0,
                'modules' => array_values($c->modules->map(function (Module $m, int $index): array {
                    $pivot = $m->getRelationValue('pivot');
                    $order = $pivot instanceof Pivot ? $pivot->getAttribute('order') : null;

                    return [
                        'id' => $m->id,
                        'name' => $m->name,
                        'duration_in_weeks' => (int) ($m->duration_in_weeks ?: 8),
                        'order' => $order !== null ? (int) $order : ($index + 1),
                    ];
                })->all()),
            ];
        })->all());
    }

    /**
     * @param  Collection<int, Module>  $modules
     * @return list<array<string, mixed>>
     */
    private function mapModules(Collection $modules): array
    {
        return array_values($modules->map(function (Module $m): array {
            $coursesCount = (int) ($m->courses_count ?? 0);
            $careersCount = (int) ($m->careers_count ?? 0);
            $enrollmentsCount = (int) ($m->enrollments_count ?? 0);

            return [
                'id' => $m->id,
                'name' => $m->name,
                'description' => $m->description ?? '',
                'duration_in_weeks' => (int) ($m->duration_in_weeks ?: 8),
                'careers_associated' => array_values($m->careers->pluck('name')->map(fn ($name): string => (string) $name)->all()),
                'courses_count' => $coursesCount,
                'has_dependencies' => $coursesCount > 0 || $careersCount > 0 || $enrollmentsCount > 0,
                'courses' => array_values($m->courses->map(fn (Course $c): array => [
                    'id' => $c->id,
                    'name' => $c->name,
                    'description' => $c->description ?? '',
                    'duration_in_weeks' => (int) ($c->duration_in_weeks ?: 4),
                    'is_workshop' => (bool) $c->is_workshop,
                ])->all()),
            ];
        })->all());
    }

    /**
     * @param  Collection<int, Course>  $courses
     * @return list<array<string, mixed>>
     */
    private function mapCourses(Collection $courses): array
    {
        return array_values($courses->map(function (Course $c): array {
            $scheduledCount = (int) ($c->scheduled_courses_count ?? 0);

            return [
                'id' => $c->id,
                'module_id' => $c->module_id,
                'module_name' => $c->module?->name,
                'name' => $c->name,
                'description' => $c->description ?? '',
                'duration_in_weeks' => (int) ($c->duration_in_weeks ?: 4),
                'is_workshop' => (bool) $c->is_workshop,
                'scheduled_courses_count' => $scheduledCount,
                'has_scheduled_courses' => $scheduledCount > 0,
            ];
        })->all());
    }
}
