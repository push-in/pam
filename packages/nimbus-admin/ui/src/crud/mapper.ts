/**
 * Turns the resource description of `GET {api}/meta` into fast-crud `crudOptions`, with a
 * generic REST data provider behind `request.*`. The list shows the server's display strings;
 * forms edit the raw values and the server validates (422 errors appear under each field).
 */
import { h, reactive, ref, type Ref } from 'vue';
import { compute, dict, type CreateCrudOptionsRet } from '@fast-crud/fast-crud';
import { api, ApiError, type FieldMeta, type Item, type ResourceMeta } from '../api';
import { t } from '../i18n';

/** A list row: the raw values flattened, plus the item's id, title, display texts and rights. */
export type Row = Record<string, unknown> & {
    __id: string;
    __title: string;
    __display: Record<string, string>;
    __can: Item['can'];
    /** Links of the stored files of `file` and `image` fields. */
    __files: NonNullable<Item['files']>;
};

export interface CrudState {
    /** Field => messages of the last rejected save. */
    errors: Record<string, string[]>;
    /** Ids checked in the table. */
    selected: Ref<string[]>;
    /** Shows an error message (set by the view). */
    report: (text: string) => void;
    /** Opens the detail of a row with its hasMany children (set by the view). */
    details: (row: Row) => void;
}

const pad = (value: number) => String(value).padStart(2, '0');

export function toRow(item: Item): Row {
    return { ...item.values, __id: item.id, __title: item.title, __display: item.display, __can: item.can, __files: item.files ?? {} };
}

/** `2026-12-02`, `2026-12-02T10:30[:00]` or `10:30[:15]` to a timestamp in local time (Naive pickers). */
function toTimestamp(type: string, value: unknown): number | null {
    if (typeof value !== 'string' || value === '') {
        return null;
    }
    if (type === 'time') {
        const [hours = 0, minutes = 0, seconds = 0] = value.split(':').map(Number);
        return new Date(1970, 0, 1, hours, minutes, seconds).getTime();
    }
    const [date = '', time = '00:00:00'] = value.split('T');
    const [year = 1970, month = 1, day = 1] = date.split('-').map(Number);
    const [hours = 0, minutes = 0, seconds = 0] = time.split(':').map(Number);
    const stamp = new Date(year, month - 1, day, hours, minutes, seconds).getTime();
    return Number.isNaN(stamp) ? null : stamp;
}

function fromTimestamp(type: string, value: unknown): string | null {
    if (typeof value !== 'number') {
        return null;
    }
    const date = new Date(value);
    const day = `${date.getFullYear()}-${pad(date.getMonth() + 1)}-${pad(date.getDate())}`;
    const time = `${pad(date.getHours())}:${pad(date.getMinutes())}`;
    const seconds = `:${pad(date.getSeconds())}`;
    // A time of day keeps its seconds when it has any, as the server sends it back.
    return type === 'date' ? day : type === 'time' ? (seconds === ':00' ? time : time + seconds) : `${day}T${time}${seconds}`;
}

const TYPES: Record<string, string> = {
    id: 'text',
    text: 'text',
    email: 'text',
    url: 'text',
    password: 'password',
    textarea: 'textarea',
    json: 'textarea',
    number: 'number',
    decimal: 'number',
    boolean: 'dict-switch',
    date: 'date',
    datetime: 'datetime',
    time: 'time',
    select: 'dict-select',
    belongsTo: 'dict-select',
};

function fieldDict(resource: ResourceMeta, field: FieldMeta) {
    if (field.type === 'boolean') {
        return dict({ data: [{ value: true, label: t('yes') }, { value: false, label: t('no') }] });
    }
    if (field.type === 'belongsTo') {
        // One copy per form component: an edit form asks for the choices with the record's id,
        // so the row it points to stays among them even outside the target's scope.
        return dict({
            prototype: true,
            getData: async (context?: { form?: Record<string, unknown>; row?: Record<string, unknown> }) => {
                const record = context?.row?.__id ?? context?.form?.__id;
                return (await api.options(resource.slug, field.name, '', typeof record === 'string' ? record : '')).data;
            },
        });
    }
    if (field.type === 'select') {
        return dict({ data: field.options ?? [] });
    }
    return undefined;
}

