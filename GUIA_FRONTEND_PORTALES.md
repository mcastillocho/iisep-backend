# Guía de Integración Frontend — Portales Docente, Estudiante y Apoderado

Este documento sirve como referencia rápida para el desarrollo frontend de los portales de **Docente** (`/api/docente/*`), **Estudiante** (`/api/estudiante/*`), **Apoderado** (`/api/apoderado/*`) y el catálogo de **Cursos Disponibles** (`/api/cursos-disponibles`).

---

## 1. Autenticación y Detección de Portales (Multi-Rol)

Un mismo usuario (`users`) puede tener **múltiples roles simultáneamente** (por ejemplo: ser **estudiante** y a la vez **apoderado** de su hermano menor, o ser **docente** y **staff**).

Al iniciar sesión (`POST /api/auth/login`) o consultar el perfil (`GET /api/perfil`), el backend devuelve el arreglo `roles` y las banderas exactas que el frontend debe usar para construir la navegación:

```json
{
  "data": {
    "id": 15,
    "full_name": "Andrea Ramos",
    "roles": ["student", "guardian"],
    "staff": null,
    "teacher": null,
    "student": {
      "id": 8,
      "guardian_id": null,
      "can_self_enroll": true
    },
    "guardian": {
      "represented_students_count": 1,
      "guardian_enrollments_count": 2
    }
  }
}
```

### Reglas de navegación en UI
- `roles.includes('staff')` → mostrar acceso a `/admin` (usa `/api/admin/*`).
- `roles.includes('teacher')` → mostrar acceso al **Portal Docente** (usa `/api/docente/*`).
- `roles.includes('student')` → mostrar acceso al **Portal Estudiante** (usa `/api/estudiante/*`).
  - Si `student.can_self_enroll === true` (sin apoderado asignado): habilitar botón **"Matricularme en un curso"** y edición/anulación de preinscripciones propias.
  - Si `student.can_self_enroll === false` (tiene apoderado asignado, ej. menor de edad): mostrar modo **solo consulta** (cursos, horarios y asistencias) e indicar que las matrículas las gestiona su apoderado.
- `roles.includes('guardian')` → mostrar acceso al **Portal Apoderado** (usa `/api/apoderado/*`).

> **Autenticación Sanctum (híbrida):**
> - **Modo Web / SPA (mismo dominio o subdominio en `SANCTUM_STATEFUL_DOMAINS`):** enviar `POST /api/auth/login` con `{ login, password, remember? }` (sin `device_name`). Si la SPA corre en otro puerto/subdominio, primero llamar a `GET /sanctum/csrf-cookie` con `credentials: 'include'`. En este repo, `resources/js/lib/api.ts` ya gestiona `Accept: application/json` y `X-XSRF-TOKEN`.
> - **Modo Token Bearer (app móvil, Postman o frontend en dominio distinto):** enviar `POST /api/auth/login` con `{ login, password, device_name: "mi-app-web" }`. La respuesta incluirá `token` y `token_type: "Bearer"`. En cada petición posterior enviar `Authorization: Bearer <token>` (sin cookies ni CSRF). `POST /api/auth/logout` revoca únicamente el token de ese dispositivo.

---

## 2. Oferta Abierta para Preinscripción (`/api/cursos-disponibles`)

Usado tanto por el **Portal Estudiante** (cuando `can_self_enroll === true`) como por el **Portal Apoderado** (cuando el representado tiene `can_enroll === true`).

### `GET /api/cursos-disponibles`
- **Acceso:** cualquier usuario autenticado (`auth`). Solo devuelve cursos en sedes activas que aún no han finalizado (`end_date >= hoy`).
- **Query params opcionales:**
  - `branch_id` (int) — filtrar por sede activa
  - `course_id` (int) — filtrar por curso/taller
  - `module_id` (int) — filtrar por módulo
  - `is_workshop` (bool `0|1`) — `1` solo talleres, `0` solo cursos de carrera
  - `only_with_seats` (bool `0|1`) — `1` oculta cursos con aforo lleno
  - `search` (string) — busca por curso, módulo, sede o docente
  - `per_page` (int `1..100`) — activa paginación (`meta`)
