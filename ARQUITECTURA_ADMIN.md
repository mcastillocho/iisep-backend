# Arquitectura del Panel Administrativo — CETPRO IISEP

Este documento resume la arquitectura actual del panel administrativo tras la separación completa entre **shells de vista (Inertia/Vue)** y la **API REST JSON (`/api/*`)**.

---

## 1. Separación de Responsabilidades

- **`routes/web.php` + `AdminPageController`:** únicamente autentica (`auth + staff`), valida el alcance de sede en `/admin/sedes/{branch}` y renderiza el shell Inertia correspondiente sin consultar catálogos de base de datos.
- **`routes/api.php` + `App\Http\Controllers\Api\*`:** concentra el 100% de las lecturas, escrituras, validaciones, transacciones, control de roles y respuestas JSON (`ForceJsonResponse` + `JsonResource`).
- **`resources/js/lib/api.ts`:** cliente HTTP tipado (`api.get/post/put/patch/delete`) con envío automático de `Accept: application/json` y `X-XSRF-TOKEN`, manejo uniforme de errores (`ApiError`, `getApiErrorMessage`) y composable reactivo `useApiForm`.

---

## 2. Estructura de Directorios

```text
app/
├── Enums/
│   ├── AttendanceStatus.php
│   ├── DayOfWeek.php
│   ├── DocumentType.php
│   ├── EnrollmentStatus.php
│   ├── StaffPosition.php                  # admin (4), coord (3), secre (2), recep (1)
│   └── StudentCareerStatus.php
├── Http/
│   ├── Controllers/
│   │   ├── Admin/
│   │   │   └── AdminPageController.php    # Shells Inertia (/admin, /admin/sedes, /admin/oferta-academica, /admin/matriculas, /admin/asistencias)
│   │   ├── Api/
│   │   │   ├── ProfileController.php      # /api/perfil y /api/perfil/password
│   │   │   ├── SummaryKpiController.php   # /api/admin/kpi
│   │   │   └── Admin/                     # 12 controladores REST CRUD completos
│   │   └── Auth/
│   │       └── AuthenticatedSessionController.php
│   ├── Middleware/
│   │   ├── ForceJsonResponse.php          # Garantiza respuestas JSON en /api/*
│   │   └── HandleInertiaRequests.php
│   └── Resources/
│       ├── ProfileResource.php
│       └── Admin/                         # 14 JsonResources tipados

resources/js/
├── lib/
│   ├── api.ts                             # Cliente HTTP REST + useApiForm
│   └── adminMappers.ts                    # Fetch y adaptación de datasets para Matrículas/Aperturas
├── components/Admin/
│   ├── Sidebar/
│   │   ├── Sidebar.vue                    # Navegación lateral fija por frecuencia operativa
│   │   └── OfertaAcademicaMenu.vue        # Submenú Carreras / Módulos / Talleres
│   └── Pages/
│       ├── AsistenciasView.vue            # Conectado a /api/admin/asistencias/*
│       ├── AperturasView.vue              # Conectado a /api/admin/cursos-aperturados/* y /matriculas/*
│       ├── MatriculasView.vue             # Conectado a /api/admin/alumnos/* y /matriculas/*
│       ├── OfertaAcademicaView.vue        # Conectado a /api/admin/carreras/*, /modulos/*, /talleres/*
│       └── SedesAulasView.vue             # Conectado a /api/admin/sedes/* y /aulas/*
└── pages/Admin/
    ├── Index.vue                          # /admin — Panel Resumen & KPIs (/api/admin/kpi)
    ├── Asistencias.vue                    # /admin/asistencias
    ├── Matriculas.vue                     # /admin/matriculas (?tab=aperturas) y /admin/alumnos
    ├── OfertaAcademica.vue                # /admin/oferta-academica
    └── SedesAulas.vue                     # /admin/sedes y /admin/sedes/{branch}

tests/Feature/
├── Admin/                                 # 13 suites Pest para /api/admin/*
├── Api/
│   └── ProfileTest.php                    # Suite Pest para /api/perfil/*
└── Web/Admin/
    └── AdminPagesTest.php                 # Suite Pest para shells Inertia y acceso auth+staff
```

---

## 3. Convenciones Clave

1. **Sin consultas directas en Web:** las páginas Vue bajo `resources/js/pages/Admin/` cargan sus datos en `onMounted()` desde `/api/admin/*` y recargan tras cada mutación mediante eventos `@refresh`.
2. **Aislamiento de sedes (`branch_id`):** el personal con `branch_id != null` solo ve y opera datos de su sede tanto en los shells Web como en cada endpoint de `/api/admin/*` (protección anti-IDOR con `403`).
3. **Preparado para Sanctum / SPA independiente:** `routes/api.php` opera actualmente con sesión cookie (`auth`), permitiendo migrar a `auth:sanctum` cambiando solo el middleware de grupo y los headers en `resources/js/lib/api.ts`.
4. **Reglas de negocio en BD (PostgreSQL):** índices únicos parciales (`WHERE deleted_at IS NULL`) para bajas lógicas y reactivaciones limpias, zona horaria institucional `America/Lima` y operaciones multi-tabla siempre dentro de `DB::transaction()`.
