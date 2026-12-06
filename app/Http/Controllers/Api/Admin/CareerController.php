<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Http\Resources\Admin\CareerResource;
use App\Models\Career;
use App\Models\Module;
use App\Models\Staff;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class CareerController extends Controller
{
    /**
     * Lista carreras técnicas con módulos, sedes habilitadas y conteo de alumnos.
     */
    public function index(Request $request): JsonResponse
    {
        $this->requireStaff($request);

        $validated = $request->validate([
            'branch_id' => ['nullable', 'integer', Rule::exists('branches', 'id')->whereNull('deleted_at')->where('is_active', true)],
            'search' => ['nullable', 'string', 'max:120'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $query = Career::query()
            ->select(['id', 'name', 'description', 'duration_in_weeks'])
            ->with([
                'branches' => fn ($q) => $q->select(['branches.id', 'branches.name', 'branches.code'])->where('branches.is_active', true)->orderBy('branches.id'),
                'modules' => fn ($q) => $q->select(['modules.id', 'modules.name', 'modules.duration_in_weeks'])->orderBy('career_module.order')->orderBy('modules.id'),
            ])
            ->withCount('studentCareers');

        if (isset($validated['branch_id'])) {
            $branchId = (int) $validated['branch_id'];
            $query->whereHas('branches', fn (Builder $q) => $q->where('branches.id', $branchId));
        }

        $search = isset($validated['search']) ? trim((string) $validated['search']) : '';
        if ($search !== '') {
            $like = '%'.mb_strtolower($search).'%';
            $query->where(function (Builder $q) use ($like): void {
                $q->whereRaw('LOWER(name) LIKE ?', [$like])
                    ->orWhereRaw('LOWER(COALESCE(description, \'\')) LIKE ?', [$like]);
            });
        }

        $query->orderBy('id');

        if (isset($validated['per_page'])) {
            $paginator = $query->paginate((int) $validated['per_page']);

            return response()->json([
                'data' => CareerResource::collection($paginator->items())->resolve($request),
                'meta' => [
                    'current_page' => $paginator->currentPage(),
                    'last_page' => $paginator->lastPage(),
                    'per_page' => $paginator->perPage(),
                    'total' => $paginator->total(),
                ],
            ]);
        }

        return response()->json([
            'data' => CareerResource::collection($query->get())->resolve($request),
        ]);
    }

    /**
     * Devuelve el detalle de una carrera técnica.
     */
    public function show(Request $request, Career $career): JsonResponse
    {
        $this->requireStaff($request);

        $loaded = $this->loadCareerDetail($career->id);

        return response()->json([
            'data' => (new CareerResource($loaded))->resolve($request),
        ]);
    }

    /**
     * Devuelve los módulos activos asignables a una carrera (permite módulos compartidos).
     */
    public function assignableModules(Request $request): JsonResponse
    {
        $this->requireAdmin($request);

        $validated = $request->validate([
            'career_id' => ['nullable', 'integer', Rule::exists('careers', 'id')->whereNull('deleted_at')],
        ]);

        $query = Module::query()
            ->select(['id', 'name', 'duration_in_weeks'])
            ->orderBy('id');

        if (isset($validated['career_id'])) {
            $careerId = (int) $validated['career_id'];
            $query->whereDoesntHave('careers', fn (Builder $q) => $q->where('careers.id', $careerId));
        }

        $modules = array_values($query->get()->map(fn (Module $m): array => [
            'id' => $m->id,
            'name' => $m->name,
            'duration_in_weeks' => $m->duration_in_weeks ?? 8,
        ])->all());

        return response()->json([
            'modules' => $modules,
        ]);
    }

    /**
     * Crea una carrera técnica y sincroniza sus módulos y sedes habilitadas (solo Admin General).
     */
    public function store(Request $request): JsonResponse
    {
        $this->requireAdmin($request);

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255', Rule::unique('careers', 'name')->whereNull('deleted_at')],
            'description' => ['nullable', 'string', 'max:1000'],
            'duration_in_weeks' => ['nullable', 'integer', 'min:1', 'max:200'],
            'modules' => ['nullable', 'array'],
            'modules.*.id' => ['required', 'integer', 'distinct', Rule::exists('modules', 'id')->whereNull('deleted_at')],
            'modules.*.order' => ['nullable', 'integer', 'min:1'],
            'branch_ids' => ['nullable', 'array'],
            'branch_ids.*' => ['integer', Rule::exists('branches', 'id')->whereNull('deleted_at')->where('is_active', true)],
            'available_branch_ids' => ['nullable', 'array'],
            'available_branch_ids.*' => ['integer', Rule::exists('branches', 'id')->whereNull('deleted_at')->where('is_active', true)],
        ], [
            'name.required' => 'El nombre de la carrera técnica es obligatorio.',
            'name.unique' => 'Ya existe una carrera técnica registrada con ese nombre.',
            'modules.*.id.distinct' => 'No se puede asignar el mismo módulo más de una vez en la misma carrera.',
        ]);

        /** @var Career $career */
        $career = DB::transaction(function () use ($validated): Career {
            $duration = isset($validated['duration_in_weeks']) ? (int) $validated['duration_in_weeks'] : null;

            /** @var list<array{id: int|string, order?: int|string|null}> $modulesInput */
            $modulesInput = $validated['modules'] ?? [];

            if ($duration === null && $modulesInput !== []) {
                $moduleIds = array_column($modulesInput, 'id');
                $sumWeeks = (int) Module::query()->whereIn('id', $moduleIds)->sum('duration_in_weeks');
                $duration = $sumWeeks > 0 ? $sumWeeks : null;
            }

            $career = Career::query()->create([
                'name' => trim((string) $validated['name']),
                'description' => $this->normalizeNullableString($validated['description'] ?? null),
                'duration_in_weeks' => $duration,
            ]);

            if ($modulesInput !== []) {
                $syncData = [];
                foreach ($modulesInput as $index => $mod) {
                    $syncData[(int) $mod['id']] = ['order' => (int) ($mod['order'] ?? ($index + 1))];
                }
                $career->modules()->sync($syncData);
            }

            $branchIds = $validated['branch_ids'] ?? $validated['available_branch_ids'] ?? null;
            if ($branchIds !== null) {
                $career->branches()->sync($branchIds);
            }

            return $career;
        });

        $loaded = $this->loadCareerDetail($career->id);

        return response()->json([
            'message' => "Carrera \"{$loaded->name}\" registrada exitosamente.",
            'data' => (new CareerResource($loaded))->resolve($request),
        ], 201);
    }

    /**
     * Actualiza una carrera técnica y sincroniza módulos/sedes (solo Admin General).
     */
    public function update(Request $request, Career $career): JsonResponse
    {
        $this->requireAdmin($request);

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255', Rule::unique('careers', 'name')->whereNull('deleted_at')->ignore($career->id)],
            'description' => ['nullable', 'string', 'max:1000'],
            'duration_in_weeks' => ['nullable', 'integer', 'min:1', 'max:200'],
            'modules' => ['nullable', 'array'],
            'modules.*.id' => ['required', 'integer', 'distinct', Rule::exists('modules', 'id')->whereNull('deleted_at')],
            'modules.*.order' => ['nullable', 'integer', 'min:1'],
            'branch_ids' => ['nullable', 'array'],
            'branch_ids.*' => ['integer', Rule::exists('branches', 'id')->whereNull('deleted_at')->where('is_active', true)],
            'available_branch_ids' => ['nullable', 'array'],
            'available_branch_ids.*' => ['integer', Rule::exists('branches', 'id')->whereNull('deleted_at')->where('is_active', true)],
        ], [
            'name.required' => 'El nombre de la carrera técnica es obligatorio.',
            'name.unique' => 'Ya existe otra carrera técnica registrada con ese nombre.',
            'modules.*.id.distinct' => 'No se puede asignar el mismo módulo más de una vez en la misma carrera.',
        ]);

        DB::transaction(function () use ($career, $validated): void {
            $duration = isset($validated['duration_in_weeks']) ? (int) $validated['duration_in_weeks'] : null;

            /** @var list<array{id: int|string, order?: int|string|null}> $modulesInput */
            $modulesInput = $validated['modules'] ?? [];

            if ($duration === null && $modulesInput !== []) {
                $moduleIds = array_column($modulesInput, 'id');
                $sumWeeks = (int) Module::query()->whereIn('id', $moduleIds)->sum('duration_in_weeks');
                $duration = $sumWeeks > 0 ? $sumWeeks : null;
            }

            $career->update([
                'name' => trim((string) $validated['name']),
                'description' => $this->normalizeNullableString($validated['description'] ?? null),
                'duration_in_weeks' => $duration,
            ]);

            if (array_key_exists('modules', $validated)) {
                $syncData = [];
                foreach ($modulesInput as $index => $mod) {
                    $syncData[(int) $mod['id']] = ['order' => (int) ($mod['order'] ?? ($index + 1))];
                }
                $career->modules()->sync($syncData);
            }

            if (array_key_exists('branch_ids', $validated) || array_key_exists('available_branch_ids', $validated)) {
                $branchIds = $validated['branch_ids'] ?? $validated['available_branch_ids'] ?? [];
                $career->branches()->sync($branchIds);
            }
        });

        $loaded = $this->loadCareerDetail($career->id);

        return response()->json([
            'message' => "Carrera \"{$loaded->name}\" actualizada exitosamente.",
            'data' => (new CareerResource($loaded))->resolve($request),
        ]);
    }

    /**
     * Elimina una carrera siempre que no tenga alumnos admitidos (solo Admin General).
     */
    public function destroy(Request $request, Career $career): JsonResponse
    {
        $this->requireAdmin($request);

        if ($career->studentCareers()->exists()) {
            throw ValidationException::withMessages([
                'career' => 'No se puede eliminar la carrera técnica porque cuenta con alumnos registrados en ella.',
            ]);
        }

        DB::transaction(function () use ($career): void {
            $career->modules()->detach();
            $career->branches()->detach();
            $career->delete();
        });

        return response()->json([
            'message' => 'Carrera técnica eliminada correctamente.',
        ]);
    }

    private function loadCareerDetail(int $careerId): Career
    {
        return Career::query()
            ->select(['id', 'name', 'description', 'duration_in_weeks'])
            ->whereKey($careerId)
            ->with([
                'branches' => fn ($q) => $q->select(['branches.id', 'branches.name', 'branches.code'])->where('branches.is_active', true)->orderBy('branches.id'),
                'modules' => fn ($q) => $q->select(['modules.id', 'modules.name', 'modules.duration_in_weeks'])->orderBy('career_module.order')->orderBy('modules.id'),
            ])
            ->withCount('studentCareers')
            ->firstOrFail();
    }

    private function requireStaff(Request $request): Staff
    {
        $staff = $request->user()?->staff;
        abort_if(! $staff instanceof Staff, 403, 'Acceso restringido al personal administrativo.');

        return $staff;
    }

    private function requireAdmin(Request $request): Staff
    {
        $staff = $this->requireStaff($request);
        abort_if(! $staff->isAdmin(), 403, 'Acceso denegado. Solo la Dirección General puede gestionar carreras técnicas.');

        return $staff;
    }

    private function normalizeNullableString(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }

        $trimmed = trim((string) $value);

        return $trimmed === '' ? null : $trimmed;
    }
}
