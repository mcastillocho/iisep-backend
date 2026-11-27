<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Branch;
use App\Models\Staff;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class AttendanceController extends Controller
{
    /**
     * Renderiza la página principal del módulo de Asistencias.
     */
    public function page(Request $request): Response
    {
        $staff = $request->user()?->staff;
        abort_if(! $staff instanceof Staff, 403, 'Acceso restringido al personal administrativo.');

        $branchQuery = Branch::query()
            ->select(['id', 'name', 'code'])
            ->where('is_active', true)
            ->orderBy('id');

        if (! $staff->isAdmin()) {
            if ($staff->branch_id === null) {
                $branchQuery->whereRaw('1 = 0');
            } else {
                $branchQuery->where('id', $staff->branch_id);
            }
        }

        $branches = $branchQuery->get()->map(fn (Branch $branch): array => [
            'id' => $branch->id,
            'name' => $branch->name,
            'code' => $branch->code,
        ])->values()->all();

        return Inertia::render('Admin/Asistencias', [
            'branches' => $branches,
        ]);
    }
}