- **Respuesta `200`:**
```json
{
  "data": [
    {
      "id": 12,
      "branch_id": 1,
      "branch_name": "Sede Comas",
      "course_id": 4,
      "course_name": "Corte Básico",
      "module_id": 2,
      "module_name": "Corte y Peinado",
      "is_workshop": false,
      "teacher_id": 3,
      "teacher_name": "Carlos Mendoza",
      "classroom_id": 5,
      "classroom_name": "Taller 1",
      "capacity": 20,
      "start_date": "2026-11-20",
      "end_date": "2026-12-20",
      "active_enrollments_count": 14,
      "status": "vigente",
      "available_seats": 6,
      "is_full": false,
      "schedules": [
        {
          "id": 31,
          "classroom_id": 5,
          "classroom_name": "Taller 1",
          "day_of_week": "lunes",
          "day_label": "Lunes",
          "start_time": "09:00",
          "end_time": "12:00"
        }
      ]
    }
  ]
}
```
- **Tip UI:** deshabilitar el botón de preinscripción cuando `is_full === true`.

---

## 3. Portal Estudiante (`/api/estudiante/*`)

Requiere usuario autenticado con perfil `Student` activo (`403` si no es estudiante).

| Método | Ruta | Quién puede usarlo | Descripción |
| :--- | :--- | :--- | :--- |
| `GET` | `/api/estudiante/cursos` | Todo estudiante | Lista matrículas propias con horarios, `can_modify` y `attendance_summary`. |
| `GET` | `/api/estudiante/cursos/{enrollment}` | Todo estudiante (solo propio) | Detalle de 1 matrícula + historial cronológico `attendances[]` de ese curso. |
| `GET` | `/api/estudiante/asistencias` | Todo estudiante | Historial global de asistencias con `summary` agregado y filtros. |
| `POST` | `/api/estudiante/matriculas` | **Solo sin apoderado** (`guardian_id === null`) | Crea/reactiva matrícula en estado **`preinscrito`**. |
| `PUT` | `/api/estudiante/matriculas/{enrollment}` | **Solo sin apoderado** y matrícula propia sin apoderado | Cambia `scheduled_course_id` y/o `notes` mientras esté en **`preinscrito`**. |
| `DELETE` | `/api/estudiante/matriculas/{enrollment}` | **Solo sin apoderado** y matrícula propia sin apoderado | Anula (`status = anulado`) una **`preinscrito`** sin asistencias, liberando cupo. |

### Detalles de parámetros y respuestas

1. **`GET /api/estudiante/cursos`**
   - Query params: `?status=preinscrito|activo|completado|convalidado|retirado|anulado`, `?search=...`, `?per_page=...`.
   - Devuelve `{ can_self_enroll: boolean, data: PortalEnrollment[], meta? }`.
   - Cada elemento incluye:
     - `can_modify`: `true` únicamente si el estudiante **no** tiene apoderado, la matrícula **no** tiene apoderado y `status === "preinscrito"`.
     - `attendance_summary`: `{ total, presente, tardanza, falta, justificado }`.
     - `schedules[]`: días, horas y aula.

2. **`GET /api/estudiante/asistencias`**
   - Query params: `?scheduled_course_id=...`, `?status=presente|tardanza|falta|justificado`, `?from=YYYY-MM-DD`, `?to=YYYY-MM-DD`, `?per_page=...`.
   - Devuelve `{ summary: { total, presente, tardanza, falta, justificado }, data: PortalAttendance[], meta? }`.

3. **`POST /api/estudiante/matriculas`**
   - Body:
     ```json
     {
       "scheduled_course_id": 12,
       "notes": "Prefiero turno mañana"
     }
     ```
   - Respuestas: `201` (nueva preinscripción), `200` (reactivada desde `retirado`/`anulado`), `403` (si tiene apoderado asignado), `422` (aforo lleno, curso finalizado o matrícula vigente duplicada).

4. **`PUT /api/estudiante/matriculas/{enrollment}`**
   - Body (ambos campos opcionales):
     ```json
     {
       "scheduled_course_id": 15,
       "notes": "Cambio al turno tarde"
     }
     ```
   - Respuestas: `200`, `403` (otra persona o con apoderado), `422` (ya pasó a `activo`/otro estado, ya tiene asistencias, aforo lleno o curso finalizado).

