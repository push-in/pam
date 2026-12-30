/**
 * Registers fast-crud with its Naive UI adapter and the Naive components the adapter resolves
 * by name. Only the components the admin's field types render are registered, so the rest of
 * Naive UI stays out of the bundle.
 */
import type { App } from 'vue';
import {
    create,
    NButton,
    NButtonGroup,
    NCard,
    NCheckbox,
    NCol,
    NDataTable,
    NDatePicker,
    NDivider,
    NDrawer,
    NDrawerContent,
    NDropdown,
    NForm,
    NFormItem,
    NInput,
    NInputNumber,
    NModal,
    NPagination,
    NPopover,
    NRow,
    NSelect,
    NSpin,
    NSwitch,
    NTag,
    NTimePicker,
    NTooltip,
} from 'naive-ui';
import { FastCrud } from '@fast-crud/fast-crud';
import UiNaive from '@fast-crud/ui-naive';
import { uiContext } from '@fast-crud/ui-interface';
import '@fast-crud/fast-crud/dist/style.css';
import '@fast-crud/ui-naive/dist/style.css';
import { fastCrudI18n } from '../i18n';
import FileInput from './FileInput.vue';

const installed = new WeakSet<App>();

/** Called by the resource view, so fast-crud loads with the first resource page only. */
export function installCrud(app: App): void {
    if (installed.has(app)) {
        return;
    }
    installed.add(app);
    app.use(
        create({
            components: [
                NButton, NButtonGroup, NCard, NCheckbox, NCol, NDataTable, NDatePicker, NDivider, NDrawer, NDrawerContent, NDropdown, NForm,
                NFormItem, NInput, NInputNumber, NModal, NPagination, NPopover, NRow, NSelect, NSpin, NSwitch, NTag,
                NTimePicker, NTooltip,
            ],
        }),
    );
    app.use(UiNaive);
    // The adapter's validateWrap hands NForm.validate() a callback and drops the promise it also
    // returns, which Naive rejects as well: each invalid save left an unhandled rejection. Same
    // contract (resolve true, reject with the field errors) through that promise alone.
    uiContext.get().form.validateWrap = async (form: { validate: () => Promise<unknown> }) => {
        await form.validate();
        return true;
    };
    app.use(FastCrud, { i18n: fastCrudI18n });
    // The form control of `file` and `image` fields, resolved by name like the Naive ones.
    app.component('NaFileInput', FileInput);
}
