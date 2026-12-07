<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\Admin\Teacher\StoreTeacherRequest;
use App\Http\Requests\Api\Admin\Teacher\UpdateTeacherRequest;
use App\Http\Resources\Admin\TeacherResource;
use App\Models\Staff;
use App\Models\Teacher;
use App\Services\TeacherService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

class TeacherController extends Controller
{
    public function __construct(
        private readonly TeacherService $teacherService,
    ) {}

    /**
     * Lista los docentes registrados con select/with estricto, filtros y paginación opcional.
     */
    public function index(Request $request): JsonResponse
    {
        $staff = $this->requireStaff($request);
        $todayInPeru = Carbon::now('America/Lima')->toDateString();

        $validated = $request->validate([
            'search' => ['nullable', 'string', 'max:120'],
            'include_inactive' => ['nullable', 'boolean'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $search = isset($validated['search']) ? trim((string) $validated['search']) : '';
        $includeInactive = (bool) ($validated['include_inactive'] ?? false);

        if ($includeInactive && ! $staff->isAdmin()) {
            abort(403, 'Solo Dirección General puede consultar docentes dados de baja.');
        }

        $query = Teacher::query()
            ->select(['id', 'user_id', 'specialty', 'deleted_at'])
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
            ])
            ->withCount([
                'scheduledCourses' => fn (Builder $q) => $q->whereDate('end_date', '>=', $todayInPeru),
            ]);

        if ($includeInactive) {
            $query->withTrashed();
        }

        if ($search !== '') {
            $like = '%'.mb_strtolower($search).'%';
            $query->where(function (Builder $q) use ($like): void {
                $q->whereRaw('LOWER(COALESCE(specialty, \'\')) LIKE ?', [$like])
                    ->orWhereHas('user', function (Builder $userQuery) use ($like): void {
                        $userQuery->whereRaw('LOWER(first_name) LIKE ?', [$like])
                            ->orWhereRaw('LOWER(paternal_surname) LIKE ?', [$like])
                            ->orWhereRaw('LOWER(COALESCE(maternal_surname, \'\')) LIKE ?', [$like])
                            ->orWhereRaw('LOWER(document) LIKE ?', [$like])
                            ->orWhereRaw('LOWER(COALESCE(email, \'\')) LIKE ?', [$like]);
                    });
            });
        }

        $query->orderBy('id');

        if (isset($validated['per_page'])) {
            $paginator = $query->paginate((int) $validated['per_page']);

            return response()->json([
                'data' => TeacherResource::collection($paginator->items())->resolve($request),
                'meta' => [
                    'current_page' => $paginator->currentPage(),
                    'last_page' => $paginator->lastPage(),
                    'per_page' => $paginator->perPage(),
                    'total' => $paginator->total(),
                ],
            ]);
        }

        return response()->json([
            'data' => TeacherResource::collection($query->get())->resolve($request),
        ]);
    }

    /**
     * Devuelve el detalle de un docente y sus cursos asignados.
     */
    public function show(Request $request, Teacher $teacher): JsonResponse
    {
        $this->requireStaff($request);
        $todayInPeru = Carbon::now('America/Lima')->toDateString();

        $loaded = Teacher::query()
            ->select(['id', 'user_id', 'specialty', 'deleted_at'])
            ->whereKey($teacher->id)
            ->with([
                'user:id,first_name,paternal_surname,maternal_surname,document_type,document,birth_date,email,phone,username',
                'scheduledCourses' => function ($q): void {
                    $q->select(['id', 'branch_id', 'course_id', 'teacher_id', 'start_date', 'end_date'])
                        ->whereHas('course')
                        ->whereHas('branch', fn (Builder $b) => $b->where('is_active', true))
                        ->orderByDesc('start_date')
                        ->orderByDesc('id');
                },
                'scheduledCourses.branch:id,name',
                'scheduledCourses.course:id,name',
                'scheduledCourses.schedules' => function ($q): void {
                    $q->select(['id', 'scheduled_course_id', 'classroom_id', 'day_of_week', 'start_time', 'end_time'])
                        ->orderBy('day_of_week')
                        ->orderBy('start_time');
                },
                'scheduledCourses.schedules.classroom:id,name',
            ])
            ->withCount([
                'scheduledCourses' => fn (Builder $q) => $q->whereDate('end_date', '>=', $todayInPeru),
            ])
            ->firstOrFail();

        return response()->json([
            'data' => (new TeacherResource($loaded))->resolve($request),
        ]);
    }

    /**
     * Registra un docente nuevo (User + Teacher) o vincula el rol docente a un User existente.
     */
    public function store(StoreTeacherRequest $request): JsonResponse
    {
        $todayInPeru = Carbon::now('America/Lima')->toDateString();
        $result = $this->teacherService->createOrLinkTeacher(
            $request->validated(),
            $request->resolvedDocumentType(),
            $todayInPeru,
        );

        $linked = $result['linked_existing_user'];

        return response()->json([
            'message' => $linked
                ? 'Perfil docente vinculado al usuario existente correctamente.'
                : 'Docente registrado correctamente.',
            'linked_existing_user' => $linked,
            'data' => (new TeacherResource($result['teacher']))->resolve($request),
        ], 201);
    }

    /**
     * Actualiza los datos personales, contacto y especialidad de un docente.
     */
    public function update(UpdateTeacherRequest $request, Teacher $teacher): JsonResponse
    {
        $todayInPeru = Carbon::now('America/Lima')->toDateString();
        $updated = $this->teacherService->updateTeacher(
            $teacher,
            $request->validated(),
            $request->resolvedDocumentType(),
            $todayInPeru,
        );

        return response()->json([
            'message' => 'Docente actualizado correctamente.',
            'data' => (new TeacherResource($updated))->resolve($request),
        ]);
    }

    /**
     * Da de baja lógica un perfil docente (solo Admin General).
     */
    public function destroy(Request $request, Teacher $teacher): JsonResponse
    {
        $this->requireAdmin($request);
        $todayInPeru = Carbon::now('America/Lima')->toDateString();

        $this->teacherService->deactivateTeacher($teacher, $todayInPeru);

        return response()->json([
            'message' => 'Docente dado de baja correctamente.',
        ]);
    }

    /**
     * Reactiva un perfil docente previamente dado de baja (solo Admin General).
     */
    public function restore(Request $request, Teacher $teacher): JsonResponse
    {
        $this->requireAdmin($request);
        $todayInPeru = Carbon::now('America/Lima')->toDateString();

        $restored = $this->teacherService->restoreTeacher($teacher, $todayInPeru);

        return response()->json([
            'message' => 'Docente reactivado correctamente.',
            'data' => (new TeacherResource($restored))->resolve($request),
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
        abort_if(
            ! $staff->isAdmin(),
            403,
            'Solo Dirección General puede dar de baja o reactivar docentes.'
        );

        return $staff;
    }
}
