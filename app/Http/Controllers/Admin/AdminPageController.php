<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Branch;
use App\Models\Staff;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class AdminPageController extends Controller
{
    /**
     * Panel Resumen & KPIs (/admin).
     * Los datos se consumen exclusivamente vía /api/admin/*.
     */
    public function dashboard(Request $request): Response
    {
        $this->requireStaff($request);

        return Inertia::render('Admin/Index');
    }

    /**
     * Vista de Sedes y Aulas (/admin/sedes).
     * Si el personal pertenece a una sede específica, redirige a /admin/sedes/{branch}.
     */
    public function branches(Request $request): Response|RedirectResponse
    {
        $staff = $this->requireStaff($request);

        if ($staff->branch_id !== null) {
            return redirect()->route('admin.sedes.show', ['branch' => $staff->branch_id]);
        }

        return Inertia::render('Admin/SedesAulas', [
            'branchId' => null,
            'initialEditing' => false,
        ]);
    }

    /**
     * Vista de detalle de una sede específica (/admin/sedes/{branch}).
     */
    public function branchDetail(Request $request, Branch $branch): Response
    {
        $staff = $this->requireStaff($request);

        abort_if(
            ! $staff->isAdmin() && $staff->branch_id !== $branch->id,
            403,
            'No tiene autorización para acceder a otra sede.'
        );

        return Inertia::render('Admin/SedesAulas', [
            'branchId' => $branch->id,
            'initialEditing' => $request->boolean('edit'),
        ]);
    }

    /**
     * Vista de Oferta Académica (/admin/oferta-academica).
     */
    public function academicOffer(Request $request): Response
    {
        $this->requireStaff($request);

        return Inertia::render('Admin/OfertaAcademica');
    }

    /**
     * Vista de Alumnos, Matrículas y Apertura de Cursos (/admin/matriculas y /admin/alumnos).
     */
    public function enrollments(Request $request): Response
    {
        $this->requireStaff($request);

        return Inertia::render('Admin/Matriculas', [
            'initialTab' => $request->query('tab') === 'aperturas' ? 'aperturas' : 'inscripciones',
        ]);
    }

    /**
     * Vista de Sesiones y Control de Asistencias (/admin/asistencias).
     */
    public function attendances(Request $request): Response
    {
        $this->requireStaff($request);

        return Inertia::render('Admin/Asistencias');
    }

    private function requireStaff(Request $request): Staff
    {
        $staff = $request->user()?->staff;
        abort_if($staff === null, 403, 'Acceso restringido únicamente a personal administrativo (Staff).');

        return $staff;
    }
}
