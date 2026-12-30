/** JSON client of the nimbus-admin API (`{prefix}/api`) and the shapes it returns. */

export interface FieldMeta {
    name: string;
    label: string;
    type: string;
    required: boolean;
    nullable: boolean;
    readonly: boolean;
    maxLength: number | null;
    help: string;
    options: { value: string | number; label: string }[] | null;
    /** belongsTo: the target resource; hasMany: the child resource and its belongsTo field back to the parent. */
    relation: { resource: string | null; field?: string } | null;
    list: boolean;
    form: boolean;
    sortable: boolean;
    filterable: boolean;
    /** `file` and `image` fields: the media types the server takes (empty: any) and the size limit. */
    file: { accept: string[]; maxBytes: number } | null;
}

export interface ResourceMeta {
    slug: string;
    label: string;
    singular: string;
    primaryKey: string;
    perPage: number;
    searchable: boolean;
    defaultSort: { field: string; dir: 'asc' | 'desc' };
    fields: FieldMeta[];
    actions: { name: string; label: string; confirm: boolean }[];
    can: { create: boolean; update: boolean; delete: boolean };
}

export interface ToolMeta {
    name: string;
    label: string;
    endpoint: string;
}

export interface Meta {
    title: string;
    locale: string;
    messages: Record<string, string>;
    csrf: { header: string; token: string } | null;
    user: { name: string } | null;
    resources: ResourceMeta[];
    tools: ToolMeta[];
}

export interface Item {
    id: string;
    title: string;
    values: Record<string, unknown>;
    display: Record<string, string>;
    can: { update: boolean; delete: boolean };
    /** Only on a resource with file fields: the link of each stored file the row shows. */
    files?: Record<string, { url: string | null; name: string }>;
}

export interface Page {
    data: Item[];
    meta: { total: number; page: number; perPage: number; lastPage: number };
}

/** Error answered by the API; `errors` holds the 422 field messages. */
export class ApiError extends Error {
    constructor(
        public readonly status: number,
        message: string,
        public readonly errors: Record<string, string[]> = {},
    ) {
        super(message);
    }
}

const element = document.querySelector<HTMLMetaElement>('meta[name="nimbus-admin"]');

/** Base path of the SPA (`/admin`) and of its API (`/admin/api`), set by the PHP shell. */
export const BASE = (element?.dataset.base ?? '/admin').replace(/\/$/, '');
export const API = (element?.dataset.api ?? `${BASE}/api`).replace(/\/$/, '');

let csrf: Meta['csrf'] = null;

export function useCsrf(token: Meta['csrf']): void {
    csrf = token;
}

export async function request<T>(method: string, url: string, body?: unknown): Promise<T> {
    const headers: Record<string, string> = { accept: 'application/json' };
    // A FormData body (a form with a file) gets its multipart content type and boundary from fetch.
    const form = body instanceof FormData;
    if (body !== undefined && !form) {
        headers['content-type'] = 'application/json';
    }
    if (method !== 'GET' && csrf !== null) {
        headers[csrf.header] = csrf.token;
    }
    const response = await fetch(url, {
        method,
        headers,
        credentials: 'same-origin',
        body: body === undefined ? undefined : form ? body : JSON.stringify(body),
    });
    if (response.status === 401) {
        // The session ended: the shell sends the browser to the login page.
        window.location.reload();
        throw new ApiError(401, 'Unauthenticated');
    }
    if (response.status === 204) {
        return undefined as T;
    }
    const payload: unknown = await response.json().catch(() => null);
    if (!response.ok) {
        const problem = (payload ?? {}) as { detail?: string; title?: string; message?: string; errors?: Record<string, string[]> };
        throw new ApiError(response.status, problem.detail ?? problem.message ?? problem.title ?? response.statusText, problem.errors ?? {});
    }
    return payload as T;
}

export const api = {
    meta: () => request<Meta>('GET', `${API}/meta`),
    list: (slug: string, query: URLSearchParams) => request<Page>('GET', `${API}/resources/${slug}?${query.toString()}`),
    show: (slug: string, id: string) => request<{ data: Item }>('GET', `${API}/resources/${slug}/${encodeURIComponent(id)}`),
    create: (slug: string, values: Record<string, unknown> | FormData) => request<{ data: Item }>('POST', `${API}/resources/${slug}`, values),
    // A form with a file goes as POST: the server streams a POST upload and answers a too-large file
    // with a field error, while a PUT body is buffered and capped by the server before the panel sees it.
    update: (slug: string, id: string, values: Record<string, unknown> | FormData) =>
        values instanceof FormData
            ? request<{ data: Item }>('POST', `${API}/resources/${slug}/${encodeURIComponent(id)}/update`, values)
            : request<{ data: Item }>('PUT', `${API}/resources/${slug}/${encodeURIComponent(id)}`, values),
    remove: (slug: string, id: string) => request<void>('DELETE', `${API}/resources/${slug}/${encodeURIComponent(id)}`),
    bulk: (slug: string, action: string, ids: string[]) =>
        request<{ message: string; count: number }>('POST', `${API}/resources/${slug}/bulk`, { action, ids }),
    options: (slug: string, field: string, q = '', record = '') =>
        request<{ data: { value: string; label: string }[] }>(
            'GET',
            `${API}/resources/${slug}/options/${field}?q=${encodeURIComponent(q)}${record === '' ? '' : `&record=${encodeURIComponent(record)}`}`,
        ),
};
