<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Admin;

use App\Enums\StaffPosition;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\Admin\Staff\StoreStaffRequest;
use App\Http\Requests\Api\Admin\Staff\UpdateStaffRequest;
use App\Http\Resources\Admin\StaffResource;
use App\Models\Staff;
use App\Services\StaffService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class StaffController extends Controller
{
    public function __construct(
        private readonly StaffService $staffService,
    ) {}

    /**
     * Lista el personal administrativo (exclusivo Admin General) con filtros y paginación opcional.
     */
    public function index(Request $request): JsonResponse
    {
        $this->requireAdmin($request);

        $validated = $request->validate([
            'branch_id' => ['nullable', 'integer', Rule::exists('branches', 'id')->whereNull('deleted_at')],
            'position' => ['nullable', Rule::enum(StaffPosition::class)],
            'search' => ['nullable', 'string', 'max:120'],
            'include_inactive' => ['nullable', 'boolean'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $includeInactive = (bool) ($validated['include_inactive'] ?? false);
        $search = isset($validated['search']) ? trim((string) $validated['search']) : '';

        $query = Staff::query()
            ->select(['id', 'user_id', 'branch_id', 'position', 'deleted_at'])
            ->with([
                'user' => function ($q): void {
                    $q->withTrashed()->select([
                        'id',
                        'first_name',
                        'paternal_surname',
                        'maternal_surname',
                        'document_type',
                        'document',
                        'birth_date',
                        'email',
                        'phone',
                        'username',
                    ]);
                },
                'branch' => function ($q): void {
                    $q->withTrashed()->select(['id', 'name']);
                },
            ]);

        if ($includeInactive) {
            $query->withTrashed();
        }

        if (isset($validated['branch_id'])) {
            $query->where('branch_id', (int) $validated['branch_id']);
        }

        if (isset($validated['position'])) {
            $query->where('position', (string) $validated['position']);
        }

        if ($search !== '') {
            $like = '%'.mb_strtolower($search).'%';
            $query->whereHas('user', function (Builder $userQuery) use ($like): void {
                $userQuery->whereRaw('LOWER(first_name) LIKE ?', [$like])
                    ->orWhereRaw('LOWER(paternal_surname) LIKE ?', [$like])
                    ->orWhereRaw('LOWER(COALESCE(maternal_surname, \'\')) LIKE ?', [$like])
                    ->orWhereRaw('LOWER(document) LIKE ?', [$like])
                    ->orWhereRaw('LOWER(COALESCE(email, \'\')) LIKE ?', [$like])
                    ->orWhereRaw('LOWER(username) LIKE ?', [$like]);
            });
        }

        $query->orderBy('id');

        if (isset($validated['per_page'])) {
            $paginator = $query->paginate((int) $validated['per_page']);

            return response()->json([
                'data' => StaffResource::collection($paginator->items())->resolve($request),
                'meta' => [
                    'current_page' => $paginator->currentPage(),
                    'last_page' => $paginator->lastPage(),
                    'per_page' => $paginator->perPage(),
                    'total' => $paginator->total(),
                ],
            ]);
        }

        return response()->json([
            'data' => StaffResource::collection($query->get())->resolve($request),
        ]);
    }

    /**
     * Devuelve el detalle de un miembro del staff junto a sus roles paralelos activos.
     */
    public function show(Request $request, Staff $staff): JsonResponse
    {
        $this->requireAdmin($request);

        $loaded = Staff::query()
            ->select(['id', 'user_id', 'branch_id', 'position', 'deleted_at'])
            ->whereKey($staff->id)
            ->with([
                'user:id,first_name,paternal_surname,maternal_surname,document_type,document,birth_date,email,phone,username',
                'user.teacher:id,user_id',
                'user.student:id,user_id',
                'branch:id,name',
            ])
            ->firstOrFail();

        return response()->json([
            'data' => (new StaffResource($loaded))->resolve($request),
        ]);
    }

    /**
     * Registra un miembro de personal administrativo o vincula rol staff a un User existente.
     */
    public function store(StoreStaffRequest $request): JsonResponse
    {
        $result = $this->staffService->createOrLinkStaff(
            $request->validated(),
            $request->resolvedDocumentType(),
        );

        $linked = $result['linked_existing_user'];

        return response()->json([
            'message' => $linked
                ? 'Perfil administrativo vinculado al usuario existente correctamente.'
                : 'Personal administrativo registrado correctamente.',
            'linked_existing_user' => $linked,
            'data' => (new StaffResource($result['staff']))->resolve($request),
        ], 201);
    }

    /**
     * Actualiza cargo, sede, datos personales o credenciales de un miembro del staff.
     */
    public function update(UpdateStaffRequest $request, Staff $staff): JsonResponse
    {
        $actorStaff = $this->requireAdmin($request);
        $updated = $this->staffService->updateStaff(
            $actorStaff,
            $staff,
            $request->validated(),
            $request->resolvedDocumentType(),
        );

        return response()->json([
            'message' => 'Personal administrativo actualizado correctamente.',
            'data' => (new StaffResource($updated))->resolve($request),
        ]);
    }

    /**
     * Da de baja lógica únicamente el perfil Staff (preservando User y otros roles).
     */
    public function destroy(Request $request, Staff $staff): JsonResponse
    {
        $actorStaff = $this->requireAdmin($request);

        $this->staffService->deactivateStaff($actorStaff, $staff);

        return response()->json([
            'message' => 'Personal administrativo dado de baja correctamente.',
        ]);
    }

    /**
     * Reactiva un perfil staff dado de baja (permite reasignar branch_id si su sede previa ya no está activa).
     */
    public function restore(Request $request, Staff $staff): JsonResponse
    {
        $this->requireAdmin($request);

        $validated = $request->validate([
            'branch_id' => ['nullable', 'integer', Rule::exists('branches', 'id')->whereNull('deleted_at')->where('is_active', true)],
        ]);

        $branchIdInput = isset($validated['branch_id']) ? (int) $validated['branch_id'] : null;
        $restored = $this->staffService->restoreStaff($staff, $branchIdInput);

        return response()->json([
            'message' => 'Personal administrativo reactivado correctamente.',
            'data' => (new StaffResource($restored))->resolve($request),
        ]);
    }

    private function requireAdmin(Request $request): Staff
    {
        $staff = $request->user()?->staff;
        abort_if(
            ! $staff instanceof Staff || ! $staff->isAdmin(),
            403,
            'Acceso restringido exclusivamente a Dirección General.'
        );

        return $staff;
    }
}