const FILES = ['file', 'image'];

/** List cell of a file field: a thumbnail of an image (a link when the CSP blocks it), a link to any other file. */
function fileCell(field: FieldMeta, row: Row) {
    const file = row.__files[field.name];
    if (file === undefined) {
        return h('span', '');
    }
    if (file.url === null) {
        return h('span', { title: file.name }, file.name);
    }
    const content = field.type === 'image'
        ? h('img', {
            src: file.url,
            alt: file.name,
            class: 'na-cell-thumb',
            onError: (event: Event) => {
                const link = (event.target as HTMLElement).parentElement;
                if (link !== null) {
                    link.textContent = t('file_open');
                }
            },
        })
        : t('file_open');
    return h('a', { href: file.url, target: '_blank', rel: 'noopener noreferrer', title: file.name }, [content]);
}

function column(resource: ResourceMeta, field: FieldMeta, state: CrudState) {
    const temporal = ['date', 'datetime', 'time'].includes(field.type);
    const file = FILES.includes(field.type);
    const editable = field.form && !field.readonly;
    const component: Record<string, unknown> = {};
    if (field.maxLength !== null) {
        component.maxlength = field.maxLength;
    }
    if (field.type === 'json' || field.type === 'textarea') {
        component.autosize = { minRows: 3, maxRows: 12 };
    }
    if (field.type === 'decimal') {
        component.step = 0.01;
    }
    if (field.type === 'belongsTo' || field.type === 'select') {
        component.clearable = field.nullable;
        component.filterable = true;
    }
    if (field.readonly) {
        component.disabled = true;
    }
    component.placeholder = ['belongsTo', 'select'].includes(field.type) ? t('choose') : '';
    if (file) {
        component.name = 'NaFileInput';
        component.vModel = 'modelValue';
        component.accept = field.file?.accept ?? [];
        component.image = field.type === 'image';
        component.current = compute(({ form }: { form: Record<string, unknown> }) => (form.__files as Row['__files'] | undefined)?.[field.name]);
        delete component.placeholder;
    }
    return {
        title: field.label,
        type: TYPES[field.type] ?? 'text',
        dict: fieldDict(resource, field),
        search: { show: field.filterable, component: { clearable: true, placeholder: t('all') } },
        column: {
            show: field.list,
            sorter: field.sortable && field.list ? 'custom' : false,
            // A CSS ellipsis with the full text in `title`. Naive's ellipsis tooltip wraps the cell in
            // a VBinder target whose directive piles up on the shared trigger vnode when rows move
            // (a created row on top, a new sort): Vue then throws in the `updated` hook and no
            // form opens again until the page is reloaded.
            ellipsis: true,
            minWidth: field.type === 'id' ? 80 : 140,
            cellRender: ({ row }: { row: Row }) => {
                if (file) {
                    return fileCell(field, row);
                }
                const text = row.__display[field.name] ?? '';
                return h('span', { title: text === '' ? undefined : text }, text);
            },
        },
        form: {
            show: field.form,
            component,
            helper: compute(() => {
                const errors = state.errors[field.name];
                if (errors !== undefined && errors.length > 0) {
                    return { render: () => h('span', { class: 'na-field-error', role: 'alert' }, errors.join(' ')) };
                }
                return field.help === '' ? undefined : field.help;
            }),
            rules: field.required && editable ? [{ required: true, message: t('required', { field: field.label }) }] : undefined,
        },
        addForm: { show: editable },
        editForm: { show: field.form },
        valueBuilder: ({ form, key }: { form: Record<string, unknown>; key: string }) => {
            if (temporal) {
                form[key] = toTimestamp(field.type, form[key]);
            } else if (field.type === 'json' && form[key] !== null && form[key] !== undefined && typeof form[key] !== 'string') {
                form[key] = JSON.stringify(form[key], null, 2);
            }
        },
        valueResolve: ({ form, key }: { form: Record<string, unknown>; key: string }) => {
            if (temporal) {
                form[key] = fromTimestamp(field.type, form[key]);
            }
        },
    };
}