5. **`DELETE /api/estudiante/matriculas/{enrollment}`**
   - Body opcional: `{ "notes": "Motivo de anulación" }`.
   - Transiciona `status` a `anulado` (libera la vacante) y responde `200` con `{ message, data }`. Devuelve `422` si no está en `preinscrito` o ya tiene asistencias.

---

## 4. Portal Apoderado (`/api/apoderado/*`)

Requiere usuario autenticado con al menos un estudiante o matrícula vinculada como apoderado (`403` si no). Un usuario puede usar `/api/estudiante/*` para sus propios cursos y `/api/apoderado/*` para los de sus representados de forma totalmente independiente.

| Método | Ruta | Permiso requerido | Descripción |
| :--- | :--- | :--- | :--- |
| `GET` | `/api/apoderado/estudiantes` | Apoderado activo | Lista todos sus representados con conteos, carreras y `can_enroll`. |
| `GET` | `/api/apoderado/estudiantes/{student}` | Apoderado del estudiante | Detalle del representado + sus `enrollments[]` con `attendance_summary` y `can_modify`. |
| `GET` | `/api/apoderado/estudiantes/{student}/asistencias` | Apoderado del estudiante | Historial de asistencias del representado con `summary` y filtros. |
| `POST` | `/api/apoderado/estudiantes/{student}/matriculas` | **Apoderado titular** (`student.guardian_id === user.id`) | Preinscribe al representado en estado **`preinscrito`**. |
| `PUT` | `/api/apoderado/matriculas/{enrollment}` | Apoderado de la matrícula o del estudiante | Cambia `scheduled_course_id` y/o `notes` mientras esté en **`preinscrito`**. |
| `DELETE` | `/api/apoderado/matriculas/{enrollment}` | Apoderado de la matrícula o del estudiante | Anula (`status = anulado`) una **`preinscrito`** sin asistencias, liberando cupo. |

### Banderas clave para la UI del apoderado
- **`can_enroll` (`is_primary_guardian`):** `true` si el usuario es el apoderado titular del perfil del estudiante (`student.guardian_id === user.id`). Si es `false` (solo fue apoderado de una matrícula histórica anterior), ocultar el botón de "Matricular en nuevo curso"; solo verá las matrículas firmadas por él.
- **`can_modify`:** `true` en cada matrícula donde el apoderado tiene autoridad y `status === "preinscrito"`. Una vez que administración aprueba a `activo`, `can_modify` pasa a `false`.

### Detalles de respuesta clave
- **`GET /api/apoderado/estudiantes`:** devuelve `{ data: GuardianWard[] }` donde cada elemento trae `student_id`, `user_id`, `full_name`, `document_type`, `document`, `birth_date`, `email`, `phone`, `is_primary_guardian`, `can_enroll`, `active_enrollments_count`, `pre_enrollments_count`, `careers[]`.
- **`GET /api/apoderado/estudiantes/{student}`:** mismo objeto `GuardianWard` dentro de `{ data: { ..., enrollments: PortalEnrollment[] } }`.
- **`GET /api/apoderado/estudiantes/{student}/asistencias`:** acepta `?scheduled_course_id`, `?status`, `?from`, `?to`, `?per_page` y devuelve `{ student_id, summary: { total, presente, tardanza, falta, justificado }, data: PortalAttendance[], meta? }`.

### Ejemplo de flujo completo en frontend (Apoderado)
1. Cargar `GET /api/apoderado/estudiantes` → selector o tarjetas de representados.
2. Al abrir un representado (`student_id`), cargar `GET /api/apoderado/estudiantes/{student_id}` y `GET /api/apoderado/estudiantes/{student_id}/asistencias`.
3. Si `can_enroll === true` y pulsa **"Nueva matrícula"**:
   - Consultar `GET /api/cursos-disponibles?only_with_seats=1`.
   - Enviar `POST /api/apoderado/estudiantes/{student_id}/matriculas` con `{ scheduled_course_id, notes }`.
4. En cualquier matrícula con `can_modify === true`:
   - Cambiar horario/curso o anotación → `PUT /api/apoderado/matriculas/{enrollment_id}`.
   - Cancelar preinscripción → `DELETE /api/apoderado/matriculas/{enrollment_id}`.

---

## 5. Portal Docente (`/api/docente/*`)

