<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Http\Resources\Admin\ModuleResource;
use App\Models\Course;
use App\Models\Module;
use App\Models\Staff;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class ModuleController extends Controller
{
    /**
     * Lista módulos formativos con sus carreras asociadas y cursos.
     */
    public function index(Request $request): JsonResponse
    {
        $this->requireStaff($request);

        $validated = $request->validate([
            'career_id' => ['nullable', 'integer', Rule::exists('careers', 'id')->whereNull('deleted_at')],
            'search' => ['nullable', 'string', 'max:120'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $query = Module::query()
            ->select(['id', 'name', 'description', 'duration_in_weeks'])
            ->with([
                'careers' => fn ($q) => $q->select(['careers.id', 'careers.name'])->orderBy('careers.id'),
                'courses' => fn ($q) => $q->select(['id', 'module_id', 'name', 'description', 'duration_in_weeks', 'is_workshop'])->orderBy('id'),
            ])
            ->withCount(['courses', 'careers']);

        if (isset($validated['career_id'])) {
            $careerId = (int) $validated['career_id'];
            $query->whereHas('careers', fn (Builder $q) => $q->where('careers.id', $careerId));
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
                'data' => ModuleResource::collection($paginator->items())->resolve($request),
                'meta' => [
                    'current_page' => $paginator->currentPage(),
                    'last_page' => $paginator->lastPage(),
                    'per_page' => $paginator->perPage(),
                    'total' => $paginator->total(),
                ],
            ]);
        }

        return response()->json([
            'data' => ModuleResource::collection($query->get())->resolve($request),
        ]);
    }

    /**
     * Devuelve el detalle de un módulo formativo.
     */
    public function show(Request $request, Module $module): JsonResponse
    {
        $this->requireStaff($request);

        $loaded = $this->loadModuleDetail($module->id);

        return response()->json([
            'data' => (new ModuleResource($loaded))->resolve($request),
        ]);
    }

    /**
     * Devuelve únicamente los cursos asignables (excluye talleres libres y cursos de otros módulos).
     */
    public function assignableCourses(Request $request): JsonResponse
    {
        $this->requireAdmin($request);

        $validated = $request->validate([
            'module_id' => ['nullable', 'integer', Rule::exists('modules', 'id')->whereNull('deleted_at')],
        ]);

        $query = Course::query()
            ->select(['id', 'name', 'duration_in_weeks', 'module_id'])
            ->where('is_workshop', false)
            ->orderBy('id');

        if (isset($validated['module_id'])) {
            $moduleId = (int) $validated['module_id'];
            $query->where(fn (Builder $q) => $q->whereNull('module_id')->orWhere('module_id', $moduleId));
        } else {
            $query->whereNull('module_id');
        }

        $courses = array_values($query->get()->map(fn (Course $c): array => [
            'id' => $c->id,
            'name' => $c->name,
            'duration_in_weeks' => $c->duration_in_weeks ?? 4,
            'module_id' => $c->module_id,
        ])->all());

        return response()->json([
            'courses' => $courses,
        ]);
    }

    /**
     * Crea un módulo formativo y vincula sus cursos (solo Admin General).
     */
    public function store(Request $request): JsonResponse
    {
        $this->requireAdmin($request);

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255', Rule::unique('modules', 'name')->whereNull('deleted_at')],
            'description' => ['nullable', 'string', 'max:1000'],
            'duration_in_weeks' => ['required', 'integer', 'min:1', 'max:52'],
            'course_ids' => ['nullable', 'array'],
            'course_ids.*' => ['required', 'integer', 'distinct', Rule::exists('courses', 'id')->whereNull('deleted_at')],
        ], [
            'name.required' => 'El nombre del módulo formativo es obligatorio.',
            'name.unique' => 'Ya existe un módulo formativo registrado con ese nombre.',
            'duration_in_weeks.required' => 'La duración en semanas es obligatoria.',
            'duration_in_weeks.min' => 'La duración mínima es de 1 semana.',
        ]);

        $courseIds = array_values(array_map('intval', $validated['course_ids'] ?? []));
        $this->assertAssignableCourseIds($courseIds, null);

        /** @var Module $module */
        $module = DB::transaction(function () use ($validated, $courseIds): Module {
            $module = Module::query()->create([
                'name' => trim((string) $validated['name']),
                'description' => $this->normalizeNullableString($validated['description'] ?? null),
                'duration_in_weeks' => (int) $validated['duration_in_weeks'],
            ]);

            if ($courseIds !== []) {
                Course::query()->whereIn('id', $courseIds)->update(['module_id' => $module->id]);
            }

            return $module;
        });

        $loaded = $this->loadModuleDetail($module->id);

        return response()->json([
            'message' => "Módulo \"{$loaded->name}\" registrado exitosamente.",
            'data' => (new ModuleResource($loaded))->resolve($request),
        ], 201);
    }

    /**
     * Actualiza un módulo formativo y sincroniza sus cursos en transacción (solo Admin General).
     */
    public function update(Request $request, Module $module): JsonResponse
    {
        $this->requireAdmin($request);

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255', Rule::unique('modules', 'name')->whereNull('deleted_at')->ignore($module->id)],
            'description' => ['nullable', 'string', 'max:1000'],
            'duration_in_weeks' => ['required', 'integer', 'min:1', 'max:52'],
            'course_ids' => ['nullable', 'array'],
            'course_ids.*' => ['required', 'integer', 'distinct', Rule::exists('courses', 'id')->whereNull('deleted_at')],
        ], [
            'name.required' => 'El nombre del módulo formativo es obligatorio.',
            'name.unique' => 'Ya existe otro módulo formativo registrado con ese nombre.',
            'duration_in_weeks.required' => 'La duración en semanas es obligatoria.',
            'duration_in_weeks.min' => 'La duración mínima es de 1 semana.',
        ]);

        $hasCourseIds = array_key_exists('course_ids', $validated);
        $courseIds = $hasCourseIds ? array_values(array_map('intval', $validated['course_ids'] ?? [])) : [];

        if ($hasCourseIds) {
            $this->assertAssignableCourseIds($courseIds, $module->id);
        }

        DB::transaction(function () use ($module, $validated, $hasCourseIds, $courseIds): void {
            $module->update([
                'name' => trim((string) $validated['name']),
                'description' => $this->normalizeNullableString($validated['description'] ?? null),
                'duration_in_weeks' => (int) $validated['duration_in_weeks'],
            ]);

            if ($hasCourseIds) {
                Course::query()
                    ->where('module_id', $module->id)
                    ->whereNotIn('id', $courseIds)
                    ->update(['module_id' => null]);

                if ($courseIds !== []) {
                    Course::query()->whereIn('id', $courseIds)->update(['module_id' => $module->id]);
                }
            }
        });

        $loaded = $this->loadModuleDetail($module->id);

        return response()->json([
            'message' => "Módulo \"{$loaded->name}\" actualizado correctamente.",
            'data' => (new ModuleResource($loaded))->resolve($request),
        ]);
    }

    /**
     * Elimina un módulo siempre que no tenga cursos, carreras o matrículas asociadas (solo Admin General).
     */
    public function destroy(Request $request, Module $module): JsonResponse
    {
        $this->requireAdmin($request);

        if ($module->courses()->exists() || $module->careers()->exists() || $module->enrollments()->exists()) {
            throw ValidationException::withMessages([
                'module' => 'No se puede eliminar el módulo formativo porque tiene cursos, carreras o matrículas asociadas.',
            ]);
        }

        $module->delete();

        return response()->json([
            'message' => 'Módulo formativo eliminado correctamente.',
        ]);
    }

    /**
     * @param  list<int>  $courseIds
     */
    private function assertAssignableCourseIds(array $courseIds, ?int $currentModuleId): void
    {
        if ($courseIds === []) {
            return;
        }

        $hasWorkshops = Course::query()
            ->whereIn('id', $courseIds)
            ->where('is_workshop', true)
            ->exists();

        if ($hasWorkshops) {
            throw ValidationException::withMessages([
                'course_ids' => 'No es posible asignar talleres libres dentro de un módulo formativo.',
            ]);
        }

        $assignedToOtherQuery = Course::query()
            ->whereIn('id', $courseIds)
            ->whereNotNull('module_id');

        if ($currentModuleId !== null) {
            $assignedToOtherQuery->where('module_id', '!=', $currentModuleId);
        }

        if ($assignedToOtherQuery->exists()) {
            throw ValidationException::withMessages([
                'course_ids' => 'Uno o más cursos seleccionados ya pertenecen a otro módulo formativo y no pueden pertenecer a dos módulos a la vez.',
            ]);
        }
    }

    private function loadModuleDetail(int $moduleId): Module
    {
        return Module::query()
            ->select(['id', 'name', 'description', 'duration_in_weeks'])
            ->whereKey($moduleId)
            ->with([
                'careers' => fn ($q) => $q->select(['careers.id', 'careers.name'])->orderBy('careers.id'),
                'courses' => fn ($q) => $q->select(['id', 'module_id', 'name', 'description', 'duration_in_weeks', 'is_workshop'])->orderBy('id'),
            ])
            ->withCount(['courses', 'careers'])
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
        abort_if(! $staff->isAdmin(), 403, 'Acceso denegado. Solo la Dirección General puede gestionar módulos formativos.');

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