/**
 * The writable values of a submitted form: JSON, or multipart/form-data when the user picked a
 * file. A file field sends its stored path back as it is (the server keeps the file) and null
 * when the user removed it.
 */
function payload(resource: ResourceMeta, form: Record<string, unknown>): Record<string, unknown> | FormData {
    const values: Record<string, unknown> = {};
    for (const field of resource.fields) {
        if (field.form && !field.readonly && field.name in form) {
            values[field.name] = form[field.name] ?? null;
        }
    }
    if (!Object.values(values).some((value) => value instanceof File)) {
        return values;
    }
    // A form field is text: the server reads '' as empty, 1/0 as booleans and JSON fields as text.
    const body = new FormData();
    for (const [name, value] of Object.entries(values)) {
        if (value instanceof File) {
            body.append(name, value, value.name);
        } else if (typeof value === 'boolean') {
            body.append(name, value ? '1' : '0');
        } else if (value !== null && typeof value === 'object') {
            body.append(name, JSON.stringify(value));
        } else {
            body.append(name, value === null ? '' : String(value));
        }
    }
    return body;
}

/** Save failures already shown to the user (a message, and the 422 messages under the fields). */
class ReportedFailure extends Error {}

async function save(state: CrudState, write: () => Promise<unknown>): Promise<unknown> {
    for (const key of Object.keys(state.errors)) {
        delete state.errors[key];
    }
    try {
        return await write();
    } catch (failure) {
        if (failure instanceof ApiError && failure.status === 422) {
            // `_` holds the messages about the whole record (the database refused it); the
            // others go under their fields.
            const { _: record, ...fields } = failure.errors;
            Object.assign(state.errors, fields);
            state.report(record !== undefined && record.length > 0 ? record.join(' ') : t('fix_errors'));
        } else {
            state.report(failure instanceof Error ? failure.message : String(failure));
        }
        // Rejecting keeps the form open with what the user typed.
        throw new ReportedFailure('save failed', { cause: failure });
    }
}

/**
 * fast-crud's own OK button awaits `submit()` without a catch, so a form that fails validation
 * (Naive rejects with the array of field errors) or a rejected save ends as an unhandled
 * rejection in the console. Both are already on screen; anything else still surfaces.
 */
async function submitForm({ submit }: { submit: () => Promise<unknown> }): Promise<void> {
    try {
        await submit();
    } catch (failure) {
        if (!Array.isArray(failure) && !(failure instanceof ReportedFailure)) {
            throw failure;
        }
    }
}

export function crudState(): CrudState {
    return { errors: reactive<Record<string, string[]>>({}), selected: ref<string[]>([]), report: () => undefined, details: () => undefined };
}

