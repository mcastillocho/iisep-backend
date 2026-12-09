<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Enums\EnrollmentStatus;
use App\Http\Controllers\Controller;
use App\Http\Resources\Portal\AvailableCourseResource;
use App\Models\ScheduledCourse;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;

class AvailableCourseController extends Controller
{
    /**
     * Lista los cursos aperturados vigentes o próximos disponibles para preinscripción (cualquier usuario autenticado).
     */
    public function __invoke(Request $request): JsonResponse
    {
        $todayInPeru = Carbon::now('America/Lima')->toDateString();

        $validated = $request->validate([
            'branch_id' => ['nullable', 'integer', Rule::exists('branches', 'id')->whereNull('deleted_at')->where('is_active', true)],
            'course_id' => ['nullable', 'integer', Rule::exists('courses', 'id')->whereNull('deleted_at')],
            'module_id' => ['nullable', 'integer', Rule::exists('modules', 'id')->whereNull('deleted_at')],
            'is_workshop' => ['nullable', 'boolean'],
            'only_with_seats' => ['nullable', 'boolean'],
            'search' => ['nullable', 'string', 'max:120'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $query = ScheduledCourse::query()
            ->select(['id', 'branch_id', 'course_id', 'teacher_id', 'start_date', 'end_date'])
            ->whereDate('end_date', '>=', $todayInPeru)
            ->whereHas('branch', fn (Builder $b) => $b->where('is_active', true))
            ->whereHas('course')
            ->with([
                'branch:id,name',
                'course:id,module_id,name,is_workshop',
                'course.module:id,name',
                'teacher:id,user_id',
                'teacher.user:id,first_name,paternal_surname,maternal_surname',
                'schedules' => fn ($q) => $q->select(['id', 'scheduled_course_id', 'classroom_id', 'day_of_week', 'start_time', 'end_time'])
                    ->orderBy('day_of_week')
                    ->orderBy('start_time'),
                'schedules.classroom:id,name,capacity',
            ])
            ->withCount([
                'enrollments' => fn (Builder $q) => $q->whereIn('status', [
                    EnrollmentStatus::ACTIVO->value,
                    EnrollmentStatus::PREINSCRITO->value,
                ]),
            ]);

        if (isset($validated['branch_id'])) {
            $query->where('branch_id', (int) $validated['branch_id']);
        }

        if (isset($validated['course_id'])) {
            $query->where('course_id', (int) $validated['course_id']);
        }

        if (isset($validated['module_id'])) {
            $moduleId = (int) $validated['module_id'];
            $query->whereHas('course', fn (Builder $c) => $c->where('module_id', $moduleId));
        }

        if (array_key_exists('is_workshop', $validated) && $validated['is_workshop'] !== null) {
            $isWorkshop = (bool) $validated['is_workshop'];
            $query->whereHas('course', fn (Builder $c) => $c->where('is_workshop', $isWorkshop));
        }

        $search = isset($validated['search']) ? trim((string) $validated['search']) : '';
        if ($search !== '') {
            $like = '%'.mb_strtolower($search).'%';
            $query->where(function (Builder $q) use ($like): void {
                $q->whereHas('course', function (Builder $courseQuery) use ($like): void {
                    $courseQuery->whereRaw('LOWER(name) LIKE ?', [$like])
                        ->orWhereHas('module', fn (Builder $mod) => $mod->whereRaw('LOWER(name) LIKE ?', [$like]));
                })
                    ->orWhereHas('branch', fn (Builder $branch) => $branch->whereRaw('LOWER(name) LIKE ?', [$like]))
                    ->orWhereHas('teacher.user', function (Builder $u) use ($like): void {
                        $u->whereRaw('LOWER(first_name) LIKE ?', [$like])
                            ->orWhereRaw('LOWER(paternal_surname) LIKE ?', [$like]);
                    });
            });
        }

        $query->orderBy('start_date')->orderBy('id');

        $onlyWithSeats = (bool) ($validated['only_with_seats'] ?? false);

        if (! $onlyWithSeats && isset($validated['per_page'])) {
            $paginator = $query->paginate((int) $validated['per_page']);
            $items = array_values(array_map(
                static fn (ScheduledCourse $sc): array => (new AvailableCourseResource($sc, $todayInPeru))->toArray($request),
                $paginator->items()
            ));

            return response()->json([
                'data' => $items,
                'meta' => [
                    'current_page' => $paginator->currentPage(),
                    'last_page' => $paginator->lastPage(),
                    'per_page' => $paginator->perPage(),
                    'total' => $paginator->total(),
                ],
            ]);
        }

        $mapped = array_values(
            $query->get()
                ->map(static fn (ScheduledCourse $sc): array => (new AvailableCourseResource($sc, $todayInPeru))->toArray($request))
                ->all()
        );

        if ($onlyWithSeats) {
            $mapped = array_values(array_filter(
                $mapped,
                static fn (array $item): bool => ! (bool) $item['is_full']
            ));
        }

        if (isset($validated['per_page'])) {
            $perPage = (int) $validated['per_page'];
            $page = max(1, (int) $request->integer('page', 1));
            $total = count($mapped);
            $slice = array_slice($mapped, ($page - 1) * $perPage, $perPage);

            return response()->json([
                'data' => $slice,
                'meta' => [
                    'current_page' => $page,
                    'last_page' => max(1, (int) ceil($total / $perPage)),
                    'per_page' => $perPage,
                    'total' => $total,
                ],
            ]);
        }

        return response()->json([
            'data' => $mapped,
        ]);
    }
}
