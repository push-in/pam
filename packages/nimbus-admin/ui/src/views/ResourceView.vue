<script setup lang="ts">
import { computed, getCurrentInstance, onMounted, ref, watch } from 'vue';
import { NButton, NDrawer, NDrawerContent, NSelect, useDialog, useMessage } from 'naive-ui';
import { useFs } from '@fast-crud/fast-crud';
import { useRoute, useRouter } from 'vue-router';
import { api, ApiError, type FieldMeta, type ResourceMeta } from '../api';
import { installCrud } from '../crud/install';
import { crudOptions, crudState, toRow, type Row } from '../crud/mapper';
import { t } from '../i18n';
import { meta, pageTitle } from '../state';
import MissingView from './MissingView.vue';
import HasManyTable from './HasManyTable.vue';

const props = defineProps<{ slug: string }>();

installCrud(getCurrentInstance()!.appContext.app);

const resource = computed<ResourceMeta | null>(() => meta.value?.resources.find((candidate) => candidate.slug === props.slug) ?? null);
const state = crudState();
const message = useMessage();
const dialog = useDialog();
state.report = (text) => message.error(text);
const action = ref<string | null>(null);
const running = ref(false);
const route = useRoute();
const router = useRouter();
const detail = ref<Row | null>(null);
state.details = (row) => {
    detail.value = row;
};

/** hasMany fields whose child resource the user may list (the server leaves the others out). */
const children = computed(() => {
    const list: { field: FieldMeta; child: ResourceMeta }[] = [];
    for (const field of resource.value?.fields ?? []) {
        const child = meta.value?.resources.find((candidate) => candidate.slug === field.relation?.resource);
        if (field.type === 'hasMany' && child !== undefined && field.relation?.field !== undefined) {
            list.push({ field, child });
        }
    }
    return list;
});

pageTitle.value = resource.value?.label ?? t('not_found');

// An unknown slug renders MissingView; fast-crud still gets a valid, empty description.
const EMPTY: ResourceMeta = {
    slug: props.slug, label: '', singular: '', primaryKey: 'id', perPage: 25, searchable: false,
    defaultSort: { field: 'id', dir: 'desc' }, fields: [], actions: [], can: { create: false, update: false, delete: false },
};

const { crudRef, crudBinding, crudExpose } = useFs({
    createCrudOptions: () => crudOptions(resource.value ?? EMPTY, state),
});

watch(state.selected, (keys) => {
    crudBinding.value.table.checkedRowKeys = keys;
});

const bulkActions = computed(() => {
    const current = resource.value;
    if (current === null) {
        return [];
    }
    const list = current.actions.map((candidate) => ({ value: candidate.name, label: candidate.label, confirm: candidate.confirm }));
    if (current.can.delete) {
        list.push({ value: 'delete', label: t('delete'), confirm: true });
    }
    return list;
});

async function runBulk(): Promise<void> {
    const current = resource.value;
    const chosen = bulkActions.value.find((candidate) => candidate.value === action.value);
    if (current === null || chosen === undefined) {
        return;
    }
    if (state.selected.value.length === 0) {
        message.warning(t('nothing_selected'));
        return;
    }
    const go = async () => {
        running.value = true;
        try {
            const result = await api.bulk(current.slug, chosen.value, state.selected.value);
            message.success(result.message);
            state.selected.value = [];
            await crudExpose.doRefresh();
        } catch (failure) {
            message.error(failure instanceof ApiError ? failure.message : String(failure));
        } finally {
            running.value = false;
        }
    };
    if (!chosen.confirm) {
        await go();
        return;
    }
    dialog.warning({
        title: chosen.label,
        content: chosen.value === 'delete' ? t('bulk_delete_confirm') : t('bulk_confirm', { action: chosen.label, count: state.selected.value.length }),
        positiveText: chosen.label,
        negativeText: t('cancel'),
        onPositiveClick: go,
    });
}

/**
 * `?new=1&with.<field>=<value>` opens the create form with those form fields set (the "New"
 * button of a parent's children); `?edit=<id>` opens the record's edit form. The query is then
 * dropped, so going back does not open the form again.
 */
async function openFromQuery(): Promise<void> {
    const current = resource.value;
    const query = route.query;
    if (current === null || (query.new === undefined && query.edit === undefined)) {
        return;
    }
    void router.replace({ query: {} });
    if (query.new === '1' && current.can.create) {
        const row: Record<string, unknown> = {};
        for (const field of current.fields) {
            const value = query[`with.${field.name}`];
            if (field.form && !field.readonly && typeof value === 'string') {
                row[field.name] = value;
            }
        }
        await crudExpose.openAdd({ row });
    } else if (typeof query.edit === 'string' && query.edit !== '') {
        try {
            const item = (await api.show(current.slug, query.edit)).data;
            if (item.can.update) {
                await crudExpose.openEdit({ row: toRow(item) });
            }
        } catch (failure) {
            message.error(failure instanceof ApiError ? failure.message : String(failure));
        }
    }
}

onMounted(() => {
    if (resource.value !== null) {
        void crudExpose.doRefresh();
        void openFromQuery();
    }
});
</script>

<template>
    <MissingView v-if="resource === null" />
    <section v-else class="na-page">
        <FsUiContext>
            <div class="na-crud">
                <fs-crud ref="crudRef" v-bind="crudBinding">
                    <template #actionbar-right>
                        <div v-if="bulkActions.length > 0" class="na-bulk">
                            <span class="na-muted">{{ t('selected', { count: state.selected.value.length }) }}</span>
                            <NSelect
                                v-model:value="action"
                                :options="bulkActions"
                                :placeholder="t('with_selected')"
                                size="small"
                                style="width: 200px"
                                :aria-label="t('with_selected')"
                            />
                            <NButton size="small" :disabled="action === null || state.selected.value.length === 0" :loading="running" @click="runBulk">
                                {{ t('apply') }}
                            </NButton>
                        </div>
                    </template>
                </fs-crud>
            </div>
        </FsUiContext>
        <NDrawer :show="detail !== null" :width="720" placement="right" @update:show="(open: boolean) => { if (!open) detail = null; }">
            <NDrawerContent v-if="detail !== null" :title="detail.__title" closable>
                <HasManyTable v-for="entry in children" :key="entry.field.name" :field="entry.field" :child="entry.child" :parent-id="detail.__id" />
            </NDrawerContent>
        </NDrawer>
    </section>
</template>

<style scoped>
.na-crud :deep(.na-file-cell) {
    width: 32px;
    height: 32px;
    object-fit: cover;
    border-radius: 4px;
    vertical-align: middle;
}

.na-crud :deep(.na-field-error) {
    color: #d03050;
}
</style>
