<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Resources\PublicCatalogResource;
use App\Models\Branch;
use App\Models\Career;
use App\Models\Course;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class PublicCatalogController extends Controller
{
    /**
     * Catálogo público de oferta académica (sedes activas, carreras técnicas y talleres libres).
     * Endpoint de solo lectura sin información sensible ni personal.
     */
    public function __invoke(Request $request): JsonResponse
    {
        $branches = Branch::query()
            ->select(['id', 'name', 'code', 'address', 'phone'])
            ->where('is_active', true)
            ->withCount('classrooms')
            ->orderBy('id')
            ->get();

        $careers = Career::query()
            ->select(['id', 'name', 'description', 'duration_in_weeks'])
            ->with([
                'modules' => fn ($q) => $q->select(['modules.id', 'modules.name', 'modules.duration_in_weeks'])->orderBy('career_module.order'),
                'branches' => fn ($q) => $q->select(['branches.id', 'branches.name'])->where('branches.is_active', true)->orderBy('branches.id'),
            ])
            ->orderBy('id')
            ->get();

        $workshops = Course::query()
            ->select(['id', 'name', 'description', 'duration_in_weeks'])
            ->where('is_workshop', true)
            ->orderBy('id')
            ->get();

        $resource = new PublicCatalogResource(
            branches: $branches,
            careers: $careers,
            workshops: $workshops,
        );

        return response()->json($resource->resolve($request));
    }
}
