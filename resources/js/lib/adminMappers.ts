import type {
    Branch,
    CareerOption,
    Classroom,
    CourseOption,
    EnrollmentRecord,
    EnrollmentStatus,
    ScheduledCourseItem,
    StudentEnrollmentItem,
    StudentRecord,
    TeacherItem,
} from '../components/Admin/Pages/MatriculasView.vue';
import { api } from './api';

export interface ApiBranch {
    id: number;
    name: string;
    code: string;
    address: string | null;
    phone: string | null;
}

export interface ApiClassroom {
    id: number;
    branch_id: number;
    branch_name?: string | null;
    name: string;
    capacity: number | null;
}

export interface ApiCareer {
    id: number;
    name: string;
    description: string | null;
    duration_in_weeks: number;
    available_branch_ids?: number[];
    modules?: Array<{
        id: number;
        name: string;
        duration_in_weeks: number;
        order: number | null;
    }>;
}

export interface ApiModule {
    id: number;
    name: string;
    description: string | null;
    duration_in_weeks: number;
    careers?: Array<{ id: number; name: string }>;
    courses?: ApiCourse[];
}

export interface ApiCourse {
    id: number;
    module_id: number | null;
    module_name?: string | null;
    name: string;
    description: string | null;
    duration_in_weeks: number;
    is_workshop: boolean;
}

export interface ApiTeacher {
    id: number;
    full_name: string | null;
    specialty: string | null;
}

export interface ApiScheduleSlot {
    id: number;
    classroom_id: number | null;
    classroom_name: string | null;
    day_of_week: string;
    day_label: string;
    start_time: string;
    end_time: string;
}

export interface ApiScheduledCourse {
    id: number;
    branch_id: number;
    branch_name?: string | null;
    course_id: number;
    course_name?: string | null;
    module_id?: number | null;
    module_name?: string | null;
    is_workshop?: boolean;
    teacher_id: number | null;
    teacher_name?: string | null;
    classroom_id: number | null;
    classroom_name?: string | null;
    capacity: number | null;
    start_date: string;
    end_date: string;
    active_enrollments_count?: number;
    schedules?: ApiScheduleSlot[];
}

export interface ApiEnrollment {
    id: number;
    scheduled_course_id: number;
    student_id: number;
    student_name?: string | null;
    student_document?: string | null;
    course_id?: number | null;
    course_name?: string | null;
    branch_id?: number | null;
    branch_name?: string | null;
    enrollment_date: string;
    status: EnrollmentStatus;
    notes: string | null;
}

export interface ApiGuardian {
    id: number;
    document: string;
    first_name: string;
    paternal_surname: string;
    maternal_surname: string | null;
    full_name: string;
    phone: string | null;
    email: string | null;
}

export interface ApiStudent {
    id: number;
    user_id: number;
    document: string;
    document_type: string;
    first_name: string;
    paternal_surname: string;
    maternal_surname: string | null;
    full_name: string;
    birth_date: string | null;
    phone: string | null;
    email: string | null;
    guardian: ApiGuardian | null;
}

export interface AdminMatriculasDataset {
    branches: Branch[];
    classrooms: Classroom[];
    careers: CareerOption[];
    coursesList: CourseOption[];
    teachers: TeacherItem[];
    scheduledCourses: ScheduledCourseItem[];
    enrollments: EnrollmentRecord[];
    students: StudentRecord[];
}

function getLimaToday(): string {
    return new Intl.DateTimeFormat('en-CA', { timeZone: 'America/Lima' }).format(
        new Date(),
    );
}

function computeScheduleStatus(
    startDate: string,
    endDate: string,
    today: string,
): 'en_curso' | 'programado' | 'finalizado' {
    if (startDate && today < startDate) return 'programado';
    if (endDate && today > endDate) return 'finalizado';
    return 'en_curso';
}

