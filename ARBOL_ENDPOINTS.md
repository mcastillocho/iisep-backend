# Árbol Reducido de Endpoints — CETPRO IISEP

> **Leyenda:** 🟢 OK | 🔴 **CRÍTICO SEGURIDAD** | 🟠 **ROTO / RIESGO BD / ERROR 500** | 🟡 **INCONSISTENCIA / PARÁMETRO FALTANTE** | 🟣 **BOTÓN SIN ENDPOINT / MOCK** | 🔵 **RUTA PENDIENTE**

---

```text
🌐 CETPRO IISEP (routes/web.php + routes/api.php + bootstrap/app.php)
│
├── 📁 / (Público y Salud)
│   ├── GET  /up                                     🟢 [Público] Healthcheck nativo de Laravel (Docker/Nginx).
│   └── GET  /                                       🟡 [Público] Landing pública (Welcome.vue).
│       └── ⚠️ Datos de carreras/talleres/sedes hardcodeados; muestra link "/admin" a usuarios no-staff logueados.
│
├── 📁 /login & /logout (Autenticación — AuthenticatedSessionController)
│   ├── GET  /login                                  🔴 [guest] Formulario de inicio de sesión (Auth/Login.vue).
│   │   └── ⚠️ Expone credenciales demo reales en pantalla (admin/admin123, storres/admin123).
│   ├── POST /login                                  🔴 [guest] Inicia sesión por email o username. SIN throttle/rate-limit.
│   │   ├── login            (body, string, req)     — Usuario (username) o correo electrónico.
│   │   ├── password         (body, string, req)     — Contraseña (alumnos/apoderados nacen con su DNI).
│   │   ├── remember         (body, bool, opc)       — Mantener sesión abierta.
│   │   └── ↳ Responde: 302 → /admin (si isStaff) | / (si Docente/Alumno/Apoderado).
│   └── POST /logout                                 🟢 [auth] Cierra sesión, invalida cookie y regenera token CSRF → /.
│
├── 📁 /admin (Dashboard Central — BranchController@dashboard)
│   └── GET  /admin                                  🔴🟠 [auth — FALTA isStaff()] Renderiza Admin/Index.vue con toda la BD.
│       ├── ↳ Recibe props: branches, classrooms, careers, allModulesPool, coursesList, teachers, scheduledCourses, enrollments, students.
│       ├── 🔴 Alumnos/Docentes entran con visibilidad GLOBAL (al ser staff=null se salta filtro por sede).
│       ├── 🟠 array_merge() sobreescribe careers (borra modules y available_branch_ids).
│       └── 🟣 Botón Sidebar "Panel Resumen & KPIs" lleva aquí, pero siempre abre pestaña Sedes & Aulas (falta ruta /admin/resumen).
│
├── 📁 /admin/sedes (Sedes — BranchController)
│   ├── GET  /admin/sedes                            🟢 [auth + Staff (Admin ve resumen; personal de sede redirige a /admin/sedes/{branch})] Resumen liviano de sedes.
│   │   └── ↳ Recibe props: branches[{id,name,code,address,phone,classrooms_count,total_capacity,classrooms[{id,branch_id,name,capacity}]}], inactiveBranches[{id,name,code,address,phone,deleted_at,restorable_classrooms_count}], selectedBranch:null, classrooms:[], initialEditing:false.
│   ├── GET  /admin/sedes/{branch}                   🟢 [auth + Admin o Staff de esa sede] Detalle de sede y gestión de sus aulas.
│   │   ├── {branch}         (path, int, req)        — ID de la sede (whereNumber).
│   │   ├── ?edit            (query, bool, opc)      — Si es true/1 abre el formulario de edición de la sede al cargar.
│   │   └── ↳ Recibe props: branches[{id,name,code,address,phone}], selectedBranch, classrooms[{id,branch_id,branch_name,name,capacity,schedules_count}], initialEditing.
│   ├── POST /admin/sedes                            🟢 [auth + Admin (branch_id=null)] Registra nueva sede física → redirige a /admin/sedes.
│   │   ├── name             (body, string, req)     — Nombre único entre sedes activas (max:255; índice único parcial WHERE deleted_at IS NULL).
│   │   ├── code             (body, string, opc)     — Código único entre sedes activas (max:50); si va vacío se autogenera de 3 letras.
│   │   ├── address          (body, string, opc)     — Dirección física (max:255).
│   │   └── phone            (body, string, opc)     — Teléfono de contacto (max:50).
│   ├── PUT  /admin/sedes/{branch}                   🟢 [auth + Admin o Coord de esa sede] Actualiza datos de una sede.
│   │   ├── {branch}         (path, int, req)        — ID de la sede a modificar (whereNumber).
│   │   ├── name             (body, string, Admin)   — Solo Admin puede cambiarlo (único entre activas; bloqueado en UI para Coord).
│   │   ├── code             (body, string, Admin)   — Solo Admin puede cambiarlo (único entre activas; bloqueado en UI para Coord).
│   │   ├── address          (body, string, opc)     — Dirección física (editable por Admin y Coord).
│   │   └── phone            (body, string, opc)     — Teléfono (editable por Admin y Coord).
│   ├── DELETE /admin/sedes/{branch}                 🟢 [auth + Admin (branch_id=null)] Da de baja lógica una sede (is_active=false + SoftDelete) y sus aulas activas en cascada lógica (deleted_with_branch=true).
│   │   ├── {branch}         (path, int, req)        — ID de la sede (whereNumber).
│   │   └── ↳ Bloqueos: última sede activa, personal staff asignado, alumnos en carrera (activo/en_reserva), cursos vigentes/programados (end_date ≥ hoy), matrículas en curso (activo/preinscrito). Redirige a /admin/sedes.
│   └── PATCH  /admin/sedes/{branch}/reactivar       🟢 [auth + Admin (branch_id=null)] Reactiva una sede dada de baja (withTrashed) y restaura únicamente las aulas borradas junto con ella (deleted_with_branch=true).
│       ├── {branch}         (path, int, req)        — ID de la sede dada de baja (whereNumber + withTrashed).
│       └── ↳ Validaciones: bloquea si ya está activa o si otra sede activa ya ocupa su mismo name o code. Redirige a /admin/sedes.
│
├── 📁 /admin/aulas (Aulas / Ambientes Físicos — ClassroomController)
│   ├── GET  /admin/aulas/{classroom}/horarios       🟢 [auth + Admin o Staff de esa sede] Consulta JSON bajo demanda de horarios del aula (modal "Ver Disponibilidad").
│   │   ├── {classroom}      (path, int, req)        — ID del aula (whereNumber). Ignora cursos programados eliminados.
│   │   └── ↳ Recibe JSON: { classroom_id, classroom_name, schedules[{id,course_name,teacher_name,day_of_week,start_time,end_time,start_date,end_date,status}] }.
│   ├── POST /admin/aulas                            🟢 [auth + Admin o Coord de esa sede] Crea nueva aula.
│   │   ├── name             (body, string, req)     — Nombre único por sede entre aulas activas (max:255; índice único parcial WHERE deleted_at IS NULL).
│   │   ├── branch_id        (body, int, req)        — ID de sede activa (exists whereNull deleted_at & is_active=true; forzado a sede del Coord).
│   │   └── capacity         (body, int, req)        — Aforo/vacantes (1..500).
│   ├── PUT  /admin/aulas/{classroom}                🟢 [auth + Admin / Coord sede / Secre sede] Edita un aula.
│   │   ├── {classroom}      (path, int, req)        — ID del aula (whereNumber).
│   │   ├── name             (body, string, Adm/Crd) — Nombre único por sede destino entre aulas activas (ignorado para Secre).
│   │   ├── capacity         (body, int, req)        — Aforo (1..500). Único campo editable por Secretaría.
│   │   └── branch_id        (body, int, solo Admin) — Transferir aula a otra sede activa (bloqueado si tiene horarios asociados).
│   └── DELETE /admin/aulas/{classroom}              🟢 [auth + Admin o Coord de esa sede] SoftDelete de aula.
│       └── {classroom}      (path, int, req)        — ID del aula (bloquea si existen courseSchedules; permite reutilizar nombre gracias al índice único parcial).
│
├── 📁 /admin/oferta-academica (Catálogo Curricular — AcademicOfferController)
│   ├── GET  /admin/oferta-academica                 🟢 [auth + Staff] Carga branches activas, careers, allModulesPool, coursesList y assignableCourses (cursos no-taller sin módulo).
│   │
│   ├── 📁 /admin/carreras (CareerController — exclusivo Admin General / Nivel 4)
│   │   ├── GET  /admin/carreras/modulos-asignables  🟢 [auth + Admin (branch_id=null)] JSON de módulos activos asignables (permite módulos compartidos entre carreras).
│   │   │   ├── ?career_id           (query, int, opc)       — Si se envía, excluye únicamente los módulos ya vinculados a esa carrera.
│   │   │   └── ↳ Recibe JSON: { modules[{id, name, duration_in_weeks}] }.
│   │   ├── POST /admin/carreras                     🟢 [auth + Admin (branch_id=null)] Crea carrera técnica + pivotes en transacción.
│   │   │   ├── name                 (body, string, req)     — Nombre único entre carreras activas (max:255).
│   │   │   ├── description          (body, string, opc)     — Descripción (max:1000). 🟣 FALTA este campo en el formulario Vue!
│   │   │   ├── duration_in_weeks    (body, int, opc)        — Semanas totales (1..200; si se omite y hay módulos, se suma automáticamente).
│   │   │   ├── modules[]            (body, array, opc)      — Lista de objetos { id (distinct, exists activos), order (int ≥ 1) } → tabla career_module.
│   │   │   └── available_branch_ids (body, int[], opc)      — IDs de sedes activas (también acepta alias branch_ids) → tabla branch_career.
│   │   ├── PUT  /admin/carreras/{career}            🟢 [auth + Admin (branch_id=null)] Actualiza carrera y hace sync() de módulos/sedes en transacción.
│   │   │   └── {career}             (path, int, req)        — ID de la carrera (whereNumber) + mismos campos del body que POST.
│   │   └── DELETE /admin/carreras/{career}          🟢 [auth + Admin (branch_id=null)] SoftDelete de carrera (desvincula career_module y branch_career sin afectar módulos compartidos).
│   │       └── {career}             (path, int, req)        — Bloquea únicamente si hay alumnos en student_careers (whereNumber).
│   │
│   ├── 📁 /admin/modulos (ModuleController — exclusivo Admin General / Nivel 4)
│   │   ├── GET  /admin/modulos/cursos-asignables    🟢 [auth + Admin (branch_id=null)] JSON prefiltrado de cursos asignables (excluye talleres y cursos de otros módulos).
│   │   │   ├── ?module_id           (query, int, opc)       — Si se envía, incluye también los cursos que ya pertenecen a ese módulo.
│   │   │   └── ↳ Recibe JSON: { courses[{id, name, duration_in_weeks, module_id}] }.
│   │   ├── POST /admin/modulos                      🟢 [auth + Admin (branch_id=null)] Crea módulo y vincula cursos en transacción.
│   │   │   ├── name                 (body, string, req)     — Nombre único entre módulos activos (max:255).
│   │   │   ├── description          (body, string, opc)     — Descripción/competencias (max:1000).
│   │   │   ├── duration_in_weeks    (body, int, req)        — Duración en semanas (1..52).
│   │   │   └── course_ids[]         (body, int[], opc)      — IDs de cursos activos (bloquea si alguno ya pertenece a otro módulo o si es taller libre).
│   │   ├── PUT  /admin/modulos/{module}             🟢 [auth + Admin (branch_id=null)] Actualiza módulo y sincroniza course_ids[] en transacción.
│   │   │   ├── {module}             (path, int, req)        — ID del módulo (whereNumber) + mismos campos del body que POST (bloquea robo de cursos y talleres).
│   │   │   └── 🟡 No recalcula careers.duration_in_weeks; cursos desasignados quedan con module_id=null.
│   │   └── DELETE /admin/modulos/{module}           🟢 [auth + Admin (branch_id=null)] SoftDelete (bloquea si tiene courses, careers o enrollments).
│   │       └── {module}             (path, int, req)        — ID del módulo (whereNumber).
│   │
│   └── 📁 /admin/talleres (WorkshopController — gestiona tabla courses; exclusivo Admin General / Nivel 4)
│       ├── POST /admin/talleres                     🟢 [auth + Admin (branch_id=null)] Crea curso modular o taller libre.
│       │   ├── name                 (body, string, req)     — Nombre único entre cursos/talleres activos (max:255).
│       │   ├── description          (body, string, opc)     — Temario/descripción (max:1000).
│       │   ├── duration_in_weeks    (body, int, req)        — Duración en semanas (1..52).
│       │   ├── module_id            (body, int|null, opc)   — ID de módulo activo (si is_workshop=true, se desvincula automáticamente a null).
│       │   └── is_workshop          (body, bool, opc)       — true=Taller libre (fuerza module_id=null) / false=Curso modular.
│       ├── PUT  /admin/talleres/{course}            🟢 [auth + Admin (branch_id=null)] Actualiza curso/taller ({course} whereNumber). Reasigna módulo directamente o desvincula si pasa a taller, bloqueando cambios de módulo/tipo si tiene aperturas vigentes o matrículas en curso.
│       └── DELETE /admin/talleres/{course}          🟢 [auth + Admin (branch_id=null)] SoftDelete (bloquea si tiene scheduledCourses; whereNumber).
│
├── 📁 /admin/cursos-aperturados (Aperturas y Horarios — ScheduledCourseController)
│   ├── POST /admin/cursos-aperturados               🟢 [auth + Admin o Coord de esa sede] Crea apertura (ScheduledCourse + CourseSchedule) en transacción.
│   │   ├── course_id        (body, int, req)        — ID del curso/taller activo (exists whereNull deleted_at).
│   │   ├── branch_id        (body, int, req)        — ID de la sede activa (exists whereNull deleted_at & is_active=true).
│   │   ├── classroom_id     (body, int, req)        — ID del aula activa perteneciente a branch_id; valida cruce de horario del aula en fechas/días/horas.
│   │   ├── teacher_id       (body, int|null, opc)   — ID del docente activo; valida cruce de horario del docente en todas las sedes.
│   │   ├── start_date       (body, date, req)       — Fecha de inicio (YYYY-MM-DD); end_date se calcula siempre en backend con course.duration_in_weeks.
│   │   ├── days[]           (body, enum[], req)     — 1 a 7 días distintos (DayOfWeek, min:1|max:7, distinct).
│   │   ├── start_time       (body, string, req)     — Hora inicio con formato estricto HH:MM o HH:MM:SS.
│   │   └── end_time         (body, string, req)     — Hora fin con formato estricto (> start_time).
│   ├── PUT  /admin/cursos-aperturados/{scheduledCourse}  🟡 [auth + Admin o Coord sede] Actualiza apertura y recrea horarios en DB::transaction().
│   │   ├── {scheduledCourse}(path, int, req)        — ID de la apertura (whereNumber) + mismos campos del body que POST (mismos checks de aula/docente).
│   │   ├── 🟢 Integridad: si ya tiene matrículas bloquea cambiar branch_id/course_id y bloquea pasar a un aula con menor aforo que las matrículas vigentes.
│   │   └── 🟣 UI pendiente: AperturasView.vue aún recorta days a 1 día al editar y bloquea el botón "Ingresar" para Secretaría.
│   └── DELETE /admin/cursos-aperturados/{scheduledCourse} 🟢 [auth + Admin o Coord sede] SoftDelete en transacción (bloquea si tiene enrollments, attendances u originAttendances; whereNumber).
│
├── 📁 /admin/matriculas (Matrículas e Inscripciones — ScheduledCourseController)
│   ├── GET  /admin/matriculas                       🟢 [auth + Staff] Vista principal de Alumnos, Matrículas y Aperturas (filtrada por sede).
│   │   ├── GET /admin/alumnos                       — Alias idéntico a /admin/matriculas (auth + Staff).
│   │   ├── ?tab             (query, string, opc)    — 'aperturas' abre AperturasView; cualquier otro valor abre MatriculasView.
│   │   └── 🟢 Seguridad y rendimiento: bloquea no-staff (403), filtra students y enrollments por sede permitida, devuelve notes reales y elimina N+1 en aulas/módulos.
│   ├── POST /admin/matriculas                       🟢 [auth + Jerarquía Sede: Secre (preinscrito/activo), Coord (+completado/convalidado/retirado), Admin (todos)] Matricula alumno en apertura dentro de DB::transaction().
│   │   ├── scheduled_course_id  (body, int, req)    — ID de apertura activa (validado ANTES de buscar; verifica aforo máximo del aula para activo/preinscrito).
│   │   ├── student_document     (body, str, req)    — Documento del alumno (max:20).
│   │   ├── document_type        (body, enum, opc)   — DocumentType (dni | ce | pasaporte | ruc; default: dni).
│   │   ├── first_name / paternal_surname / maternal_surname (body, str, cond) — Nombres/apellidos si alumno es nuevo (o alternativo student_full_name).
│   │   ├── birth_date/phone/email (body, opc)       — Contacto del alumno.
│   │   ├── has_guardian + guardian_* (body, opc)    — Vincula apoderado en users SIN sobreescribir usuarios existentes ni crear fila falsa en students.
│   │   ├── enrollment_date      (body, date, opc)   — Fecha de matrícula (default: hoy Lima).
│   │   ├── status               (body, enum, opc)   — EnrollmentStatus (default: activo; restringido por cargo).
│   │   ├── notes                (body, str, opc)    — Observaciones persistidas en enrollments.notes (max:1000).
│   │   ├── 🟢 student_career_id (AUTO-VINCULADO)    — Si el alumno tiene admisión activa/en_reserva en una carrera con el módulo del curso, se vincula automáticamente.
│   │   └── 🟢 Re-matrícula limpia: si el alumno estaba retirado/anulado en esa apertura, reactiva el registro existente sin Error 500 SQL.
│   ├── PUT  /admin/matriculas/{enrollment}/status   🟢 [auth + Jerarquía Sede: Secre (preinscrito/activo), Coord (+completado/convalidado/retirado), Admin (+anulado)] Cambia estado y observaciones de matrícula.
│   │   ├── {enrollment}         (path, int, req)    — ID de la matrícula (whereNumber). Resuelve branch_id con withTrashed() (sin bypass si $branchId=null).
│   │   ├── status               (body, enum, req)   — preinscrito | activo | completado | convalidado | retirado | anulado (valida aforo al reactivar vacante).
│   │   └── notes                (body, str, opc)    — Observaciones guardadas en enrollments.notes.
│   └── DELETE /admin/matriculas/{enrollment}        🟢 [auth + SOLO Admin General (Nivel 4)] SoftDelete de matrícula.
│       └── {enrollment}         (path, int, req)    — ID de la matrícula (whereNumber). Bloquea si el alumno ya tiene asistencias registradas en ese curso.
│
├── 📁 /admin/alumnos (Alumnos — ScheduledCourseController)
│   ├── GET  /admin/alumnos/buscar-dni               🟢 [auth + Staff (Nivel 1–4) + throttle:60,1] Búsqueda JSON de solo lectura por documento (NUNCA muta la BD).
│   │   ├── ?document            (query, str, req)   — Documento a buscar (len ≥ 6).
│   │   ├── ?scheduled_course_id (query, int, opc)   — Verifica si ya está matriculado en esa apertura.
│   │   └── ↳ Recibe JSON: { found, document, document_type, full_name, first_name, paternal_surname, maternal_surname, birth_date, phone, email, guardian:{...}|null, already_enrolled, enrolled_course_ids[] }.
│   ├── POST /admin/alumnos                          🟢 [auth + Nivel 2+ (Secre / Coord / Admin)] Registra alumno y apoderado opcional en DB::transaction().
│   │   ├── first_name / paternal_surname / maternal_surname (body, str) — Nombres y apellidos (max:100).
│   │   ├── document_type        (body, enum, opc)   — DocumentType (dni | ce | pasaporte | ruc; default: dni).
│   │   ├── document             (body, str, req)    — 8 dígitos si es DNI; max:20 para otros documentos (verifica withTrashed para evitar 500).
│   │   ├── birth_date / phone / email (body, opc)   — Datos de contacto.
│   │   └── has_guardian + guardian_* (body, opc)    — Prevalidado antes de escribir (sin User huérfano); vincula en users sin sobreescribir ni crear fila falsa en students.
│   ├── PUT  /admin/alumnos/{student}                🟢 [auth + Nivel 2+ (Secre / Coord / Admin) + alcance de sede] Edita alumno y apoderado en DB::transaction().
│   │   ├── {student}            (path, int, req)    — ID del alumno (whereNumber; bloquea IDOR entre sedes con 403).
│   │   └── ↳ Mismos campos del body que POST /admin/alumnos; sincroniza username est_<doc> si cambia el documento y protege usuarios existentes como apoderado.
│   ├── 🔵 GET    /admin/alumnos/{student}           [PENDIENTE] Ficha individual (evitar cargar toda la BD en /admin/matriculas).
│   └── 🔵 DELETE /admin/alumnos/{student}           [PENDIENTE] Baja lógica de alumno.
│
├── 📁 /admin/asistencias (Vista Asistencias — AttendanceController@page)
│   └── GET  /admin/asistencias                      🟢 [auth + Staff (Nivel 1–4)] Renderiza Admin/Asistencias.vue con sedes activas filtradas por alcance territorial (`branches[{id,name,code}]`).
│       └── 🟣 UI pendiente: conectar AsistenciasView.vue con los endpoints JSON `/api/admin/asistencias/*` y corregir link Sidebar a `/admin/matriculas?tab=aperturas`.
│
├── 📁 /api/admin/sedes (API JSON Sedes — routes/api.php + Api\Admin\BranchController + BranchResource)
│   ├── GET    /api/admin/sedes                      🟢 [auth + Staff (Nivel 1–4) + sede] Lista sedes con `classrooms_count` y `total_capacity` en SQL (`?search`, `?include_inactive=1` solo Admin con `restorable_classrooms_count`).
│   ├── GET    /api/admin/sedes/{branch}             🟢 [auth + Staff sede o Admin] Detalle de sede + sus `classrooms[]` con `schedules_count` (`whereNumber`).
│   ├── POST   /api/admin/sedes                      🟢 [auth + SOLO Admin General (Nivel 4)] Crea sede activa (`name`/`code` únicos entre activas; autogenera `code` con fallback `SED`). Devuelve `201`.
│   ├── PUT    /api/admin/sedes/{branch}             🟢 [auth + Admin o Coord de esa sede] Admin edita `name, code, address, phone`; Coord solo `address, phone`.
│   ├── DELETE /api/admin/sedes/{branch}             🟢 [auth + SOLO Admin General (Nivel 4)] Baja lógica + cascada de aulas (`deleted_with_branch=true`) en `DB::transaction()` con las 5 validaciones de bloqueo (`422`).
│   └── PATCH  /api/admin/sedes/{branch}/reactivar   🟢 [auth + SOLO Admin General (Nivel 4)] Reactiva sede (`withTrashed`) y restaura únicamente aulas con `deleted_with_branch=true`.
│
├── 📁 /api/admin/aulas (API JSON Aulas — routes/api.php + Api\Admin\ClassroomController + ClassroomResource)
│   ├── GET    /api/admin/aulas                      🟢 [auth + Staff (Nivel 1–4) + sede] Lista aulas activas con `branch_name` y `schedules_count` (`?branch_id`, `?search`, `?per_page`).
│   ├── GET    /api/admin/aulas/{classroom}          🟢 [auth + Staff sede o Admin] Detalle de un aula (`whereNumber`).
│   ├── GET    /api/admin/aulas/{classroom}/horarios 🟢 [auth + Staff sede o Admin] Horarios programados del aula (excluye aperturas eliminadas; estado `programado`/`en_curso`/`finalizado`).
│   ├── POST   /api/admin/aulas                      🟢 [auth + Admin o Coord de sede] Crea aula (`name` único por sede entre activas, `capacity: 1..500`). Devuelve `201`.
│   ├── PUT    /api/admin/aulas/{classroom}          🟢 [auth + Admin / Coord sede / Secre sede] Admin: `name, capacity, branch_id` (bloquea transferencia con horarios); Coord: `name, capacity`; Secre: solo `capacity`.
│   └── DELETE /api/admin/aulas/{classroom}          🟢 [auth + Admin o Coord de sede] SoftDelete si no tiene `courseSchedules` (`422` si tiene).
│
├── 📁 /api/admin/carreras (API JSON Carreras — routes/api.php + Api\Admin\CareerController + CareerResource)
│   ├── GET    /api/admin/carreras                   🟢 [auth + Staff (Nivel 1–4)] Lista carreras con módulos, sedes activas y `students_count` (`?branch_id`, `?search`, `?per_page`).
│   ├── GET    /api/admin/carreras/modulos-asignables 🟢 [auth + SOLO Admin (Nivel 4)] Módulos activos asignables (`?career_id`, permite módulos compartidos).
│   ├── GET    /api/admin/carreras/{career}          🟢 [auth + Staff (Nivel 1–4)] Detalle de carrera con módulos ordenados (`whereNumber`).
│   ├── POST   /api/admin/carreras                   🟢 [auth + SOLO Admin (Nivel 4)] Crea carrera + pivotes en transacción (auto-suma `duration_in_weeks` si se omite). Devuelve `201`.
│   ├── PUT    /api/admin/carreras/{career}          🟢 [auth + SOLO Admin (Nivel 4)] Actualiza carrera y sincroniza `modules`/`branches`.
│   └── DELETE /api/admin/carreras/{career}          🟢 [auth + SOLO Admin (Nivel 4)] SoftDelete + detach pivotes sin afectar módulos compartidos (bloquea `422` si tiene `student_careers`).
│
├── 📁 /api/admin/modulos (API JSON Módulos — routes/api.php + Api\Admin\ModuleController + ModuleResource)
│   ├── GET    /api/admin/modulos                    🟢 [auth + Staff (Nivel 1–4)] Lista módulos con carreras, cursos y conteos (`?career_id`, `?search`, `?per_page`).
│   ├── GET    /api/admin/modulos/cursos-asignables  🟢 [auth + SOLO Admin (Nivel 4)] Cursos no-taller asignables (`?module_id`).
│   ├── GET    /api/admin/modulos/{module}           🟢 [auth + Staff (Nivel 1–4)] Detalle del módulo (`whereNumber`).
│   ├── POST   /api/admin/modulos                    🟢 [auth + SOLO Admin (Nivel 4)] Crea módulo y vincula `course_ids[]` (bloquea talleres y robo de cursos con `422`). Devuelve `201`.
│   ├── PUT    /api/admin/modulos/{module}           🟢 [auth + SOLO Admin (Nivel 4)] Actualiza módulo y sincroniza `course_ids[]` en transacción.
│   └── DELETE /api/admin/modulos/{module}           🟢 [auth + SOLO Admin (Nivel 4)] SoftDelete si no tiene cursos, carreras o matrículas (`422`).
│
├── 📁 /api/admin/talleres (API JSON Cursos y Talleres — routes/api.php + Api\Admin\WorkshopController + CourseResource)
│   ├── GET    /api/admin/talleres                   🟢 [auth + Staff (Nivel 1–4)] Lista cursos y talleres (`?is_workshop`, `?module_id`, `?unassigned=1`, `?search`, `?per_page`).
│   ├── GET    /api/admin/talleres/{course}          🟢 [auth + Staff (Nivel 1–4)] Detalle con `module_name` y `scheduled_courses_count` (`whereNumber`).
│   ├── POST   /api/admin/talleres                   🟢 [auth + SOLO Admin (Nivel 4)] Crea curso o taller (`is_workshop=true` fuerza `module_id=null`). Devuelve `201`.
│   ├── PUT    /api/admin/talleres/{course}          🟢 [auth + SOLO Admin (Nivel 4)] Reasigna módulo o cambia tipo directamente; bloquea (`422`) cambios estructurales si hay aperturas vigentes o matrículas en curso.
│   └── DELETE /api/admin/talleres/{course}          🟢 [auth + SOLO Admin (Nivel 4)] SoftDelete si no tiene `scheduled_courses` (`422`).
│
├── 📁 /api/admin/cursos-aperturados (API JSON Aperturas — routes/api.php + Api\Admin\ScheduledCourseController + ScheduledCourseResource)
│   ├── GET    /api/admin/cursos-aperturados         🟢 [auth + Staff (Nivel 1–4) + sede] Lista aperturas (`?branch_id`, `?course_id`, `?teacher_id`, `?status=vigente|programado|finalizado`, `?search`, `?per_page`).
│   ├── GET    /api/admin/cursos-aperturados/{scheduledCourse} 🟢 [auth + Staff sede o Admin] Detalle con horarios, aula, docente y `active_enrollments_count` (`whereNumber`).
│   ├── POST   /api/admin/cursos-aperturados         🟢 [auth + Admin o Coord sede] Crea apertura multi-día en `DB::transaction()` (`end_date` automático, valida choques de aula y docente cross-branch). Devuelve `201`.
│   ├── PUT    /api/admin/cursos-aperturados/{scheduledCourse} 🟢 [auth + Admin o Coord sede] Actualiza apertura/horarios; bloquea cambio de sede/curso o reducción de aforo por debajo de matrículas activas (`422`).
│   └── DELETE /api/admin/cursos-aperturados/{scheduledCourse} 🟢 [auth + Admin o Coord sede] SoftDelete si no tiene `enrollments`, `attendances` u `originAttendances` (`422`).
│
├── 📁 /api/admin/matriculas (API JSON Matrículas — routes/api.php + Api\Admin\EnrollmentController + EnrollmentResource)
│   ├── GET    /api/admin/matriculas                 🟢 [auth + Staff (Nivel 1–4) + sede] Lista matrículas (`?branch_id`, `?scheduled_course_id`, `?student_id`, `?status`, `?search`, `?per_page`).
│   ├── GET    /api/admin/matriculas/{enrollment}    🟢 [auth + Staff sede o Admin] Detalle de matrícula con alumno, apoderado y `notes` (`whereNumber`).
│   ├── POST   /api/admin/matriculas                 🟢 [auth + Jerarquía Sede (Secre/Coord/Admin)] Matricula por `student_id` o `student_document`, valida aforo, auto-vincula `student_career_id`, protege apoderado y reactiva tras retiro/anulación (`201`/`200`).
│   ├── PUT    /api/admin/matriculas/{enrollment}/status 🟢 [auth + Jerarquía Sede] Cambia `status` y `notes` (valida aforo al reactivar vacante).
│   └── DELETE /api/admin/matriculas/{enrollment}    🟢 [auth + SOLO Admin (Nivel 4)] SoftDelete bloqueando (`422`) si existen asistencias del alumno en ese curso.
│
├── 📁 /api/admin/alumnos (API JSON Alumnos — routes/api.php + Api\Admin\StudentController + StudentResource)
│   ├── GET    /api/admin/alumnos                    🟢 [auth + Staff (Nivel 1–4) + sede] Lista alumnos filtrados por sede (`?branch_id`, `?search`, `?per_page`).
│   ├── GET    /api/admin/alumnos/buscar-dni         🟢 [auth + Staff (Nivel 1–4) + throttle:60,1] Búsqueda de solo lectura (NUNCA muta BD).
│   ├── GET    /api/admin/alumnos/{student}          🟢 [auth + Staff sede o Admin] Ficha individual completa con apoderado, `student_careers` y `enrollments` (anti-IDOR `403`).
│   ├── POST   /api/admin/alumnos                    🟢 [auth + Nivel 2+ (Secre/Coord/Admin)] Registra alumno y apoderado en `DB::transaction()` sin huérfanos ni sobreescritura de `users`. Devuelve `201`.
│   ├── PUT    /api/admin/alumnos/{student}          🟢 [auth + Nivel 2+ + anti-IDOR sede] Edita alumno y apoderado; sincroniza `est_<doc>` si era autogenerado.
│   └── DELETE /api/admin/alumnos/{student}          🟢 [auth + Coord sede o Admin (Nivel 3–4)] Baja lógica solo de `Student` (bloquea `422` si tiene matrículas vigentes o carreras activas/en reserva).
│
├── 📁 /api/admin/asistencias (API JSON Asistencias — routes/api.php + ForceJsonResponse + Api\Admin\AttendanceController + JsonResources)
│   ├── GET  /api/admin/asistencias/sesiones         🟢 [auth + Staff (Nivel 1–4) + alcance de sede] Lista sesiones activas para una fecha con resumen y nómina ligera (`AttendanceSessionResource`).
│   │   ├── ?date                (query, date, opc)  — Fecha YYYY-MM-DD (default: hoy America/Lima).
│   │   ├── ?branch_id           (query, int, opc)   — Sede activa (Admin libre; personal de sede bloqueado con 403 si solicita otra sede).
│   │   ├── ?status              (query, str, opc)   — `all` | `en_curso` | `hoy` (default: `all`).
│   │   ├── ?search              (query, str, opc)   — Filtro case-insensitive por curso, módulo, docente o aula (max:120).
│   │   └── ↳ Recibe JSON: `{ date, data: [{ id, course_id, course_name, career_name, module_name, branch_id, branch_name, classroom_id, classroom_name, teacher_name, date, day_of_week, start_time, end_time, time_range, is_currently_active, is_today, is_past, summary:{total,presente,tardanza,falta,justificado}, students:[...] }] }`.
│   ├── GET  /api/admin/asistencias/sesiones/{scheduledCourse} 🟢 [auth + Staff sede o Admin] Detalle y nómina de una sesión en una fecha (`whereNumber`).
│   │   ├── {scheduledCourse}    (path, int, req)    — ID de la apertura.
│   │   ├── ?date                (query, date, opc)  — Fecha YYYY-MM-DD (default: hoy Lima).
│   │   └── ↳ Recibe JSON: `{ date, data: AttendanceSessionResource }` (incluye alumnos matriculados y asistencias cruzadas).
│   ├── GET  /api/admin/asistencias/buscar-dni       🟢 [auth + Staff (Nivel 1–4) + throttle:60,1] Búsqueda JSON de solo lectura por documento (`AttendanceStudentLookupResource`).
│   │   ├── ?document            (query, str, req)   — Documento del estudiante (min:6, max:20).
│   │   ├── ?date                (query, date, opc)  — Fecha YYYY-MM-DD (default: hoy Lima).
│   │   └── ↳ Recibe JSON: `{ found, date, data: { student_id, document, document_type, full_name, enrollments:[...], attendances_on_date:[...] } | null }`.
│   ├── POST /api/admin/asistencias                  🟢 [auth + Staff sede destino o Admin] Registra (`201`) o actualiza (`200`) asistencia individual, tardanza, asistencia cruzada o regularización de fecha pasada.
│   │   ├── scheduled_course_id  (body, int, req)    — Apertura destino activa (debe pertenecer a la sede del staff).
│   │   ├── student_id           (body, int, req)    — Estudiante activo.
│   │   ├── date                 (body, date, opc)   — YYYY-MM-DD ≤ hoy Lima (default: hoy Lima).
│   │   ├── status               (body, enum, req)   — `presente` | `tardanza` | `falta` | `justificado`.
│   │   ├── origin_scheduled_course_id (body, int, cond) — Requerido si el alumno no está matriculado en destino (puede pertenecer a otro turno o sede).
│   │   ├── notes                (body, str, opc)    — Observaciones (max:500).
│   │   └── ↳ Recibe JSON: `{ message, data: AttendanceResource }` (HTTP 201 si crea, 200 si actualiza; persiste `registered_at` y `registered_by`).
│   ├── POST /api/admin/asistencias/nomina           🟢 [auth + Staff sede destino o Admin] Guarda pase de lista en lote dentro de `DB::transaction()`.
│   │   ├── scheduled_course_id  (body, int, req)    — Apertura destino activa.
│   │   ├── date                 (body, date, opc)   — YYYY-MM-DD ≤ hoy Lima (default: hoy Lima).
│   │   ├── entries[]            (body, array, req)  — Lista (`min:1`) de `{ student_id (distinct), status, origin_scheduled_course_id?, notes? }`.
│   │   └── ↳ Recibe JSON: `{ message, saved_count, data: AttendanceResource[] }`.
│   └── PUT  /api/admin/asistencias/{attendance}     🟢 [auth + Staff sede o Admin] Actualiza estado y notas de una asistencia registrada (`whereNumber`).
│       ├── {attendance}         (path, int, req)    — ID de la asistencia.
│       ├── status               (body, enum, req)   — `presente` | `tardanza` | `falta` | `justificado`.
│       ├── notes                (body, str, opc)    — Observaciones (max:500).
│       └── ↳ Recibe JSON: `{ message, data: AttendanceResource }`.
│
└── 📁 /api/admin/docentes (API JSON Docentes — routes/api.php + ForceJsonResponse + Api\Admin\TeacherController + TeacherResource)
    ├── GET    /api/admin/docentes                   🟢 [auth + Staff (Nivel 1–4)] Lista docentes con `select()`/`with()`/`withCount()` (`TeacherResource`).
    │   ├── ?search              (query, str, opc)   — Filtro case-insensitive por nombre, apellidos, documento, correo o especialidad (max:120).
    │   ├── ?include_inactive    (query, bool, Admin)— Solo Admin General: incluye docentes dados de baja (`withTrashed`).
    │   ├── ?per_page            (query, int, opc)   — Paginación opcional (1..100); devuelve `{ data, meta }` o `{ data }` si se omite.
    │   └── ↳ Recibe JSON: `{ data: [{ id, user_id, first_name, paternal_surname, maternal_surname, full_name, document_type, document, birth_date, email, phone, username, specialty, is_active, deleted_at, active_courses_count }] }`.
    ├── GET    /api/admin/docentes/{teacher}         🟢 [auth + Staff (Nivel 1–4)] Detalle de docente y sus aperturas/horarios asignados (`whereNumber`).
    │   └── ↳ Recibe JSON: `{ data: TeacherResource + scheduled_courses[{id,branch_id,branch_name,course_id,course_name,start_date,end_date,schedules:[...]}] }`.
    ├── POST   /api/admin/docentes                   🟢 [auth + Coord o Admin (Nivel 3–4)] Crea docente (`User` + `Teacher`) en `DB::transaction()` o vincula el rol docente a un `User` existente por documento sin sobreescribir credenciales.
    │   ├── document_type / document (body, req)     — `dni` (8 dígitos) | `ce` | `pasaporte` | `ruc` (max:20).
    │   ├── first_name / paternal_surname (body, cond) — Requeridos si es usuario nuevo; opcionales si vincula `User` existente.
    │   ├── maternal_surname / birth_date / email / phone / specialty (body, opc) — Datos personales y especialidad (max:500).
    │   ├── username / password  (body, opc)         — Si se omiten en usuario nuevo: `doc_<documento>` y password inicial = documento.
    │   └── ↳ Recibe JSON (HTTP 201): `{ message, linked_existing_user, data: TeacherResource }`.
    ├── PUT    /api/admin/docentes/{teacher}         🟢 [auth + Coord o Admin (Nivel 3–4)] Edita perfil del docente en `DB::transaction()` (`whereNumber`). Anti-escalamiento: Coord recibe `403` si intenta editar a un docente que también es Admin General.
    │   └── ↳ Sincroniza `username` autogenerado `doc_<doc>` si cambia el documento; valida unicidad en `users` incluyendo `withTrashed`.
    ├── DELETE /api/admin/docentes/{teacher}         🟢 [auth + SOLO Admin General (Nivel 4)] Baja lógica solo del perfil `Teacher` (preserva `User` y otros roles). Bloquea (`422`) si tiene cursos vigentes o futuros (`end_date >= hoy Lima`).
    └── PATCH  /api/admin/docentes/{teacher}/reactivar 🟢 [auth + SOLO Admin General (Nivel 4)] Reactiva un docente dado de baja (`withTrashed`, `whereNumber`). Bloquea (`422`) si ya está activo o si su `User` está desactivado.

├── 📁 /api/admin/student-careers (API JSON Admisiones a Carreras — routes/api.php + Api\Admin\StudentCareerController + StudentCareerResource)
│   ├── GET    /api/admin/student-careers            🟢 [auth + Staff (Nivel 1–4) + alcance de sede] Lista expedientes con `select()`/`with()`/`withCount('enrollments')`.
│   │   ├── ?branch_id / ?career_id / ?student_id / ?status (query, opc) — Filtros de expediente (personal de sede limitado a su sede; 403 otra sede).
│   │   ├── ?search / ?per_page  (query, opc)        — Búsqueda por alumno (DNI/nombre) o carrera; paginación opcional (`1..100`).
│   │   └── ↳ Recibe JSON: `{ data: [{ id, student_id, student_name, student_document, student_document_type, career_id, career_name, career_duration_in_weeks, branch_id, branch_name, admission_date, status, status_label, enrollments_count }] }`.
│   ├── GET    /api/admin/student-careers/{studentCareer} 🟢 [auth + Staff sede o Admin] Detalle del expediente + **progreso curricular real** (`progress: total_modules, completed_modules, total_courses, completed_courses, in_progress_courses, pending_courses, completion_percentage, modules[]`) y `enrollments[]` (`whereNumber`).
│   ├── POST   /api/admin/student-careers            🟢 [auth + Secre / Coord / Admin (Nivel 2–4) + sede] Admite alumno a carrera verificando oferta en sede (`branch_career`) y jerarquía de estado. Si estaba `retirado`, reactiva (`200`, `reactivated: true`); si es nuevo crea (`201`).
│   │   ├── student_id / career_id (body, int, req)  — Estudiante y carrera activos (carrera debe estar habilitada en `branch_id`).
│   │   ├── branch_id            (body, int, cond)   — Requerido para Admin; default sede del staff para Secre/Coord (`403` otra sede).
│   │   ├── admission_date       (body, date, opc)   — YYYY-MM-DD ≤ hoy Lima (default: hoy Lima).
│   │   └── status               (body, enum, opc)   — `activo` | `en_reserva` (Secre); +`retirado` | `egresado` (Coord); +`titulado` (Admin).
│   ├── PUT    /api/admin/student-careers/{studentCareer} 🟢 [auth + Jerarquía Nivel 2–4 + sede] Cambia `status`, `admission_date` o traslada `branch_id` (traslado exclusivo Admin, validando `branch_career`). Impide a roles inferiores alterar expedientes en estado superior (`egresado`/`titulado`).
│   └── DELETE /api/admin/student-careers/{studentCareer} 🟢 [auth + SOLO Admin General (Nivel 4)] SoftDelete de admisión (bloquea con `422` si tiene `enrollments` vinculados; índice único parcial `uq_student_career WHERE deleted_at IS NULL` permite re-admisión limpia).
│
├── 📁 /api/admin/staff (API JSON Personal Administrativo — routes/api.php + Api\Admin\StaffController + StaffResource + StaffPosition)
│   ├── GET    /api/admin/staff                      🟢 [auth + SOLO Admin General (Nivel 4)] Lista personal administrativo con `select()`/`with()` (`StaffResource`).
│   │   ├── ?branch_id / ?position (query, opc)      — Filtros por sede y cargo (`admin` | `coord` | `secre` | `recep`).
│   │   ├── ?search / ?include_inactive / ?per_page  — Búsqueda por nombre/DNI/correo/username, inactivos (`withTrashed`) y paginación opcional (`1..100`).
│   │   └── ↳ Recibe JSON: `{ data: [{ id, user_id, first_name, paternal_surname, maternal_surname, full_name, document_type, document, birth_date, email, phone, username, position, position_label, level, is_global, branch_id, branch_name, is_active, deleted_at }] }`.
│   ├── GET    /api/admin/staff/{staff}              🟢 [auth + SOLO Admin General (Nivel 4)] Detalle de personal administrativo incluyendo roles paralelos activos (`is_teacher`, `is_student`, `whereNumber`).
│   ├── POST   /api/admin/staff                      🟢 [auth + SOLO Admin General (Nivel 4)] Crea `User` + `Staff` en `DB::transaction()` (autogenera `stf_<doc>` y password = documento si se omiten) o vincula rol staff a `User` existente sin sobreescribir credenciales. Invariante: `admin` fuerza `branch_id=null`; `coord`/`secre`/`recep` exigen `branch_id` de sede activa.
│   ├── PUT    /api/admin/staff/{staff}              🟢 [auth + SOLO Admin General (Nivel 4)] Edita cargo, sede, datos personales y credenciales opcionales (`whereNumber`). Anti-lockout: bloquea (`422`) auto-degradación de Admin y degradar al último Admin General activo.
│   ├── DELETE /api/admin/staff/{staff}              🟢 [auth + SOLO Admin General (Nivel 4)] Baja lógica solo del perfil `Staff` (preserva `User` y otros roles). Bloquea (`422`) auto-eliminación y baja del último Admin General activo.
│   └── PATCH  /api/admin/staff/{staff}/reactivar    🟢 [auth + SOLO Admin General (Nivel 4)] Reactiva un perfil staff dado de baja (`withTrashed`, `whereNumber`); si la sede previa ya no está activa permite reasignar `branch_id` activo en el body.
│
├── 📁 /api/admin/kpi (API JSON Resumen & KPIs — routes/api.php + Api\SummaryKpiController + SummaryKpiResource)
│   └── GET    /api/admin/kpi                        🟢 [auth + Staff (Nivel 1–4) + alcance de sede] Getter único plano clave-valor con agregados SQL reales (el frontend decide qué tarjetas mostrar).
│       ├── ?branch_id           (query, int, opc)   — Sede activa (Admin libre o global; personal de sede bloqueado con `403` si pide otra sede).
│       ├── ?date                (query, date, opc)  — Fecha YYYY-MM-DD para métricas de sesiones/asistencias del día (default: hoy America/Lima).
│       └── ↳ Recibe JSON plano clave-valor: `{ date, branch_id, active_branches, active_classrooms, total_classroom_capacity, active_careers, active_modules, active_courses, active_workshops, active_scheduled_courses, upcoming_scheduled_courses, active_enrollments, pre_enrollments, completed_enrollments, occupancy_percentage, total_students, active_student_careers, reserved_student_careers, graduated_student_careers, active_teachers, active_staff, today_attendances_total, today_attendances_present, today_attendances_late, today_attendances_absent, today_attendances_justified, today_cross_attendances, today_attendance_rate }`.
│
└── 📁 /api/perfil (API JSON Perfil y Contraseña — routes/api.php + Api\ProfileController + ProfileResource)
    ├── GET    /api/perfil                           🟢 [auth — cualquier usuario: Staff/Docente/Alumno/Apoderado] Devuelve datos del usuario autenticado y sus roles activos (`roles`, `staff`, `teacher`, `student`) en una consulta con `select()`/`with()`.
    ├── PUT    /api/perfil                           🟢 [auth — solo cuenta propia] Actualiza únicamente `email`, `phone` y `birth_date` (ignora identidad legal, `username` y roles).
    └── PUT    /api/perfil/password                  🟢 [auth + throttle:10,1] Cambia contraseña validando `current_password`, `password` (`min:8`, `confirmed`, `different:current_password`).
```

---

## 📁 Módulos y Rutas Pendientes (Tablas ya existentes en BD sin CRUD)

```text
🚧 ENDPOINTS FALTANTES DETECTADOS EN ESQUEMA DE BD Y ROLES_Y_PERMISOS.md
│
└── 📁 /docente/* y /estudiante/* (Portales por rol)
    ├── 🔵 GET    /docente/*                         [Docente] Mis cursos dictados y toma de asistencia propia.
    └── 🔵 GET    /estudiante/*                      [Estudiante/Apoderado] Consulta de horario, matrícula y asistencias.
```
