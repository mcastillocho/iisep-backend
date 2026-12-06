import { reactive } from 'vue';

export interface ApiValidationErrors {
    [field: string]: string[];
}

export class ApiError extends Error {
    public readonly status: number;
    public readonly errors: ApiValidationErrors;

    constructor(status: number, message: string, errors: ApiValidationErrors = {}) {
        super(message);
        this.name = 'ApiError';
        this.status = status;
        this.errors = errors;
    }
}

function getXsrfToken(): string | null {
    if (typeof document === 'undefined') {
        return null;
    }

    const match = document.cookie.match(/(?:^|;\s*)XSRF-TOKEN=([^;]+)/);

    return match ? decodeURIComponent(match[1]) : null;
}

async function request<T>(method: string, url: string, body?: unknown): Promise<T> {
    const headers: Record<string, string> = {
        Accept: 'application/json',
        'X-Requested-With': 'XMLHttpRequest',
    };

    const xsrfToken = getXsrfToken();
    if (xsrfToken) {
        headers['X-XSRF-TOKEN'] = xsrfToken;
    }

    const init: RequestInit = {
        method,
        headers,
        credentials: 'same-origin',
    };

    if (body !== undefined) {
        headers['Content-Type'] = 'application/json';
        init.body = JSON.stringify(body);
    }

    const response = await fetch(url, init);
    const contentType = response.headers.get('content-type') ?? '';
    const payload = contentType.includes('application/json') ? await response.json().catch(() => null) : null;

    if (!response.ok) {
        const errors: ApiValidationErrors =
            payload && typeof payload === 'object' && payload.errors && typeof payload.errors === 'object'
                ? payload.errors
                : {};
        const firstFieldError = Object.values(errors).flat()[0];
        const message =
            firstFieldError ||
            (payload && typeof payload === 'object' && typeof payload.message === 'string' && payload.message) ||
            `Error HTTP ${response.status}`;

        throw new ApiError(response.status, message, errors);
    }

    return payload as T;
}

export type QueryParams = Record<string, string | number | boolean | null | undefined>;

function appendQueryParams(url: string, params?: QueryParams): string {
    if (!params) {
        return url;
    }

    const search = new URLSearchParams();
    for (const [key, value] of Object.entries(params)) {
        if (value !== undefined && value !== null && value !== '') {
            search.set(key, String(value));
        }
    }

    const qs = search.toString();
    if (!qs) {
        return url;
    }

    return url.includes('?') ? `${url}&${qs}` : `${url}?${qs}`;
}

export const api = {
    get<T>(url: string, params?: QueryParams): Promise<T> {
        return request<T>('GET', appendQueryParams(url, params));
    },
    post<T>(url: string, body?: unknown): Promise<T> {
        return request<T>('POST', url, body);
    },
    put<T>(url: string, body?: unknown): Promise<T> {
        return request<T>('PUT', url, body);
    },
    patch<T>(url: string, body?: unknown): Promise<T> {
        return request<T>('PATCH', url, body);
    },
    delete<T>(url: string, body?: unknown): Promise<T> {
        return request<T>('DELETE', url, body);
    },
};

export function flattenApiErrors(err: unknown): Record<string, string> {
    if (!(err instanceof ApiError)) {
        return {};
    }

    const flat: Record<string, string> = {};
    for (const [key, messages] of Object.entries(err.errors)) {
        if (Array.isArray(messages) && messages.length > 0) {
            flat[key] = String(messages[0]);
        }
    }

    return flat;
}

export function getApiErrorMessage(err: unknown, fallback = 'Ocurrió un error al comunicarse con el servidor.'): string {
    if (err instanceof ApiError) {
        return err.message || fallback;
    }
    if (err instanceof Error && err.message) {
        return err.message;
    }

    return fallback;
}

export interface ApiFormOptions<TResponse = unknown> {
    onSuccess?: (response: TResponse) => void | Promise<void>;
    onError?: (errors: Record<string, string>) => void;
    onFinish?: () => void;
}

export type ApiForm<T extends Record<string, unknown>> = T & {
    processing: boolean;
    errors: Record<string, string>;
    hasErrors: boolean;
    clearErrors: (...fields: string[]) => void;
    setError: (field: string, message: string) => void;
    reset: (...fields: (keyof T)[]) => void;
    post: <R = unknown>(url: string, options?: ApiFormOptions<R>) => Promise<R | null>;
    put: <R = unknown>(url: string, options?: ApiFormOptions<R>) => Promise<R | null>;
    patch: <R = unknown>(url: string, options?: ApiFormOptions<R>) => Promise<R | null>;
    delete: <R = unknown>(url: string, options?: ApiFormOptions<R>) => Promise<R | null>;
};

export function useApiForm<T extends Record<string, unknown>>(initialValues: T): ApiForm<T> {
    const defaults = JSON.parse(JSON.stringify(initialValues)) as T;
    const keys = Object.keys(defaults) as (keyof T)[];

    async function submit<R = unknown>(
        method: 'post' | 'put' | 'patch' | 'delete',
        url: string,
        options: ApiFormOptions<R> = {},
    ): Promise<R | null> {
        state.processing = true;
        state.errors = {};

        const payload: Record<string, unknown> = {};
        for (const key of keys) {
            payload[key as string] = (state as Record<string, unknown>)[key as string];
        }

        try {
            const res = await api[method]<R>(url, payload);
            await options.onSuccess?.(res);
            return res;
        } catch (err) {
            const flat = flattenApiErrors(err);
            if (Object.keys(flat).length === 0) {
                flat.error = getApiErrorMessage(err);
            }
            state.errors = flat;
            options.onError?.(flat);
            return null;
        } finally {
            state.processing = false;
            options.onFinish?.();
        }
    }

    const state = reactive({
        ...JSON.parse(JSON.stringify(defaults)),
        processing: false,
        errors: {} as Record<string, string>,
        get hasErrors(): boolean {
            return Object.keys(this.errors).length > 0;
        },
        clearErrors(...fields: string[]): void {
            if (fields.length === 0) {
                this.errors = {};
                return;
            }
            for (const f of fields) {
                delete this.errors[f];
            }
        },
        setError(field: string, message: string): void {
            this.errors = { ...this.errors, [field]: message };
        },
        reset(...fields: (keyof T)[]): void {
            const toReset = fields.length > 0 ? fields : keys;
            const fresh = JSON.parse(JSON.stringify(defaults)) as T;
            for (const key of toReset) {
                (this as Record<string, unknown>)[key as string] = fresh[key];
            }
        },
        post<R = unknown>(url: string, options?: ApiFormOptions<R>): Promise<R | null> {
            return submit<R>('post', url, options);
        },
        put<R = unknown>(url: string, options?: ApiFormOptions<R>): Promise<R | null> {
            return submit<R>('put', url, options);
        },
        patch<R = unknown>(url: string, options?: ApiFormOptions<R>): Promise<R | null> {
            return submit<R>('patch', url, options);
        },
        delete<R = unknown>(url: string, options?: ApiFormOptions<R>): Promise<R | null> {
            return submit<R>('delete', url, options);
        },
    });

    return state as unknown as ApiForm<T>;
}
