# Árbol de Endpoints — CETPRO IISEP

> **Leyenda:** 🟢 OK | 🔵 **PENDIENTE / PRÓXIMA FASE**

---

## 1. Rutas Web / Shells Inertia (`routes/web.php`)

Todas las vistas administrativas son **shells livianos de Inertia** (`AdminPageController`): validan `auth + staff` (y alcance de sede en `/admin/sedes/{branch}`) y **no consultan ni envían catálogos de BD**. Todos los datos y mutaciones pasan exclusivamente por `/api/*`.

```text
🌐 WEB SHELLS (routes/web.php)
│
├── 📁 / (Público y Salud)
│   ├── GET  /up                                     🟢 [Público] Healthcheck nativo de Laravel (Docker/Nginx).
│   └── GET  /                                       🟢 [Público] Landing pública (Welcome.vue, consume `GET /api/catalogo`; enlace `/admin` visible solo para staff).
│
├── 📁 /login (Shell de Autenticación — AuthenticatedSessionController@create)
│   └── GET  /login                                  🟢 [guest] Renderiza el shell Inertia `Auth/Login` (consume `POST /api/auth/login`; sin credenciales demo).
│
└── 📁 /admin/* (Shells Inertia — AdminPageController — [auth + Staff])
    ├── GET  /admin                                  🟢 [auth + Staff (Nivel 1–4)] Renderiza `Admin/Index` (consume `/api/admin/kpi` y `/api/admin/sedes`).
    ├── GET  /admin/sedes                            🟢 [auth + Staff] Admin renderiza `Admin/SedesAulas` (`branchId: null`); personal de sede redirige a `/admin/sedes/{branch}`.
    ├── GET  /admin/sedes/{branch}                   🟢 [auth + Admin o Staff de esa sede] Renderiza `Admin/SedesAulas` (`branchId`, `initialEditing` según `?edit=1`). `403` otra sede.
    ├── GET  /admin/oferta-academica                 🟢 [auth + Staff (Nivel 1–4)] Renderiza `Admin/OfertaAcademica` (carga en 1 llamada vía `/api/admin/oferta-academica/contexto` y muta en `/carreras`, `/modulos`, `/talleres`).
    ├── GET  /admin/matriculas                       🟢 [auth + Staff (Nivel 1–4)] Renderiza `Admin/Matriculas` (`initialTab: 'inscripciones' | 'aperturas'` vía `?tab=aperturas`; carga contexto vía `/api/admin/matriculas/contexto`).
    ├── GET  /admin/alumnos                          🟢 [auth + Staff (Nivel 1–4)] Alias de `Admin/Matriculas`.
    └── GET  /admin/asistencias                      🟢 [auth + Staff (Nivel 1–4)] Renderiza `Admin/Asistencias` (consume `/api/admin/sedes` y `/api/admin/asistencias/*`).
```

---

## 2. API REST JSON (`routes/api.php` + `ForceJsonResponse` + `auth:sanctum`)

Todos los endpoints bajo `/api/*` responden siempre JSON (incluso `401`, `403`, `404`, `422`, `500` sin cabecera `Accept: application/json`) y operan con **Laravel Sanctum en modo híbrido** (`statefulApi()`): cookies `HttpOnly` + CSRF para clientes web en `SANCTUM_STATEFUL_DOMAINS`, o `Authorization: Bearer <token>` para apps móviles / clientes externos.

```text
🔌 API REST JSON (routes/api.php — 98 endpoints activos)
│
├── 📁 /api/catalogo (Catálogo Público — Api\PublicCatalogController + PublicCatalogResource)
│   └── GET  /api/catalogo                           🟢 [público + throttle:60,1] Oferta pública de solo lectura (`{ branches, careers, workshops }` con módulos ordenados, sedes activas y conteo de ambientes; sin datos personales).
│
├── 📁 /api/auth (Autenticación Sanctum Híbrida — Api\AuthController + ProfileResource)
│   ├── POST /api/auth/login                         🟢 [público + throttle:20,1 + RateLimiter 5/min] Inicia sesión por `username` o `email`. Sin `device_name`: sesión SPA por cookie (`{ message, redirect_to, user }`). Con `device_name`: emite token Sanctum (`{ message, token, token_type: "Bearer", redirect_to, user }`). `422` credenciales inválidas / `429` límite excedido.
│   └── POST /api/auth/logout                        🟢 [auth:sanctum] Si entró por Bearer revoca solo el token actual; si entró por cookie invalida sesión y regenera CSRF (`{ message, redirect_to: "/" }`).
│
├── 📁 /api/perfil (Perfil y Contraseña — Api\ProfileController + ProfileResource)
│   ├── GET  /api/perfil                             🟢 [auth — cualquier rol] Datos del usuario autenticado + roles activos (`roles`: `staff`, `teacher`, `student`, `guardian`; incluye `student.can_self_enroll` y conteos de `guardian`).
│   ├── PUT  /api/perfil                             🟢 [auth — solo cuenta propia] Actualiza `email`, `phone`, `birth_date` (ignora identidad legal, `username` y roles).
│   └── PUT  /api/perfil/password                    🟢 [auth + throttle:10,1] Cambia contraseña validando `current_password`, `password` (`min:8`, `confirmed`, `different:current_password`).
│
├── 📁 /api/cursos-disponibles (Oferta Abierta — Api\AvailableCourseController + AvailableCourseResource)
│   └── GET  /api/cursos-disponibles                 🟢 [auth — cualquier rol] Aperturas vigentes/próximas en sedes activas con horarios, `available_seats` e `is_full` (`?branch_id`, `?course_id`, `?module_id`, `?is_workshop`, `?only_with_seats=1`, `?search`, `?per_page`).
│
├── 📁 /api/admin/kpi (Resumen & KPIs — Api\SummaryKpiController + SummaryKpiResource)
│   └── GET  /api/admin/kpi                          🟢 [auth + Staff (Nivel 1–4) + sede] Getter único plano clave-valor con agregados SQL reales (`?branch_id`, `?date`).
│       └── ↳ `{ date, branch_id, active_branches, active_classrooms, total_classroom_capacity, active_careers, active_modules, active_courses, active_workshops, active_scheduled_courses, upcoming_scheduled_courses, active_enrollments, pre_enrollments, completed_enrollments, occupancy_percentage, total_students, active_student_careers, reserved_student_careers, graduated_student_careers, active_teachers, active_staff, today_attendances_total, today_attendances_present, today_attendances_late, today_attendances_absent, today_attendances_justified, today_cross_attendances, today_attendance_rate }`.
│
├── 📁 /api/admin/oferta-academica/contexto (Api\Admin\AcademicOfferContextController + AcademicOfferContextResource)
│   └── GET  /api/admin/oferta-academica/contexto    🟢 [auth + Staff (Nivel 1–4)] Devuelve en 1 solo JSON `{ branches, careers, modules, courses }` con dependencias, conteos y alcance de sede en `branches`.
│
├── 📁 /api/admin/sedes (Api\Admin\BranchController + BranchResource)
│   ├── GET    /api/admin/sedes                      🟢 [auth + Staff + sede] Lista sedes con `classrooms_count` y `total_capacity` (`?search`, `?include_inactive=1` solo Admin).
│   ├── GET    /api/admin/sedes/{branch}             🟢 [auth + Staff sede o Admin] Detalle de sede + `classrooms[]` con `schedules_count` (`whereNumber`).
│   ├── POST   /api/admin/sedes                      🟢 [auth + SOLO Admin (Nivel 4)] Crea sede activa (`name`/`code` únicos entre activas; autogenera `code`). `201`.
│   ├── PUT    /api/admin/sedes/{branch}             🟢 [auth + Admin o Coord sede] Admin edita `name, code, address, phone`; Coord solo `address, phone`.
│   ├── DELETE /api/admin/sedes/{branch}             🟢 [auth + SOLO Admin (Nivel 4)] Baja lógica + cascada de aulas (`deleted_with_branch=true`) en transacción con 5 validaciones de bloqueo (`422`).
│   └── PATCH  /api/admin/sedes/{branch}/reactivar   🟢 [auth + SOLO Admin (Nivel 4)] Reactiva sede (`withTrashed`) y restaura aulas con `deleted_with_branch=true`.
│
├── 📁 /api/admin/aulas (Api\Admin\ClassroomController + ClassroomResource)
│   ├── GET    /api/admin/aulas                      🟢 [auth + Staff + sede] Lista aulas activas con `branch_name` y `schedules_count` (`?branch_id`, `?search`, `?per_page`).
│   ├── GET    /api/admin/aulas/{classroom}          🟢 [auth + Staff sede o Admin] Detalle de un aula (`whereNumber`).
│   ├── GET    /api/admin/aulas/{classroom}/horarios 🟢 [auth + Staff sede o Admin] Horarios programados del aula (`programado`/`en_curso`/`finalizado`).
│   ├── POST   /api/admin/aulas                      🟢 [auth + Admin o Coord sede] Crea aula (`name` único por sede entre activas, `capacity: 1..500`). `201`.
│   ├── PUT    /api/admin/aulas/{classroom}          🟢 [auth + Admin / Coord sede / Secre sede] Admin: `name, capacity, branch_id`; Coord: `name, capacity`; Secre: solo `capacity`.
│   └── DELETE /api/admin/aulas/{classroom}          🟢 [auth + Admin o Coord sede] SoftDelete si no tiene `courseSchedules` (`422` si tiene).
│
├── 📁 /api/admin/carreras (Api\Admin\CareerController + CareerResource)
│   ├── GET    /api/admin/carreras                   🟢 [auth + Staff (Nivel 1–4)] Lista carreras con módulos, sedes activas y `students_count` (`?branch_id`, `?search`, `?per_page`).
│   ├── GET    /api/admin/carreras/modulos-asignables 🟢 [auth + SOLO Admin (Nivel 4)] Módulos activos asignables (`?career_id`).
│   ├── GET    /api/admin/carreras/{career}          🟢 [auth + Staff (Nivel 1–4)] Detalle de carrera con módulos ordenados (`whereNumber`).
│   ├── POST   /api/admin/carreras                   🟢 [auth + SOLO Admin (Nivel 4)] Crea carrera + pivotes en transacción. `201`.
│   ├── PUT    /api/admin/carreras/{career}          🟢 [auth + SOLO Admin (Nivel 4)] Actualiza carrera y sincroniza `modules`/`branches`.
│   └── DELETE /api/admin/carreras/{career}          🟢 [auth + SOLO Admin (Nivel 4)] SoftDelete + detach pivotes (bloquea `422` si tiene `student_careers`).
│
├── 📁 /api/admin/modulos (Api\Admin\ModuleController + ModuleResource)
│   ├── GET    /api/admin/modulos                    🟢 [auth + Staff (Nivel 1–4)] Lista módulos con carreras, cursos y conteos (`?career_id`, `?search`, `?per_page`).
│   ├── GET    /api/admin/modulos/cursos-asignables  🟢 [auth + SOLO Admin (Nivel 4)] Cursos no-taller asignables (`?module_id`).
│   ├── GET    /api/admin/modulos/{module}           🟢 [auth + Staff (Nivel 1–4)] Detalle del módulo (`whereNumber`).
│   ├── POST   /api/admin/modulos                    🟢 [auth + SOLO Admin (Nivel 4)] Crea módulo y vincula `course_ids[]`. `201`.
│   ├── PUT    /api/admin/modulos/{module}           🟢 [auth + SOLO Admin (Nivel 4)] Actualiza módulo y sincroniza `course_ids[]`.
│   └── DELETE /api/admin/modulos/{module}           🟢 [auth + SOLO Admin (Nivel 4)] SoftDelete si no tiene cursos, carreras o matrículas (`422`).
│
├── 📁 /api/admin/talleres (Api\Admin\WorkshopController + CourseResource)
│   ├── GET    /api/admin/talleres                   🟢 [auth + Staff (Nivel 1–4)] Lista cursos y talleres (`?is_workshop`, `?module_id`, `?unassigned=1`, `?search`, `?per_page`).
│   ├── GET    /api/admin/talleres/{course}          🟢 [auth + Staff (Nivel 1–4)] Detalle con `module_name` y `scheduled_courses_count`.
│   ├── POST   /api/admin/talleres                   🟢 [auth + SOLO Admin (Nivel 4)] Crea curso o taller (`is_workshop=true` fuerza `module_id=null`). `201`.
│   ├── PUT    /api/admin/talleres/{course}          🟢 [auth + SOLO Admin (Nivel 4)] Edita curso/taller; bloquea (`422`) cambios estructurales con aperturas vigentes o matrículas en curso.
│   └── DELETE /api/admin/talleres/{course}          🟢 [auth + SOLO Admin (Nivel 4)] SoftDelete si no tiene `scheduled_courses` (`422`).
│
├── 📁 /api/admin/cursos-aperturados (Api\Admin\ScheduledCourseController + ScheduledCourseResource)
│   ├── GET    /api/admin/cursos-aperturados         🟢 [auth + Staff + sede] Lista aperturas (`?branch_id`, `?course_id`, `?teacher_id`, `?status=vigente|programado|finalizado`, `?search`, `?per_page`).
│   ├── GET    /api/admin/cursos-aperturados/{scheduledCourse} 🟢 [auth + Staff sede o Admin] Detalle con horarios, aula, docente y `active_enrollments_count`.
│   ├── POST   /api/admin/cursos-aperturados         🟢 [auth + Admin o Coord sede] Crea apertura multi-día en transacción (`end_date` automático, valida choques de aula y docente). `201`.
│   ├── PUT    /api/admin/cursos-aperturados/{scheduledCourse} 🟢 [auth + Admin o Coord sede] Actualiza apertura/horarios; valida aforo y choques (`422`).
│   └── DELETE /api/admin/cursos-aperturados/{scheduledCourse} 🟢 [auth + Admin o Coord sede] SoftDelete si no tiene matrículas ni asistencias (`422`).
│
├── 📁 /api/admin/matriculas (Api\Admin\EnrollmentController + EnrollmentContextController + EnrollmentContextResource + EnrollmentResource)
│   ├── GET    /api/admin/matriculas/contexto        🟢 [auth + Staff + sede] Contexto agregado en 1 JSON por pestaña (`?tab=inscripciones|aperturas`, `?scope=all|dynamic`, `?branch_id`). `inscripciones` devuelve `{ branches, careers, courses, scheduled_courses, students }`; `aperturas` devuelve `{ branches, classrooms, courses, teachers, scheduled_courses }`.
│   ├── GET    /api/admin/matriculas                 🟢 [auth + Staff + sede] Lista matrículas (`?branch_id`, `?scheduled_course_id`, `?student_id`, `?status`, `?search`, `?per_page`).
│   ├── GET    /api/admin/matriculas/{enrollment}    🟢 [auth + Staff sede o Admin] Detalle de matrícula con alumno, apoderado y `notes`.
│   ├── POST   /api/admin/matriculas                 🟢 [auth + Jerarquía Sede (Secre/Coord/Admin)] Matricula por `student_id` o `student_document`, valida aforo, auto-vincula `student_career_id`, protege apoderado y reactiva tras retiro/anulación (`201`/`200`).
│   ├── PUT    /api/admin/matriculas/{enrollment}/status 🟢 [auth + Jerarquía Sede] Cambia `status` y `notes` (valida aforo al reactivar vacante).
│   └── DELETE /api/admin/matriculas/{enrollment}    🟢 [auth + SOLO Admin (Nivel 4)] SoftDelete bloqueando (`422`) si existen asistencias del alumno en ese curso.
│
├── 📁 /api/admin/alumnos (Api\Admin\StudentController + StudentResource)
│   ├── GET    /api/admin/alumnos                    🟢 [auth + Staff + sede] Lista alumnos filtrados por sede (`?branch_id`, `?search`, `?per_page`).
│   ├── GET    /api/admin/alumnos/buscar-dni         🟢 [auth + Staff + throttle:60,1] Búsqueda de solo lectura (NUNCA muta BD).
│   ├── GET    /api/admin/alumnos/{student}          🟢 [auth + Staff sede o Admin] Ficha completa con apoderado, `student_careers` y `enrollments` (anti-IDOR `403`).
│   ├── POST   /api/admin/alumnos                    🟢 [auth + Nivel 2+ (Secre/Coord/Admin)] Registra alumno y apoderado en transacción sin huérfanos. `201`.
│   ├── PUT    /api/admin/alumnos/{student}          🟢 [auth + Nivel 2+ + anti-IDOR sede] Edita alumno y apoderado; sincroniza `est_<doc>` si era autogenerado.
│   └── DELETE /api/admin/alumnos/{student}          🟢 [auth + Coord sede o Admin (Nivel 3–4)] Baja lógica solo de `Student` (bloquea `422` si tiene matrículas vigentes o carreras activas/en reserva).
│
├── 📁 /api/admin/asistencias (Api\Admin\AttendanceController + JsonResources)
│   ├── GET  /api/admin/asistencias/sesiones         🟢 [auth + Staff + sede] Lista sesiones activas para una fecha (`?date`, `?branch_id`, `?status=all|en_curso|hoy`, `?search`).
│   ├── GET  /api/admin/asistencias/sesiones/{scheduledCourse} 🟢 [auth + Staff sede o Admin] Detalle y nómina de una sesión en una fecha (`?date`).
│   ├── GET  /api/admin/asistencias/buscar-dni       🟢 [auth + Staff + throttle:60,1] Búsqueda de solo lectura por documento con matrículas activas y asistencias del día.
│   ├── POST /api/admin/asistencias                  🟢 [auth + Staff sede destino o Admin] Registra (`201`) o actualiza (`200`) asistencia individual, tardanza, cruzada o regularización (fecha ≤ hoy Lima).
│   ├── POST /api/admin/asistencias/nomina           🟢 [auth + Staff sede destino o Admin] Guarda pase de lista en lote dentro de `DB::transaction()`.
│   └── PUT  /api/admin/asistencias/{attendance}     🟢 [auth + Staff sede o Admin] Actualiza `status` y `notes` de una asistencia registrada.
│
├── 📁 /api/admin/docentes (Api\Admin\TeacherController + TeacherResource)
│   ├── GET    /api/admin/docentes                   🟢 [auth + Staff (Nivel 1–4)] Lista docentes (`?search`, `?include_inactive=1` solo Admin, `?per_page`).
│   ├── GET    /api/admin/docentes/{teacher}         🟢 [auth + Staff (Nivel 1–4)] Detalle de docente y sus aperturas/horarios asignados.
│   ├── POST   /api/admin/docentes                   🟢 [auth + Coord o Admin (Nivel 3–4)] Crea `User` + `Teacher` o vincula rol a usuario existente. `201`.
│   ├── PUT    /api/admin/docentes/{teacher}         🟢 [auth + Coord o Admin (Nivel 3–4)] Edita docente (anti-escalamiento si el docente también es Admin General).
│   ├── DELETE /api/admin/docentes/{teacher}         🟢 [auth + SOLO Admin (Nivel 4)] Baja lógica solo del perfil `Teacher` (bloquea `422` con cursos vigentes/futuros).
│   └── PATCH  /api/admin/docentes/{teacher}/reactivar 🟢 [auth + SOLO Admin (Nivel 4)] Reactiva docente dado de baja (`withTrashed`).
│
├── 📁 /api/admin/student-careers (Api\Admin\StudentCareerController + StudentCareerResource)
│   ├── GET    /api/admin/student-careers            🟢 [auth + Staff + sede] Lista expedientes (`?branch_id`, `?career_id`, `?student_id`, `?status`, `?search`, `?per_page`).
│   ├── GET    /api/admin/student-careers/{studentCareer} 🟢 [auth + Staff sede o Admin] Detalle + progreso curricular real (`modules[]`, `completion_percentage`) y `enrollments[]`.
│   ├── POST   /api/admin/student-careers            🟢 [auth + Nivel 2–4 + sede] Admite alumno a carrera verificando `branch_career` y jerarquía de estado (`201`/`200`).
│   ├── PUT    /api/admin/student-careers/{studentCareer} 🟢 [auth + Nivel 2–4 + sede] Cambia estado, fecha o traslada de sede (traslado exclusivo Admin).
│   └── DELETE /api/admin/student-careers/{studentCareer} 🟢 [auth + SOLO Admin (Nivel 4)] SoftDelete (bloquea `422` si tiene matrículas vinculadas).
│
├── 📁 /api/admin/staff (Api\Admin\StaffController + StaffResource + StaffPosition)
│   ├── GET    /api/admin/staff                      🟢 [auth + SOLO Admin (Nivel 4)] Lista staff (`?branch_id`, `?position`, `?search`, `?include_inactive`, `?per_page`).
│   ├── GET    /api/admin/staff/{staff}              🟢 [auth + SOLO Admin (Nivel 4)] Detalle + roles paralelos activos (`is_teacher`, `is_student`).
│   ├── POST   /api/admin/staff                      🟢 [auth + SOLO Admin (Nivel 4)] Crea `User` + `Staff` o vincula a usuario existente (`admin` fuerza `branch_id=null`). `201`.
│   ├── PUT    /api/admin/staff/{staff}              🟢 [auth + SOLO Admin (Nivel 4)] Edita cargo/sede/datos con protección anti-lockout del último Admin.
│   ├── DELETE /api/admin/staff/{staff}              🟢 [auth + SOLO Admin (Nivel 4)] Baja lógica solo de `Staff` (bloquea auto-baja y baja del último Admin).
│   └── PATCH  /api/admin/staff/{staff}/reactivar    🟢 [auth + SOLO Admin (Nivel 4)] Reactiva staff dado de baja (`withTrashed`).
│
├── 📁 /api/docente/cursos (Api\Teacher\CourseController + ScheduledCourseResource + TeacherCourseDetailResource)
│   ├── GET    /api/docente/cursos                   🟢 [auth + Teacher activo] Lista únicamente los cursos aperturados del docente (`?status=all|vigente|programado|finalizado`, `?search`, `?per_page`).
│   └── GET    /api/docente/cursos/{scheduledCourse} 🟢 [auth + Teacher titular] Detalle del curso, nómina activa/preinscrita y resumen acumulado de asistencia por alumno (anti-IDOR `403`).
│
├── 📁 /api/docente/asistencias (Api\Teacher\AttendanceController + AttendanceService)
│   ├── GET    /api/docente/asistencias/sesiones     🟢 [auth + Teacher activo] Lista sesiones vigentes del docente para una fecha (`?date`, `?status=all|en_curso|hoy`, `?search`).
│   ├── GET    /api/docente/asistencias/sesiones/{scheduledCourse} 🟢 [auth + Teacher titular] Nómina y estado de asistencia de una sesión propia en una fecha (`?date`, anti-IDOR `403`).
│   ├── GET    /api/docente/asistencias/buscar-dni   🟢 [auth + Teacher activo + throttle:60,1] Búsqueda de solo lectura por documento para registrar asistencias cruzadas.
│   ├── POST   /api/docente/asistencias              🟢 [auth + Teacher titular] Registra (`201`) o actualiza (`200`) asistencia individual o cruzada (fecha ≤ hoy Lima; anti-IDOR `403`).
│   ├── POST   /api/docente/asistencias/nomina       🟢 [auth + Teacher titular] Guarda pase de lista en lote dentro de `DB::transaction()` (anti-IDOR `403`).
│   └── PUT    /api/docente/asistencias/{attendance} 🟢 [auth + Teacher titular] Actualiza `status` y `notes` de una asistencia en curso propio (anti-IDOR `403`).
│
├── 📁 /api/estudiante (Portal Estudiante — Api\Student\PortalController + EnrollmentService + AttendanceService)
│   ├── GET    /api/estudiante/cursos                🟢 [auth + Student activo] Lista matrículas propias con horarios, `can_self_enroll`, `can_modify` y `attendance_summary` (`?status`, `?search`, `?per_page`).
│   ├── GET    /api/estudiante/cursos/{enrollment}   🟢 [auth + Student titular] Detalle de matrícula propia con horarios e historial cronológico `attendances[]` (anti-IDOR `403`).
│   ├── GET    /api/estudiante/asistencias           🟢 [auth + Student activo] Historial global de asistencias con `summary` (`?scheduled_course_id`, `?status`, `?from`, `?to`, `?per_page`).
│   ├── POST   /api/estudiante/matriculas            🟢 [auth + Student SIN apoderado] Crea (`201`) o reactiva (`200`) preinscripción (`status=preinscrito`) validando aforo y vigencia (`403` si tiene apoderado).
│   ├── PUT    /api/estudiante/matriculas/{enrollment} 🟢 [auth + Student SIN apoderado] Cambia `scheduled_course_id` y/o `notes` mientras esté en `preinscrito` (`403` si tiene apoderado; `422` si ya es `activo`).
│   └── DELETE /api/estudiante/matriculas/{enrollment} 🟢 [auth + Student SIN apoderado] Anula (`status=anulado`) preinscripción sin asistencias liberando vacante (`403` con apoderado; `422` si no es `preinscrito`).
│
└── 📁 /api/apoderado (Portal Apoderado — Api\Guardian\PortalController + EnrollmentService + AttendanceService)
    ├── GET    /api/apoderado/estudiantes            🟢 [auth + Apoderado activo] Lista estudiantes representados con carreras, conteos y `can_enroll`.
    ├── GET    /api/apoderado/estudiantes/{student}  🟢 [auth + Apoderado del alumno] Detalle del representado + sus matrículas (`can_modify`) y resumen de asistencias (anti-IDOR `403`).
    ├── GET    /api/apoderado/estudiantes/{student}/asistencias 🟢 [auth + Apoderado del alumno] Historial de asistencias del representado con `summary` (`?scheduled_course_id`, `?status`, `?from`, `?to`, `?per_page`).
    ├── POST   /api/apoderado/estudiantes/{student}/matriculas 🟢 [auth + Apoderado titular] Preinscribe al representado (`status=preinscrito`, `guardian_id=user.id`) validando aforo y vigencia (`201`/`200`).
    ├── PUT    /api/apoderado/matriculas/{enrollment} 🟢 [auth + Apoderado autorizado] Cambia `scheduled_course_id` y/o `notes` mientras esté en `preinscrito` (`403` otro apoderado; `422` si ya es `activo`).
    └── DELETE /api/apoderado/matriculas/{enrollment} 🟢 [auth + Apoderado autorizado] Anula (`status=anulado`) preinscripción sin asistencias liberando vacante (`403` otro apoderado; `422` si no es `preinscrito`).
```

> 📘 **Guía detallada para Frontend (contratos JSON, multi-rol, banderas UI y tabla de enums en minúsculas):** ver [`GUIA_FRONTEND_PORTALES.md`](./GUIA_FRONTEND_PORTALES.md).
> ⚠️ **Enums estrictos en minúsculas:** `document_type` acepta únicamente `"dni"`, `"ce"`, `"pasaporte"`, `"ruc"` (enviar `"DNI"` en mayúsculas devuelve `422`; para `"dni"` se exigen 8 dígitos). Igualmente `day_of_week` (`lunes`, `miercoles`, `sabado`, sin tildes), `status` y `position` son siempre en minúsculas.

---

## 3. Pendientes / Próximas Fases

```text
🚧 PENDIENTES CONOCIDOS
│
└── 🔵 Vistas Frontend con API ya lista: Portal Docente (`/docente`), Portal Estudiante (`/estudiante`), Portal Apoderado (`/apoderado`), Docentes Admin, Staff, Carreras de Estudiantes, Mi Perfil (`/api/perfil`) y Sedes Inactivas.
```
