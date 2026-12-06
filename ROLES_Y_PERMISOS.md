# Modelo de Roles y Permisos de Personal (CETPRO IISEP)

Este documento especifica la estructura y el alcance de los cargos y permisos implementados para el personal administrativo y operativo de **CETPRO IISEP**.

> **Estado actual:** Implementado en el backend REST (`/api/admin/*` y `/api/perfil`) mediante el enum [`App\Enums\StaffPosition`](file:///home/madgen/Documentos/Laravel/iisep-backend/app/Enums/StaffPosition.php) y validaciones explícitas por nivel y sede en cada controlador.

---

## 1. Arquitectura General de Usuarios (Multi-Rol)

El sistema utiliza un esquema **multi-rol centrado en `users`**. Una misma persona puede tener uno o varios roles simultáneos sin conflictos de identidad:

```text
User (Identidad Base: documento, nombres, correo, teléfono, username, password)
├── Staff (Personal administrativo del panel — tabla staff, soft-deletes)
├── Teacher (Docente / Instructor — tabla teachers, soft-deletes)
├── Student (Estudiante — tabla students, soft-deletes)
└── GuardianEnrollments (Apoderado / Tutor legal de un estudiante)
```

- La baja lógica de un perfil (`Staff`, `Teacher` o `Student`) **no elimina `User`** ni afecta los demás roles activos de la misma persona.
- El acceso a `/admin/*` (shells Web) y `/api/admin/*` requiere un registro activo en `staff`.
- El endpoint `/api/perfil` es accesible por cualquier usuario autenticado y solo permite modificar datos de contacto propios (`email`, `phone`, `birth_date`) y contraseña (`PUT /api/perfil/password`).

---

## 2. Jerarquía Escalonada de Personal Staff (`StaffPosition`)

Definida en [`app/Enums/StaffPosition.php`](file:///home/madgen/Documentos/Laravel/iisep-backend/app/Enums/StaffPosition.php):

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

## 3. Matriz Real de Permisos por Módulo (`/api/admin/*`)

| Módulo / Acción | `recep` (1) | `secre` (2) | `coord` (3) | `admin` (4) |
| :--- | :---: | :---: | :---: | :---: |
| **KPIs (`/api/admin/kpi`)** | Solo su sede | Solo su sede | Solo su sede | Global o por sede |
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

## 4. Reglas de Seguridad Aplicadas

- **Anti-IDOR territorial:** si un usuario con `branch_id != null` intenta consultar o mutar recursos de otra sede (o pasar `?branch_id` de otra sede), el backend responde `403 Forbidden`.
- **Anti-escalamiento:** Coordinación no puede editar un docente que también tenga perfil `admin`.
- **Anti-lockout:** un Admin General no puede auto-eliminarse, auto-degradarse ni dar de baja al último `admin` activo del sistema (`422`).
- **Invariante de sede:** en `StaffController`, asignar `position = admin` exige/fuerza `branch_id = null`, y asignar `coord`/`secre`/`recep` exige una sede activa válida.
