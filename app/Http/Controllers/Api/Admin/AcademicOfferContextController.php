<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Http\Resources\Admin\AcademicOfferContextResource;
use App\Models\Branch;
use App\Models\Career;
use App\Models\Course;
use App\Models\Module;
use App\Models\Staff;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class AcademicOfferContextController extends Controller
{
    /**
     * Devuelve en un solo JSON el contexto completo de la Oferta Académica (sedes, carreras, módulos y cursos/talleres).
     */
    public function __invoke(Request $request): JsonResponse
    {
        $staff = $this->requireStaff($request);
        $branchFilterId = $staff->isAdmin() ? null : $staff->branch_id;

        $resource = new AcademicOfferContextResource(
            branches: $this->queryBranches($branchFilterId),
            careers: $this->queryCareers(),
            modules: $this->queryModules(),
            courses: $this->queryCourses(),
        );

        return response()->json($resource->resolve($request));
    }

    /**
     * @return Collection<int, Branch>
     */
    private function queryBranches(?int $branchFilterId): Collection
    {
        $query = Branch::query()
            ->select(['id', 'name', 'code', 'address', 'phone'])
            ->where('is_active', true)
            ->orderBy('id');

        if ($branchFilterId !== null) {
            $query->where('id', $branchFilterId);
        }

        return $query->get();
    }

    /**
     * @return Collection<int, Career>
     */
    private function queryCareers(): Collection
    {
        return Career::query()
            ->select(['id', 'name', 'description', 'duration_in_weeks'])
            ->with([
                'modules' => fn ($q) => $q->select(['modules.id', 'modules.name', 'modules.duration_in_weeks'])->orderBy('career_module.order'),
                'branches' => fn ($q) => $q->select(['branches.id'])->where('branches.is_active', true),
            ])
            ->withCount('studentCareers')
            ->orderBy('id')
            ->get();
    }

    /**
     * @return Collection<int, Module>
     */
    private function queryModules(): Collection
    {
        return Module::query()
            ->select(['id', 'name', 'description', 'duration_in_weeks'])
            ->with([
                'careers' => fn ($q) => $q->select(['careers.id', 'careers.name']),
                'courses' => fn ($q) => $q->select(['id', 'module_id', 'name', 'description', 'duration_in_weeks', 'is_workshop'])->orderBy('id'),
            ])
            ->withCount(['courses', 'careers', 'enrollments'])
            ->orderBy('id')
            ->get();
    }

    /**
     * @return Collection<int, Course>
     */
    private function queryCourses(): Collection
    {
        return Course::query()
            ->select(['id', 'module_id', 'name', 'description', 'duration_in_weeks', 'is_workshop'])
            ->with(['module:id,name'])
            ->withCount('scheduledCourses')
            ->orderBy('id')
            ->get();
    }

    private function requireStaff(Request $request): Staff
    {
        $staff = $request->user()?->staff;
        abort_if($staff === null, 403, 'Acceso restringido únicamente a personal administrativo (Staff).');

        return $staff;
    }
}
