# Arquitectura del Panel Administrativo — CETPRO IISEP

Este documento resume la arquitectura actual del backend y panel administrativo tras la separación entre **shells de vista (Inertia/Vue)** y la **API REST JSON (`/api/*`)** estructurada en cuatro capas limpias.

---

## 1. Separación de Responsabilidades (4 Capas en API)

- **`routes/web.php` + `AdminPageController`:** únicamente autentica (`auth + staff`), valida el alcance de sede en `/admin/sedes/{branch}` y renderiza el shell Inertia correspondiente sin consultar catálogos de base de datos.
- **`routes/api.php` + `ForceJsonResponse`:** expone la API REST JSON (`/api/auth/*`, `/api/catalogo`, `/api/cursos-disponibles`, `/api/perfil/*`, `/api/admin/*`, `/api/docente/*`, `/api/estudiante/*`, `/api/apoderado/*`) lista para paneles web y futuros clientes SPA/móviles.
- **Capa 1 — `App\Http\Requests\Api\{Admin,Teacher,Student,Guardian}\*` (`FormRequest`):** valida formato/tipos de entrada HTTP (`rules()`, `messages()`) y verifica autorización por rol/sede/titularidad/apoderado (`authorize()`) antes de validar, garantizando `403` antes que `422`.
- **Capa 2 — `App\Http\Controllers\Api\*` (Controladores finos):** reciben la petición HTTP, aplican filtros/paginación de consulta (`index`/`show`), delegan escrituras e invariantes al servicio y devuelven respuestas JSON con `JsonResource`.
- **Capa 3 — `App\Services\*` (Servicios de dominio):** concentran invariantes de negocio (`ValidationException`), transacciones multi-tabla (`DB::transaction()`), cálculos de horarios/cupos/estados y reglas reutilizables entre distintos portales (admin, docente, estudiante/apoderado).
- **Capa 4 — `App\Http\Resources\*` (`JsonResource`):** serializan el contrato JSON estable para cada recurso y contexto de pantalla.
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
│   │   │   ├── AuthController.php         # /api/auth/login y /api/auth/logout
│   │   │   ├── AvailableCourseController.php # /api/cursos-disponibles
│   │   │   ├── ProfileController.php      # /api/perfil y /api/perfil/password
│   │   │   ├── PublicCatalogController.php# /api/catalogo
│   │   │   ├── SummaryKpiController.php   # /api/admin/kpi
│   │   │   ├── Admin/                     # 14 controladores REST (12 CRUD + 2 contextos de pantalla)
│   │   │   ├── Guardian/                  # PortalController (/api/apoderado/*)
│   │   │   ├── Student/                   # PortalController (/api/estudiante/*)
│   │   │   └── Teacher/                   # CourseController, AttendanceController (/api/docente/*)
│   │   └── Auth/
│   │       └── AuthenticatedSessionController.php
│   ├── Middleware/
│   │   ├── ForceJsonResponse.php          # Garantiza respuestas JSON en /api/*
│   │   └── HandleInertiaRequests.php
│   ├── Requests/
│   │   └── Api/
│   │       ├── Admin/                     # 15 FormRequests (Attendance, Enrollment, ScheduledCourse, Staff, Student, StudentCareer, Teacher)
│   │       ├── Guardian/                  # StoreGuardianEnrollmentRequest, UpdateGuardianEnrollmentRequest
│   │       ├── Student/                   # StoreStudentEnrollmentRequest, UpdateStudentEnrollmentRequest
│   │       └── Teacher/Attendance/        # StoreTeacherAttendanceRequest, StoreTeacherAttendanceRosterRequest, UpdateTeacherAttendanceRequest
│   └── Resources/
│       ├── ProfileResource.php
│       ├── PublicCatalogResource.php
│       ├── Admin/                         # 17 JsonResources tipados (incluyendo AcademicOfferContextResource, EnrollmentContextResource y SummaryKpiResource)
│       ├── Portal/                        # AvailableCourseResource, GuardianWardResource, PortalAttendanceResource, PortalEnrollmentResource
│       └── Teacher/
│           └── TeacherCourseDetailResource.php
└── Services/
    ├── AttendanceService.php              # Cálculo de sesiones, registro individual/masivo y métricas
    ├── EnrollmentService.php              # Inscripciones, cupos, resolución de alumno/carrera/apoderado y estados
    ├── ScheduledCourseService.php         # Apertura de cursos, cálculo de fechas y validación de cruces aula/docente
    ├── StaffService.php                   # Altas/vinculación de personal, protección anti-lockout y reactivación
    ├── StudentCareerProgressService.php   # Progreso de expediente de carrera y transiciones de estado
    ├── StudentService.php                 # Alcance anti-IDOR por sede, alta/edición/baja de estudiantes
    ├── TeacherService.php                 # Altas/vinculación de docentes, anti-escalamiento y reactivación
    └── UserAccountService.php             # Helpers transversales de cuentas, usernames únicos y apoderados

