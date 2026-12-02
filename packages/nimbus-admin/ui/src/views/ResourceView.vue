<script setup lang="ts">
import { computed, getCurrentInstance, onMounted, ref, watch } from 'vue';
import { NButton, NSelect, useDialog, useMessage } from 'naive-ui';
import { useFs } from '@fast-crud/fast-crud';
import { api, ApiError, type ResourceMeta } from '../api';
import { installCrud } from '../crud/install';
import { crudOptions, crudState } from '../crud/mapper';
import { t } from '../i18n';
import { meta, pageTitle } from '../state';
import MissingView from './MissingView.vue';

const props = defineProps<{ slug: string }>();

installCrud(getCurrentInstance()!.appContext.app);

const resource = computed<ResourceMeta | null>(() => meta.value?.resources.find((candidate) => candidate.slug === props.slug) ?? null);
const state = crudState();
const message = useMessage();
const dialog = useDialog();
state.report = (text) => message.error(text);
const action = ref<string | null>(null);
const running = ref(false);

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

onMounted(() => {
    if (resource.value !== null) {
        void crudExpose.doRefresh();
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
    </section>
</template>

<style scoped>
.na-crud :deep(.na-field-error) {
    color: #d03050;
}
</style>