export function crudOptions(resource: ResourceMeta, state: CrudState): CreateCrudOptionsRet {
    const columns: Record<string, unknown> = {};
    const hasBulk = resource.can.delete || resource.actions.length > 0;
    if (hasBulk) {
        columns.__checked = {
            title: '',
            form: { show: false },
            column: { type: 'selection', align: 'center', width: 48, columnSetDisabled: true },
        };
    }
    if (resource.searchable) {
        columns.q = {
            title: t('search'),
            type: 'text',
            search: { show: true, component: { clearable: true, placeholder: '' } },
            column: { show: false, columnSetDisabled: true },
            form: { show: false },
        };
    }
    for (const field of resource.fields) {
        // hasMany children are listed on the row's detail, not as a column or a form field.
        if (field.type !== 'hasMany') {
            columns[field.name] = column(resource, field, state);
        }
    }
    const hasDetails = resource.fields.some((field) => field.type === 'hasMany');

    return {
        crudOptions: {
            request: {
                pageRequest: async (query: { page?: { currentPage?: number; pageSize?: number }; form?: Record<string, unknown>; sort?: { prop?: string; asc?: boolean } }) => {
                    const params = new URLSearchParams();
                    params.set('page', String(query.page?.currentPage ?? 1));
                    params.set('perPage', String(query.page?.pageSize ?? resource.perPage));
                    for (const [name, value] of Object.entries(query.form ?? {})) {
                        if (value === null || value === undefined || value === '') {
                            continue;
                        }
                        if (name === 'q') {
                            params.set('q', String(value));
                        } else {
                            params.set(`filter[${name}]`, typeof value === 'boolean' ? (value ? '1' : '0') : String(value));
                        }
                    }
                    if (query.sort?.prop) {
                        params.set('sort', query.sort.prop);
                        params.set('dir', query.sort.asc ? 'asc' : 'desc');
                    }
                    const page = await api.list(resource.slug, params);
                    state.selected.value = [];
                    return {
                        currentPage: page.meta.page,
                        pageSize: page.meta.perPage,
                        total: page.meta.total,
                        records: page.data.map(toRow),
                    };
                },
                addRequest: ({ form }: { form: Record<string, unknown> }) => save(state, () => api.create(resource.slug, payload(resource, form))),
                editRequest: ({ form, row }: { form: Record<string, unknown>; row: Row }) =>
                    save(state, () => api.update(resource.slug, row.__id, payload(resource, form))),
                delRequest: async ({ row }: { row: Row }) => {
                    try {
                        await api.remove(resource.slug, row.__id);
                    } catch (failure) {
                        state.report(failure instanceof Error ? failure.message : String(failure));
                        throw failure;
                    }
                },
            },
            table: {
                rowKey: (row: Row) => row.__id,
                checkedRowKeys: [],
                'onUpdate:checkedRowKeys': (keys: string[]) => {
                    state.selected.value = keys;
                },
                remote: true,
            },
            columns,
            search: {
                show: resource.searchable || resource.fields.some((field) => field.filterable),
                initialForm: {},
                options: { onsubmit: null },
            },
            actionbar: { buttons: { add: { show: resource.can.create, text: t('new', { resource: resource.singular }) } } },
            toolbar: { buttons: { export: { show: false }, columns: { show: false }, compact: { show: false } } },
            rowHandle: {
                width: hasDetails ? 250 : 180,
                fixed: 'right',
                buttons: {
                    view: { show: false },
                    details: { text: t('view'), size: 'small', secondary: true, order: 0, show: hasDetails, click: ({ row }: { row: Row }) => state.details(row) },
                    copy: { show: false },
                    edit: { size: 'small', type: 'primary', secondary: true, show: compute(({ row }: { row: Row }) => row.__can.update) },
                    remove: { size: 'small', type: 'error', secondary: true, show: compute(({ row }: { row: Row }) => row.__can.delete) },
                },
            },
            pagination: { pageSize: resource.perPage, showSizePicker: false, showQuickJumper: false },
            form: {
                wrapper: {
                    width: '640px',
                    dragenabled: false,
                    buttons: { copy: { show: false }, paste: { show: false }, reset: { show: false }, ok: { click: submitForm } },
                },
                col: { span: 24 },
                onsubmit: null,
                labelPlacement: 'top',
                labelAlign: 'left',
            },
            addForm: { wrapper: { title: t('new', { resource: resource.singular }) } },
            editForm: { wrapper: { title: t('edit_link') } },
            settings: { viewFormUseCellComponent: false },
        },
    } as unknown as CreateCrudOptionsRet;
}
