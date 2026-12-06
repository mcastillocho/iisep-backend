<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Admin;

use App\Enums\EnrollmentStatus;
use App\Http\Controllers\Controller;
use App\Http\Resources\Admin\CourseResource;
use App\Models\Course;
use App\Models\Enrollment;
use App\Models\Staff;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class WorkshopController extends Controller
{
    /**
     * Lista cursos modulares y talleres libres con filtros y paginación opcional.
     */
    public function index(Request $request): JsonResponse
    {
        $this->requireStaff($request);

        $validated = $request->validate([
            'is_workshop' => ['nullable', 'boolean'],
            'module_id' => ['nullable', 'integer', Rule::exists('modules', 'id')->whereNull('deleted_at')],
            'unassigned' => ['nullable', 'boolean'],
            'search' => ['nullable', 'string', 'max:120'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $query = Course::query()
            ->select(['id', 'module_id', 'name', 'description', 'duration_in_weeks', 'is_workshop'])
            ->with(['module:id,name'])
            ->withCount('scheduledCourses');

        if (array_key_exists('is_workshop', $validated) && $validated['is_workshop'] !== null) {
            $query->where('is_workshop', (bool) $validated['is_workshop']);
        }

        if (isset($validated['module_id'])) {
            $query->where('module_id', (int) $validated['module_id']);
        } elseif ((bool) ($validated['unassigned'] ?? false)) {
            $query->whereNull('module_id');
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
                'data' => CourseResource::collection($paginator->items())->resolve($request),
                'meta' => [
                    'current_page' => $paginator->currentPage(),
                    'last_page' => $paginator->lastPage(),
                    'per_page' => $paginator->perPage(),
                    'total' => $paginator->total(),
                ],
            ]);
        }

        return response()->json([
            'data' => CourseResource::collection($query->get())->resolve($request),
        ]);
    }

    /**
     * Devuelve el detalle de un curso o taller.
     */
    public function show(Request $request, Course $course): JsonResponse
    {
        $this->requireStaff($request);

        $loaded = Course::query()
            ->select(['id', 'module_id', 'name', 'description', 'duration_in_weeks', 'is_workshop'])
            ->whereKey($course->id)
            ->with(['module:id,name'])
            ->withCount('scheduledCourses')
            ->firstOrFail();

        return response()->json([
            'data' => (new CourseResource($loaded))->resolve($request),
        ]);
    }

    /**
     * Registra un curso modular o taller libre (solo Admin General).
     */
    public function store(Request $request): JsonResponse
    {
        $this->requireAdmin($request);

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255', Rule::unique('courses', 'name')->whereNull('deleted_at')],
            'description' => ['nullable', 'string', 'max:1000'],
            'duration_in_weeks' => ['required', 'integer', 'min:1', 'max:52'],
            'module_id' => ['nullable', 'integer', Rule::exists('modules', 'id')->whereNull('deleted_at')],
            'is_workshop' => ['nullable', 'boolean'],
        ], [
            'name.required' => 'El nombre del curso o taller es obligatorio.',
            'name.unique' => 'Ya existe un curso o taller registrado con ese nombre.',
            'duration_in_weeks.required' => 'La duración en semanas es obligatoria.',
            'duration_in_weeks.min' => 'La duración mínima es de 1 semana.',
        ]);

        $requestedModuleId = isset($validated['module_id']) ? (int) $validated['module_id'] : null;
        $isWorkshop = $request->has('is_workshop')
            ? (bool) $validated['is_workshop']
            : ($requestedModuleId === null);

        $moduleId = $isWorkshop ? null : $requestedModuleId;

        $course = Course::query()->create([
            'name' => trim((string) $validated['name']),
            'description' => $this->normalizeNullableString($validated['description'] ?? null),
            'duration_in_weeks' => (int) $validated['duration_in_weeks'],
            'is_workshop' => $isWorkshop,
            'module_id' => $moduleId,
        ]);

        $course->load(['module:id,name'])->loadCount('scheduledCourses');

        $label = $isWorkshop ? 'Taller' : 'Curso';

        return response()->json([
            'message' => "{$label} \"{$course->name}\" registrado exitosamente.",
            'data' => (new CourseResource($course))->resolve($request),
        ], 201);
    }

    /**
     * Actualiza un curso/taller permitiendo cambio directo de módulo o paso a taller,
     * bloqueando cambios estructurales si hay aperturas vigentes o matrículas en curso.
     */
    public function update(Request $request, Course $course): JsonResponse
    {
        $this->requireAdmin($request);

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255', Rule::unique('courses', 'name')->whereNull('deleted_at')->ignore($course->id)],
            'description' => ['nullable', 'string', 'max:1000'],
            'duration_in_weeks' => ['required', 'integer', 'min:1', 'max:52'],
            'module_id' => ['nullable', 'integer', Rule::exists('modules', 'id')->whereNull('deleted_at')],
            'is_workshop' => ['nullable', 'boolean'],
        ], [
            'name.required' => 'El nombre del curso o taller es obligatorio.',
            'name.unique' => 'Ya existe otro curso o taller registrado con ese nombre.',
            'duration_in_weeks.required' => 'La duración en semanas es obligatoria.',
            'duration_in_weeks.min' => 'La duración mínima es de 1 semana.',
        ]);

        $finalIsWorkshop = $request->has('is_workshop')
            ? (bool) $validated['is_workshop']
            : (bool) $course->is_workshop;

        $finalModuleId = $finalIsWorkshop
            ? null
            : ($request->has('module_id')
                ? (isset($validated['module_id']) ? (int) $validated['module_id'] : null)
                : $course->module_id);

        $structureChanged = ($finalModuleId !== $course->module_id) || ($finalIsWorkshop !== (bool) $course->is_workshop);

        if ($structureChanged && $this->hasActiveAcademicActivity($course)) {
            throw ValidationException::withMessages([
                'module_id' => "No es posible cambiar el módulo o el tipo de \"{$course->name}\" porque tiene cursos aperturados vigentes o matrículas en curso.",
            ]);
        }

        $course->update([
            'name' => trim((string) $validated['name']),
            'description' => $this->normalizeNullableString($validated['description'] ?? null),
            'duration_in_weeks' => (int) $validated['duration_in_weeks'],
            'module_id' => $finalModuleId,
            'is_workshop' => $finalIsWorkshop,
        ]);

        $course->load(['module:id,name'])->loadCount('scheduledCourses');

        $label = $finalIsWorkshop ? 'Taller' : 'Curso';

        return response()->json([
            'message' => "{$label} \"{$course->name}\" actualizado exitosamente.",
            'data' => (new CourseResource($course))->resolve($request),
        ]);
    }

    /**
     * Elimina lógicamente un curso/taller si no tiene aperturas programadas (solo Admin General).
     */
    public function destroy(Request $request, Course $course): JsonResponse
    {
        $this->requireAdmin($request);

        if ($course->scheduledCourses()->exists()) {
            $label = $course->is_workshop ? 'taller' : 'curso';

            throw ValidationException::withMessages([
                'workshop' => "No es posible eliminar el {$label} \"{$course->name}\" porque tiene aperturas o clases programadas.",
            ]);
        }

        $label = $course->is_workshop ? 'Taller' : 'Curso';
        $courseName = $course->name;
        $course->delete();

        return response()->json([
            'message' => "{$label} \"{$courseName}\" eliminado exitosamente.",
        ]);
    }

    private function hasActiveAcademicActivity(Course $course): bool
    {
        $todayInPeru = Carbon::now('America/Lima')->toDateString();

        $hasActiveScheduledCourses = $course->scheduledCourses()
            ->whereDate('end_date', '>=', $todayInPeru)
            ->exists();

        if ($hasActiveScheduledCourses) {
            return true;
        }

        return Enrollment::query()
            ->whereIn('status', [
                EnrollmentStatus::ACTIVO->value,
                EnrollmentStatus::PREINSCRITO->value,
            ])
            ->whereHas('scheduledCourse', fn (Builder $q) => $q->withTrashed()->where('course_id', $course->id))
            ->exists();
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
        abort_if(! $staff->isAdmin(), 403, 'Acceso denegado. Solo la Dirección General puede gestionar cursos o talleres.');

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
