# Modelo de Roles y Permisos — CETPRO IISEP

Este documento especifica la estructura y el alcance de todos los roles y permisos implementados en el backend REST de **CETPRO IISEP** (`/api/admin/*`, `/api/docente/*`, `/api/estudiante/*`, `/api/apoderado/*`, `/api/cursos-disponibles` y `/api/perfil/*`).

> **Estado actual:** Implementado en el backend mediante [`App\Enums\StaffPosition`](./app/Enums/StaffPosition.php), los `FormRequest` de autorización (`403` antes que `422`), controladores y servicios en `app/Services/`.
> **Referencias complementarias:** [`ARBOL_ENDPOINTS.md`](./ARBOL_ENDPOINTS.md) y [`GUIA_FRONTEND_PORTALES.md`](./GUIA_FRONTEND_PORTALES.md).

---

## 1. Arquitectura General de Usuarios (Multi-Rol)

El sistema utiliza un esquema **multi-rol centrado en `users`**. Una misma persona puede tener uno o varios roles simultáneos sin conflictos de identidad (por ejemplo, ser **Estudiante** independiente y a la vez **Apoderado** de otro estudiante, o ser **Staff** y **Docente**):

```text
User (Identidad Base: documento, nombres, correo, teléfono, username, password)
├── Staff (Personal administrativo del panel — tabla staff, soft-deletes)
├── Teacher (Docente / Instructor — tabla teachers, soft-deletes)
├── Student (Estudiante — tabla students, soft-deletes; guardian_id opcional)
└── Apoderado (Vínculo por students.guardian_id [titular] y/o enrollments.guardian_id [matrícula])
```

- La baja lógica de un perfil (`Staff`, `Teacher` o `Student`) **no elimina `User`** ni afecta los demás roles activos de la misma persona.
- `POST /api/auth/login` y `GET /api/perfil` exponen `roles` con los roles activos (`staff`, `teacher`, `student`, `guardian`), además de `student.can_self_enroll` y los conteos de `guardian`.
- `/api/perfil` y `/api/cursos-disponibles` son accesibles por cualquier usuario autenticado; `/api/perfil` solo permite modificar datos de contacto propios (`email`, `phone`, `birth_date`) y contraseña (`PUT /api/perfil/password`).

---

## 2. Jerarquía Escalonada de Personal Staff (`StaffPosition`)

Definida en [`app/Enums/StaffPosition.php`](./app/Enums/StaffPosition.php):

| Enum Case | Valor en BD | Nivel | Cargo | Alcance de Sede (`branch_id`) |
| :--- | :--- | :---: | :--- | :--- |
| `StaffPosition::ADMIN` | `admin` | **4** | Dirección General / Admin | **Obligatoriamente `null`** (global multi-sede) |
| `StaffPosition::COORD` | `coord` | **3** | Coordinación Académica | **Obligatoriamente una sede activa** (`branch_id`) |
| `StaffPosition::SECRE` | `secre` | **2** | Secretaría Académica | **Obligatoriamente una sede activa** (`branch_id`) |
| `StaffPosition::RECEP` | `recep` | **1** | Recepción / Front-Desk | **Obligatoriamente una sede activa** (`branch_id`) |

```mermaid
graph TD
    N4["Nivel 4: admin — Dirección General<br>(Global: branch_id = null)"]
    N3["Nivel 3: coord — Coordinación Académica<br>(Sede asignada)"]
    N2["Nivel 2: secre — Secretaría Académica<br>(Sede asignada)"]
    N1["Nivel 1: recep — Recepción / Front-Desk<br>(Sede asignada)"]

    N4 --> N3
    N3 --> N2
    N2 --> N1
```

---

## 3. Matriz Real de Permisos del Panel Administrativo (`/api/admin/*`)

El acceso a `/admin/*` (shells Web) y `/api/admin/*` requiere un registro activo en `staff`.