export async function fetchAdminMatriculasDataset(): Promise<AdminMatriculasDataset> {
    const [
        branchesRes,
        classroomsRes,
        careersRes,
        modulesRes,
        coursesRes,
        teachersRes,
        scheduledRes,
        enrollmentsRes,
        studentsRes,
    ] = await Promise.all([
        api.get<{ data: ApiBranch[] }>('/api/admin/sedes'),
        api.get<{ data: ApiClassroom[] }>('/api/admin/aulas'),
        api.get<{ data: ApiCareer[] }>('/api/admin/carreras'),
        api.get<{ data: ApiModule[] }>('/api/admin/modulos'),
        api.get<{ data: ApiCourse[] }>('/api/admin/talleres'),
        api.get<{ data: ApiTeacher[] }>('/api/admin/docentes'),
        api.get<{ data: ApiScheduledCourse[] }>('/api/admin/cursos-aperturados'),
        api.get<{ data: ApiEnrollment[] }>('/api/admin/matriculas'),
        api.get<{ data: ApiStudent[] }>('/api/admin/alumnos'),
    ]);

    const today = getLimaToday();

    const branches: Branch[] = (branchesRes.data ?? []).map((b) => ({
        id: b.id,
        name: b.name,
        code: b.code,
        address: b.address ?? '',
        phone: b.phone ?? '',
    }));

    const classrooms: Classroom[] = (classroomsRes.data ?? []).map((c) => ({
        id: c.id,
        branch_id: c.branch_id,
        branch_name: c.branch_name ?? undefined,
        name: c.name,
        capacity: c.capacity ?? null,
    }));

    const careers: CareerOption[] = (careersRes.data ?? []).map((c) => ({
        id: c.id,
        name: c.name,
        description: c.description ?? null,
    }));

    const moduleCareerMap = new Map<number, { id: number; name: string }>();
    for (const mod of modulesRes.data ?? []) {
        const firstCareer = mod.careers?.[0];
        if (firstCareer) {
            moduleCareerMap.set(mod.id, firstCareer);
        }
    }

    const coursesList: CourseOption[] = (coursesRes.data ?? []).map((c) => {
        const linkedCareer =
            c.module_id !== null ? moduleCareerMap.get(c.module_id) : undefined;
        return {
            id: c.id,
            name: c.name,
            duration_in_weeks: c.duration_in_weeks ?? 4,
            module_id: c.module_id ?? null,
            module_name: c.module_name ?? undefined,
            career_id: linkedCareer?.id ?? null,
            career_name: linkedCareer?.name ?? null,
            is_workshop: Boolean(c.is_workshop),
        };
    });

    const coursesMap = new Map<number, CourseOption>(
        coursesList.map((c) => [c.id, c]),
    );

    const teachers: TeacherItem[] = (teachersRes.data ?? []).map((t) => ({
        id: t.id,
        full_name: t.full_name ?? 'Sin nombre',
        specialty: t.specialty ?? '',
    }));

    const scheduledCourses: ScheduledCourseItem[] = (
        scheduledRes.data ?? []
    ).map((sc) => {
        const schedules = sc.schedules ?? [];
        const firstSlot = schedules[0];
        const days = schedules.map((s) => s.day_of_week);
        const dayLabels = schedules.map((s) => s.day_label).join(', ');
        const startTime = firstSlot?.start_time ?? '18:00';
        const endTime = firstSlot?.end_time ?? '20:00';
        const course = coursesMap.get(sc.course_id);

        return {
            id: sc.id,
            course_id: sc.course_id,
            course_name: sc.course_name ?? course?.name ?? 'Curso',
            career_id: course?.career_id ?? null,
            career_name: course?.career_name ?? null,
            is_workshop: Boolean(sc.is_workshop ?? course?.is_workshop),
            branch_id: sc.branch_id,
            branch_name: sc.branch_name ?? 'Sede',
            classroom_id: sc.classroom_id ?? firstSlot?.classroom_id ?? 0,
            classroom_name:
                sc.classroom_name ?? firstSlot?.classroom_name ?? 'Sin aula',
            teacher_id: sc.teacher_id ?? null,
            teacher_name: sc.teacher_name ?? 'Sin docente',
            start_date: sc.start_date,
            end_date: sc.end_date,
            day_of_week: dayLabels || 'Por definir',
            days,
            start_time: startTime,
            end_time: endTime,
            time_range: firstSlot ? `${startTime} - ${endTime}` : 'Por definir',
            capacity: sc.capacity ?? 0,
            enrolled_count: sc.active_enrollments_count ?? 0,
            status: computeScheduleStatus(sc.start_date, sc.end_date, today),
        };
    });

    const scheduledMap = new Map<number, ScheduledCourseItem>(
        scheduledCourses.map((sc) => [sc.id, sc]),
    );

    const rawEnrollments = enrollmentsRes.data ?? [];

    const enrollments: EnrollmentRecord[] = rawEnrollments.map((e) => {
        const sc = scheduledMap.get(e.scheduled_course_id);
        const course = coursesMap.get(e.course_id ?? sc?.course_id ?? 0);

        return {
            id: e.id,
            scheduled_course_id: e.scheduled_course_id,
            student_full_name: e.student_name ?? 'Estudiante',
            student_document: e.student_document ?? '',
            course_name: e.course_name ?? sc?.course_name ?? 'Curso',
            module_name: course?.module_name ?? null,
            career_name: course?.career_name ?? null,
            branch_name: e.branch_name ?? sc?.branch_name ?? 'Sede',
            classroom_name: sc?.classroom_name,
            enrollment_date: e.enrollment_date,
            status: e.status,
            notes: e.notes ?? null,
        };
    });

    const enrollmentsByStudent = new Map<number, StudentEnrollmentItem[]>();
    for (const e of rawEnrollments) {
        const sc = scheduledMap.get(e.scheduled_course_id);
        const course = coursesMap.get(e.course_id ?? sc?.course_id ?? 0);
        const item: StudentEnrollmentItem = {
            id: e.id,
            scheduled_course_id: e.scheduled_course_id,
            course_id: e.course_id ?? sc?.course_id,
            course_name: e.course_name ?? sc?.course_name ?? 'Curso',
            career_id: course?.career_id ?? undefined,
            career_name: course?.career_name ?? undefined,
            is_workshop: Boolean(course?.is_workshop ?? sc?.is_workshop),
            branch_id: e.branch_id ?? sc?.branch_id,
            branch_name: e.branch_name ?? sc?.branch_name ?? 'Sede',
            classroom_name: sc?.classroom_name ?? 'Sin aula',
            start_date: sc?.start_date ?? '',
            end_date: sc?.end_date ?? '',
            day_of_week: sc?.day_of_week ?? '',
            time_range: sc?.time_range ?? '',
            enrollment_date: e.enrollment_date,
            status: e.status,
            notes: e.notes ?? null,
        };
        const existing = enrollmentsByStudent.get(e.student_id) ?? [];
        existing.push(item);
        enrollmentsByStudent.set(e.student_id, existing);
    }

    const students: StudentRecord[] = (studentsRes.data ?? []).map((s) => ({
        id: s.id,
        user_id: s.user_id,
        document: s.document ?? '',
        document_type: s.document_type ?? 'DNI',
        first_name: s.first_name ?? '',
        paternal_surname: s.paternal_surname ?? '',
        maternal_surname: s.maternal_surname ?? null,
        full_name: s.full_name ?? '',
        birth_date: s.birth_date ?? null,
        phone: s.phone ?? '',
        email: s.email ?? '',
        guardian: s.guardian
            ? {
                  id: s.guardian.id,
                  document: s.guardian.document,
                  first_name: s.guardian.first_name,
                  paternal_surname: s.guardian.paternal_surname,
                  maternal_surname: s.guardian.maternal_surname ?? null,
                  full_name: s.guardian.full_name,
                  phone: s.guardian.phone ?? '',
                  email: s.guardian.email ?? '',
              }
            : null,
        enrollments: enrollmentsByStudent.get(s.id) ?? [],
    }));

    return {
        branches,
        classrooms,
        careers,
        coursesList,
        teachers,
        scheduledCourses,
        enrollments,
        students,
    };
}