Requiere usuario autenticado con perfil `Teacher` activo (`403` si no). Todos los endpoints de escritura y detalle aplican anti-IDOR estricto (`scheduled_courses.teacher_id === teacher.id`).

| Método | Ruta | Descripción |
| :--- | :--- | :--- |
| `GET` | `/api/docente/cursos` | Lista cursos asignados al docente (`?status=all|vigente|programado|finalizado`, `?search`, `?per_page`). |
| `GET` | `/api/docente/cursos/{scheduledCourse}` | Detalle del curso, nómina activa/preinscrita y `attendance_summary` por alumno. |
| `GET` | `/api/docente/asistencias/sesiones` | Sesiones vigentes del docente para una fecha (`?date`, `?status=all|en_curso|hoy`, `?search`). |
| `GET` | `/api/docente/asistencias/sesiones/{scheduledCourse}` | Nómina de la sesión propia para pasar lista en una fecha (`?date`). |
| `GET` | `/api/docente/asistencias/buscar-dni` | Búsqueda de alumno por DNI (`?document`, `?date`) para asistencias cruzadas. |
| `POST` | `/api/docente/asistencias` | Registra (`201`) o actualiza (`200`) asistencia individual o cruzada (`fecha <= hoy Lima`). |
| `POST` | `/api/docente/asistencias/nomina` | Guarda el pase de lista en lote (`{ scheduled_course_id, date?, entries: [{ student_id, status, origin_scheduled_course_id?, notes? }] }`). |
| `PUT` | `/api/docente/asistencias/{attendance}` | Edita `status` y `notes` de una asistencia en curso propio. |

---

## 6. Catálogo de Enums (⚠️ siempre en minúsculas y sin tildes)

El backend valida todos los enums de forma **estricta (case-sensitive)**. Enviar mayúsculas (ej. `"DNI"`, `"CE"`, `"ACTIVO"`) o tildes (ej. `"miércoles"`, `"sábado"`) devuelve **`422 Unprocessable Entity`**.

| Campo / Enum | Valores exactos aceptados | Notas de validación |
| :--- | :--- | :--- |
| **`document_type`** (`DocumentType`) | `"dni"`, `"ce"`, `"pasaporte"`, `"ruc"` | **Siempre en minúsculas** (nunca `"DNI"`). Si es `"dni"`, el campo `document` exige exactamente **8 dígitos** (`^\d{8}$`); en otros tipos hasta 20 caracteres. |
| **`days[]` / `day_of_week`** (`DayOfWeek`) | `"lunes"`, `"martes"`, `"miercoles"`, `"jueves"`, `"viernes"`, `"sabado"`, `"domingo"` | Minúsculas y **sin tildes** (`miercoles`, `sabado`). |
| **`status` matrícula** (`EnrollmentStatus`) | `"preinscrito"`, `"activo"`, `"completado"`, `"convalidado"`, `"retirado"`, `"anulado"` | Portales estudiante/apoderado solo crean en `"preinscrito"` y anulan a `"anulado"`. |
| **`status` asistencia** (`AttendanceStatus`) | `"presente"`, `"tardanza"`, `"falta"`, `"justificado"` | Fechas en formato `YYYY-MM-DD`, siempre `<= hoy` (`America/Lima`). |
| **`status` expediente** (`StudentCareerStatus`) | `"activo"`, `"en_reserva"`, `"retirado"`, `"egresado"`, `"titulado"` | Solo gestionado en `/api/admin/student-careers/*`. |
| **`position`** (`StaffPosition`) | `"admin"`, `"coord"`, `"secre"`, `"recep"` | Solo gestionado en `/api/admin/staff/*`. |

---

## 7. Códigos HTTP estándar en todos los portales

- **`200 OK` / `201 Created`:** operación exitosa.
- **`401 Unauthorized`:** sesión expirada o no autenticado → redirigir a `/login`.
- **`403 Forbidden`:** sin el rol correspondiente, estudiante con apoderado intentando matricularse, o intento de acceder a recursos de otro usuario → mostrar mensaje `error.message` (nunca ocultar silenciosamente).
- **`404 Not Found`:** recurso inexistente o dado de baja.
- **`422 Unprocessable Entity`:** error de validación o regla de negocio (`errors: { campo: ["mensaje"] }`, ej. aforo lleno, curso finalizado, matrícula ya `activo`, asistencia con fecha futura).