| Módulo / Acción | `recep` (1) | `secre` (2) | `coord` (3) | `admin` (4) |
| :--- | :---: | :---: | :---: | :---: |
| **KPIs (`/api/admin/kpi`)** | Solo su sede | Solo su sede | Solo su sede | Global o por sede |
| **Contextos (`/oferta-academica/contexto`, `/matriculas/contexto`)** | Solo su sede | Solo su sede | Solo su sede | Global o por sede |
| **Asistencias (`/api/admin/asistencias/*`)** | Ver y marcar (su sede) | Ver y marcar (su sede) | Ver y marcar (su sede) | Global |
| **Alumnos (`/api/admin/alumnos/*`)** | Solo lectura (su sede) | Crear y editar (su sede) | Crear, editar y baja lógica (su sede) | Total global |
| **Matrículas (`/api/admin/matriculas/*`)** | Solo lectura (su sede) | `activo`, `preinscrito` (su sede) | + `completado`, `convalidado`, `retirado` (su sede) | Total + `anulado` y `DELETE` |
| **Carreras de Alumno (`/api/admin/student-careers/*`)** | Solo lectura (su sede) | `activo`, `en_reserva` (su sede) | + `retirado`, `egresado` (su sede) | Total + `titulado`, traslado de sede y `DELETE` |
| **Aperturas (`/api/admin/cursos-aperturados/*`)** | Solo lectura (su sede) | Solo lectura (su sede) | CRUD en su sede | CRUD global |
| **Docentes (`/api/admin/docentes/*`)** | Solo lectura | Solo lectura | Crear y editar (sin escalar a Admin) | CRUD + baja y reactivación |
| **Aulas (`/api/admin/aulas/*`)** | Solo lectura (su sede) | Solo editar `capacity` (su sede) | Crear, editar `name/capacity` y eliminar (su sede) | CRUD global + transferir sede |
| **Sedes (`/api/admin/sedes/*`)** | Solo ver su sede | Solo ver su sede | Ver y editar `address/phone` de su sede | CRUD global + baja/reactivación |
| **Oferta Académica (Carreras, Módulos, Talleres)** | Solo lectura | Solo lectura | Solo lectura | CRUD completo |
| **Personal Staff (`/api/admin/staff/*`)** | ❌ `403` | ❌ `403` | ❌ `403` | CRUD completo + anti-lockout |

---

## 4. Permisos de Portales No Administrativos

| Portal / Rol | Requisito de acceso | Qué puede consultar | Qué puede mutar |
| :--- | :--- | :--- | :--- |
| **Docente (`/api/docente/*`)** | Perfil `Teacher` activo | Solo sus cursos asignados (`teacher_id`), nóminas y sesiones del día; búsqueda por DNI para asistencias cruzadas | Registrar/editar asistencia individual, cruzada y nómina en lote únicamente en cursos donde es titular (`fecha <= hoy Lima`) |
| **Estudiante sin apoderado (`/api/estudiante/*`)** | Perfil `Student` activo con `guardian_id = null` | Sus cursos/matrículas, horarios, historial de asistencias y `/api/cursos-disponibles` | Preinscribirse (`status=preinscrito`), cambiar de curso/notas mientras esté `preinscrito` y anular (`status=anulado`) preinscripciones propias sin apoderado ni asistencias |
| **Estudiante con apoderado (`/api/estudiante/*`)** | Perfil `Student` activo con `guardian_id != null` | Sus cursos/matrículas, horarios e historial de asistencias (solo lectura) | ❌ `403` en creación, edición y anulación de matrículas (las gestiona su apoderado) |
| **Apoderado titular (`/api/apoderado/*`)** | `students.guardian_id = user.id` | Lista de representados, detalle, matrículas e historial de asistencias de sus representados | Preinscribir (`status=preinscrito`) a sus representados, cambiar de curso/notas mientras esté `preinscrito` y anular (`status=anulado`) sin asistencias |
| **Apoderado histórico (`/api/apoderado/*`)** | Solo `enrollments.guardian_id = user.id` (`student.guardian_id != user.id`) | Únicamente las matrículas y asistencias de cursos donde figura como `guardian_id` (`can_enroll = false`) | Modificar/anular solo si esa matrícula firmada aún está `preinscrito`; ❌ `403` para nuevas matrículas |

---

## 5. Reglas de Seguridad Aplicadas

- **Autorización antes que validación (`403` antes que `422`):** las reglas de rol, sede, titularidad docente y autoridad de apoderado se evalúan en `FormRequest::authorize()` antes de validar el payload.
- **Anti-IDOR territorial y por propiedad:**
  - Personal `staff` con `branch_id != null` recibe `403` al consultar o mutar recursos de otra sede.
  - Docentes reciben `403` sobre cursos o asistencias asignados a otro docente.
  - Estudiantes y apoderados reciben `403` sobre estudiantes o matrículas que no les corresponden.
- **Anti-escalamiento:** Coordinación no puede editar un docente que también tenga perfil `admin`.
- **Anti-lockout:** un Admin General no puede auto-eliminarse, auto-degradarse ni dar de baja al último `admin` activo del sistema (`422`).
- **Invariante de sede (`StaffService` + `StoreStaffRequest`/`UpdateStaffRequest`):** asignar `position = admin` exige/fuerza `branch_id = null`, y asignar `coord`/`secre`/`recep` exige una sede activa válida.
- **Protección de estados en automatrícula:** estudiantes y apoderados nunca pueden promover una matrícula a `activo`, `completado` ni `convalidado`, ni editar/anular una matrícula una vez aprobada por administración o con asistencias registradas (`422`).