resources/js/
├── lib/
│   └── api.ts                             # Cliente HTTP REST + useApiForm
├── components/Admin/
│   ├── Sidebar/
│   │   ├── Sidebar.vue                    # Navegación lateral fija por frecuencia operativa
│   │   └── OfertaAcademicaMenu.vue        # Submenú Carreras / Módulos / Talleres
│   └── Pages/
│       ├── AsistenciasView.vue            # Conectado a /api/admin/asistencias/*
│       ├── AperturasView.vue              # Conectado a /api/admin/matriculas/contexto, /cursos-aperturados/* y /matriculas/*
│       ├── MatriculasView.vue             # Conectado a /api/admin/matriculas/contexto, /alumnos/* y /matriculas/*
│       ├── OfertaAcademicaView.vue        # Conectado a /api/admin/oferta-academica/contexto, /carreras/*, /modulos/*, /talleres/*
│       └── SedesAulasView.vue             # Conectado a /api/admin/sedes/* y /aulas/*
└── pages/Admin/
    ├── Index.vue                          # /admin — Panel Resumen & KPIs (/api/admin/kpi)
    ├── Asistencias.vue                    # /admin/asistencias
    ├── Matriculas.vue                     # /admin/matriculas (?tab=aperturas) y /admin/alumnos
    ├── OfertaAcademica.vue                # /admin/oferta-academica
    └── SedesAulas.vue                     # /admin/sedes y /admin/sedes/{branch}

tests/Feature/
├── Admin/                                 # 15 suites Pest para /api/admin/*
├── Api/                                   # AuthTest, ProfileTest y PublicCatalogTest
├── Portal/                                # StudentPortalTest y GuardianPortalTest (/api/cursos-disponibles, /api/estudiante/*, /api/apoderado/*)
├── Teacher/                               # TeacherPortalTest (/api/docente/*)
└── Web/Admin/
    └── AdminPagesTest.php                 # Suite Pest para shells Inertia y acceso auth+staff
```

---

## 3. Convenciones Clave

1. **Sin consultas directas en Web:** las páginas Vue bajo `resources/js/pages/Admin/` cargan sus datos en `onMounted()` desde `/api/admin/*` (usando endpoints agregadores de contexto cuando una pantalla necesita varios catálogos) y recargan tras cada mutación mediante eventos `@refresh`.
2. **Aislamiento de sedes (`branch_id`):** el personal con `branch_id != null` solo ve y opera datos de su sede tanto en los shells Web como en cada endpoint de `/api/admin/*` (protección anti-IDOR con `403`).
3. **Servicios agnósticos del rol/ruta:** toda lógica de negocio vive en `app/Services/*` y recibe datos ya validados, permitiendo compartir las mismas reglas entre `/api/admin/*`, `/api/docente/*`, `/api/estudiante/*` y `/api/apoderado/*` sin duplicar código ni exponer rutas administrativas.
4. **Laravel Sanctum en modo híbrido (`auth:sanctum` + `statefulApi()`):** `routes/api.php` soporta simultáneamente sesión cookie `HttpOnly` + CSRF para navegadores SPA en `SANCTUM_STATEFUL_DOMAINS` (CORS configurado en `config/cors.php`) y tokens `Authorization: Bearer <token>` emitidos con `device_name` en `POST /api/auth/login` para apps móviles o clientes externos.
5. **Contenedor único con FrankenPHP:** la imagen de producción corre con `dunglas/frankenphp:1-php8.4-bookworm` ([docker/frankenphp/Caddyfile](./docker/frankenphp/Caddyfile), puerto `80`, modo clásico sin Octane), eliminando el Nginx interno, PHP-FPM y el volumen compartido `app_code`; `bootstrap/app.php` confía en `X-Forwarded-*` (`trustProxies(at: '*')`) para preservar HTTPS e IP real detrás de `Cloudflare → Nginx Docker`.
6. **Reglas de negocio en BD (PostgreSQL):** índices únicos parciales (`WHERE deleted_at IS NULL`) para bajas lógicas y reactivaciones limpias, zona horaria institucional `America/Lima` y operaciones multi-tabla siempre dentro de `DB::transaction()`.
