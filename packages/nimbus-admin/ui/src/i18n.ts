/**
 * Texts of the admin. They come from the server (`meta.messages`: the en or pt_BR set plus
 * the application's overrides), so the bundle carries no translation tables.
 */
import { reactive } from 'vue';

const messages = reactive<Record<string, string>>({});

export function setMessages(next: Record<string, string>): void {
    Object.assign(messages, next);
}

/** `t('records', { count: 3 })` replaces `:count`; unknown keys come back as the key. */
export function t(key: string, replace: Record<string, string | number> = {}): string {
    let text = messages[key] ?? key;
    for (const [name, value] of Object.entries(replace)) {
        text = text.split(`:${name}`).join(String(value));
    }
    return text;
}

/** fast-crud's own keys, answered with the admin texts. */
const FAST_CRUD: Record<string, string> = {
    'fs.actionbar.add': 'create',
    'fs.addForm.title': 'create',
    'fs.editForm.title': 'edit_link',
    'fs.viewForm.title': 'view',
    'fs.rowHandle.title': 'actions',
    'fs.rowHandle.edit.text': 'edit_link',
    'fs.rowHandle.view.text': 'view',
    'fs.rowHandle.copy.text': 'copy',
    'fs.rowHandle.remove.text': 'delete',
    'fs.rowHandle.remove.confirmTitle': 'delete',
    'fs.rowHandle.remove.confirmMessage': 'delete_confirm_generic',
    'fs.rowHandle.remove.success': 'deleted_generic',
    'fs.rowHandle.remove.confirmText': 'delete',
    'fs.rowHandle.remove.cancelText': 'cancel',
    'fs.form.cancel': 'cancel',
    'fs.form.ok': 'save',
    'fs.form.reset': 'clear',
    'fs.search.search.text': 'search',
    'fs.search.reset.text': 'clear',
    'fs.search.error.message': 'fix_errors',
    'fs.search.tabs.all': 'all',
    'fs.search.container.collapseButton.text.collapse': 'less_filters',
    'fs.search.container.collapseButton.text.expand': 'more_filters',
    'fs.toolbar.search.title': 'filter',
    'fs.toolbar.refresh.title': 'refresh',
    'fs.toolbar.compact.title': 'compact',
    'fs.toolbar.columns.title': 'columns',
    'fs.toolbar.columnFilter.title': 'columns',
    'fs.component.select.placeholder': 'choose',
    'fs.pagination.showTotal': 'results_total',
};

function fastCrudText(key: string, args?: unknown): string {
    const mapped = FAST_CRUD[key];
    let text = mapped === undefined ? key.split('.').pop() ?? key : t(mapped);
    const values = Array.isArray(args) ? args : args === undefined ? [] : [args];
    // fast-crud passes positional values; the admin texts use `:name` placeholders.
    let next = 0;
    return text.replace(/:[a-z_]+/g, (placeholder) => (next < values.length ? String(values[next++]) : placeholder));
}

/** The minimal vue-i18n shape fast-crud reads (`global.availableLocales` and `global.t`). */
export const fastCrudI18n = { global: { availableLocales: [] as string[], t: fastCrudText } };
