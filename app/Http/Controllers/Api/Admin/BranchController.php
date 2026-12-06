<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Admin;

use App\Enums\EnrollmentStatus;
use App\Enums\StudentCareerStatus;
use App\Http\Controllers\Controller;
use App\Http\Resources\Admin\BranchResource;
use App\Models\Branch;
use App\Models\Enrollment;
use App\Models\Staff;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\SoftDeletingScope;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class BranchController extends Controller
{
    /**
     * Lista sedes con conteo de aulas y aforo total en SQL (sin cargar horarios).
     */
    public function index(Request $request): JsonResponse
    {
        $staff = $this->requireStaff($request);

        $validated = $request->validate([
            'search' => ['nullable', 'string', 'max:120'],
            'include_inactive' => ['nullable', 'boolean'],
        ]);

        $includeInactive = (bool) ($validated['include_inactive'] ?? false);
        $search = isset($validated['search']) ? trim((string) $validated['search']) : '';

        if ($includeInactive && ! $staff->isAdmin()) {
            abort(403, 'Solo Dirección General puede consultar sedes dadas de baja.');
        }

        $query = Branch::query()
            ->select(['id', 'name', 'code', 'address', 'phone', 'is_active', 'deleted_at'])
            ->withCount('classrooms')
            ->withSum('classrooms', 'capacity');

        if (! $staff->isAdmin()) {
            if ($staff->branch_id === null) {
                return response()->json(['data' => []]);
            }
            $query->whereKey($staff->branch_id);
        }

        if ($includeInactive) {
            $query->withTrashed()->withCount([
                'classrooms as restorable_classrooms_count' => fn (Builder $q) => $q
                    ->withoutGlobalScope(SoftDeletingScope::class)
                    ->whereNotNull('deleted_at')
                    ->where('deleted_with_branch', true),
            ]);
        } else {
            $query->where('is_active', true);
        }

        if ($search !== '') {
            $like = '%'.mb_strtolower($search).'%';
            $query->where(function (Builder $q) use ($like): void {
                $q->whereRaw('LOWER(name) LIKE ?', [$like])
                    ->orWhereRaw('LOWER(COALESCE(code, \'\')) LIKE ?', [$like])
                    ->orWhereRaw('LOWER(COALESCE(address, \'\')) LIKE ?', [$like]);
            });
        }

        $branches = $query->orderBy('id')->get();

        return response()->json([
            'data' => BranchResource::collection($branches)->resolve($request),
        ]);
    }

    /**
     * Devuelve el detalle de una sede y sus aulas con conteo de horarios.
     */
    public function show(Request $request, Branch $branch): JsonResponse
    {
        $staff = $this->requireStaff($request);
        $this->authorizeBranchAccess($staff, $branch->id);

        $loaded = Branch::query()
            ->select(['id', 'name', 'code', 'address', 'phone', 'is_active', 'deleted_at'])
            ->whereKey($branch->id)
            ->with([
                'classrooms' => function ($q): void {
                    $q->select(['id', 'branch_id', 'name', 'capacity'])
                        ->withCount('courseSchedules')
                        ->orderBy('id');
                },
            ])
            ->withCount('classrooms')
            ->withSum('classrooms', 'capacity')
            ->firstOrFail();

        return response()->json([
            'data' => (new BranchResource($loaded))->resolve($request),
        ]);
    }

    /**
     * Registra una nueva sede física (exclusivo Admin General).
     */
    public function store(Request $request): JsonResponse
    {
        $this->requireAdmin($request);

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255', Rule::unique('branches', 'name')->whereNull('deleted_at')],
            'code' => ['nullable', 'string', 'max:50', Rule::unique('branches', 'code')->whereNull('deleted_at')],
            'address' => ['nullable', 'string', 'max:255'],
            'phone' => ['nullable', 'string', 'max:50'],
        ], [
            'name.required' => 'El nombre de la sede es obligatorio.',
            'name.unique' => 'Ya existe una sede registrada con ese nombre.',
            'code.unique' => 'El código de sede ingresado ya se encuentra en uso.',
        ]);

        $rawCode = $this->normalizeNullableString($validated['code'] ?? null);
        if ($rawCode === null) {
            $lettersOnly = preg_replace('/[^A-Za-z]/', '', (string) $validated['name']) ?? '';
            $baseCode = strtoupper(substr($lettersOnly, 0, 3));
            if ($baseCode === '') {
                $baseCode = 'SED';
            }

            $code = $baseCode;
            $suffix = 1;
            while (Branch::query()->where('code', $code)->exists()) {
                $code = $baseCode.'-'.$suffix;
                $suffix++;
            }
        } else {
            $code = strtoupper($rawCode);
        }

        $branch = Branch::query()->create([
            'name' => trim((string) $validated['name']),
            'code' => $code,
            'address' => $this->normalizeNullableString($validated['address'] ?? null),
            'phone' => $this->normalizeNullableString($validated['phone'] ?? null),
            'is_active' => true,
        ]);

        $branch->loadCount('classrooms')->loadSum('classrooms', 'capacity');

        return response()->json([
            'message' => "Sede \"{$branch->name}\" registrada exitosamente.",
            'data' => (new BranchResource($branch))->resolve($request),
        ], 201);
    }

    /**
     * Actualiza una sede (Admin: name, code, address, phone; Coordinador de sede: solo address, phone).
     */
    public function update(Request $request, Branch $branch): JsonResponse
    {
        $staff = $this->requireStaff($request);
        abort_if(
            ! $staff->isAdmin() && ! $staff->isCoordinador($branch->id),
            403,
            'Acceso denegado. No tienes autorización para modificar esta sede.'
        );

        $rules = [
            'address' => ['nullable', 'string', 'max:255'],
            'phone' => ['nullable', 'string', 'max:50'],
        ];

        if ($staff->isAdmin()) {
            $rules['name'] = ['required', 'string', 'max:255', Rule::unique('branches', 'name')->ignore($branch->id)->whereNull('deleted_at')];
            $rules['code'] = ['required', 'string', 'max:50', Rule::unique('branches', 'code')->ignore($branch->id)->whereNull('deleted_at')];
        }

        $validated = $request->validate($rules, [
            'name.required' => 'El nombre de la sede es obligatorio.',
            'name.unique' => 'Ya existe otra sede con ese nombre.',
            'code.required' => 'El código de sede es obligatorio.',
            'code.unique' => 'El código de sede ya está en uso.',
        ]);

        $updateData = [
            'address' => $this->normalizeNullableString($validated['address'] ?? null),
            'phone' => $this->normalizeNullableString($validated['phone'] ?? null),
        ];

        if ($staff->isAdmin()) {
            $updateData['name'] = trim((string) $validated['name']);
            $updateData['code'] = strtoupper(trim((string) $validated['code']));
        }

        $branch->update($updateData);
        $branch->loadCount('classrooms')->loadSum('classrooms', 'capacity');

        return response()->json([
            'message' => "Sede \"{$branch->name}\" actualizada exitosamente.",
            'data' => (new BranchResource($branch))->resolve($request),
        ]);
    }

    /**
     * Da de baja lógica una sede y sus aulas activas en cascada (solo Admin General).
     */
    public function destroy(Request $request, Branch $branch): JsonResponse
    {
        $this->requireAdmin($request);

        $hasOtherActiveBranches = Branch::query()
            ->where('is_active', true)
            ->whereKeyNot($branch->id)
            ->exists();

        if (! $hasOtherActiveBranches) {
            throw ValidationException::withMessages([
                'branch' => "No es posible dar de baja la sede \"{$branch->name}\" porque es la única sede activa del instituto.",
            ]);
        }

        if ($branch->staff()->exists()) {
            throw ValidationException::withMessages([
                'branch' => "No es posible dar de baja la sede \"{$branch->name}\" porque tiene personal administrativo asignado.",
            ]);
        }

        $hasActiveCareerStudents = $branch->studentCareers()
            ->whereIn('status', [
                StudentCareerStatus::ACTIVO->value,
                StudentCareerStatus::EN_RESERVA->value,
            ])
            ->exists();

        if ($hasActiveCareerStudents) {
            throw ValidationException::withMessages([
                'branch' => "No es posible dar de baja la sede \"{$branch->name}\" porque tiene alumnos vigentes o en reserva asignados a esta sede.",
            ]);
        }

        $todayInPeru = Carbon::now('America/Lima')->toDateString();

        $hasActiveScheduledCourses = $branch->scheduledCourses()
            ->whereDate('end_date', '>=', $todayInPeru)
            ->exists();

        if ($hasActiveScheduledCourses) {
            throw ValidationException::withMessages([
                'branch' => "No es posible dar de baja la sede \"{$branch->name}\" porque tiene cursos vigentes o programados.",
            ]);
        }

        $hasActiveEnrollments = Enrollment::query()
            ->whereIn('status', [
                EnrollmentStatus::ACTIVO->value,
                EnrollmentStatus::PREINSCRITO->value,
            ])
            ->whereHas('scheduledCourse', fn (Builder $q) => $q->withTrashed()->where('branch_id', $branch->id))
            ->exists();

        if ($hasActiveEnrollments) {
            throw ValidationException::withMessages([
                'branch' => "No es posible dar de baja la sede \"{$branch->name}\" porque tiene matrículas en curso o preinscripciones pendientes.",
            ]);
        }

        $branchName = $branch->name;
        $now = Carbon::now();

        DB::transaction(function () use ($branch, $now): void {
            $branch->classrooms()->update([
                'deleted_with_branch' => true,
                'deleted_at' => $now,
                'updated_at' => $now,
            ]);

            $branch->update(['is_active' => false]);
            $branch->delete();
        });

        return response()->json([
            'message' => "Sede \"{$branchName}\" dada de baja exitosamente.",
        ]);
    }

    /**
     * Reactiva una sede dada de baja y restaura únicamente las aulas eliminadas junto con ella.
     */
    public function restore(Request $request, Branch $branch): JsonResponse
    {
        $this->requireAdmin($request);

        if (! $branch->trashed() && $branch->is_active) {
            throw ValidationException::withMessages([
                'branch' => "La sede \"{$branch->name}\" ya se encuentra activa.",
            ]);
        }

        if (Branch::query()->where('name', $branch->name)->whereKeyNot($branch->id)->exists()) {
            throw ValidationException::withMessages([
                'branch' => "No es posible reactivar la sede \"{$branch->name}\" porque ya existe otra sede activa con el mismo nombre.",
            ]);
        }

        if ($branch->code !== null && Branch::query()->where('code', $branch->code)->whereKeyNot($branch->id)->exists()) {
            throw ValidationException::withMessages([
                'branch' => "No es posible reactivar la sede \"{$branch->name}\" porque el código \"{$branch->code}\" ya está en uso por otra sede activa.",
            ]);
        }

        $now = Carbon::now();

        DB::transaction(function () use ($branch, $now): void {
            if ($branch->trashed()) {
                $branch->restore();
            }

            $branch->update(['is_active' => true]);

            $branch->classrooms()
                ->onlyTrashed()
                ->where('deleted_with_branch', true)
                ->update([
                    'deleted_at' => null,
                    'deleted_with_branch' => false,
                    'updated_at' => $now,
                ]);
        });

        $branch->loadCount('classrooms')->loadSum('classrooms', 'capacity');

        return response()->json([
            'message' => "Sede \"{$branch->name}\" reactivada exitosamente.",
            'data' => (new BranchResource($branch))->resolve($request),
        ]);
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
        abort_if(! $staff->isAdmin(), 403, 'Acceso denegado. Solo el Administrador General cuenta con permisos para esta acción.');

        return $staff;
    }

    private function authorizeBranchAccess(Staff $staff, int $branchId): void
    {
        abort_if(
            ! $staff->isAdmin() && $staff->branch_id !== $branchId,
            403,
            'Acceso denegado. No tienes autorización para consultar esta sede.'
        );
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
