<script setup lang="ts">
/**
 * The children of a `hasMany` field on the parent's detail: the child resource's own list
 * (`filter[back]=parentId`), paginated by the server, with its list columns. "Edit" and "New"
 * open the child resource's page with its form, the new one with the parent already chosen.
 */
import { computed, h, onMounted, reactive, ref, watch } from 'vue';
import { NButton, NDataTable, type DataTableColumns } from 'naive-ui';
import { useRouter } from 'vue-router';
import { api, ApiError, type FieldMeta, type Item, type ResourceMeta } from '../api';
import { t } from '../i18n';

const props = defineProps<{ field: FieldMeta; child: ResourceMeta; parentId: string }>();

const router = useRouter();
const rows = ref<Item[]>([]);
const loading = ref(false);
const failure = ref('');
const pagination = reactive({ page: 1, pageSize: props.child.perPage, itemCount: 0 });
const back = computed(() => props.field.relation?.field ?? '');

function open(query: Record<string, string>): void {
    void router.push({ name: 'resource', params: { slug: props.child.slug }, query });
}

const columns = computed<DataTableColumns<Item>>(() => [
    // The back-reference is the parent itself on every row.
    ...props.child.fields
        .filter((field) => field.list && field.name !== back.value)
        .map((field) => ({
            key: field.name,
            title: field.label,
            ellipsis: true,
            render: (row: Item) => {
                const text = row.display[field.name] ?? '';
                return h('span', { title: text === '' ? undefined : text }, text);
            },
        })),
    {
        key: '__edit',
        title: '',
        width: 96,
        render: (row: Item) =>
            row.can.update
                ? h(NButton, { size: 'small', type: 'primary', secondary: true, onClick: () => open({ edit: row.id }) }, () => t('edit_link'))
                : null,
    },
]);

async function load(page: number): Promise<void> {
    loading.value = true;
    failure.value = '';
    try {
        const query = new URLSearchParams({ page: String(page), perPage: String(pagination.pageSize) });
        query.set(`filter[${back.value}]`, props.parentId);
        const result = await api.list(props.child.slug, query);
        rows.value = result.data;
        pagination.page = result.meta.page;
        pagination.itemCount = result.meta.total;
    } catch (error) {
        failure.value = error instanceof ApiError || error instanceof Error ? error.message : String(error);
    } finally {
        loading.value = false;
    }
}

watch(() => props.parentId, () => void load(1));
onMounted(() => void load(1));
</script>

<template>
    <section class="na-children" :aria-label="field.label">
        <header class="na-children-head">
            <h3>{{ field.label }}</h3>
            <NButton v-if="child.can.create" size="small" type="primary" @click="open({ new: '1', [`with.${back}`]: parentId })">
                {{ t('new', { resource: child.singular }) }}
            </NButton>
        </header>
        <p v-if="failure !== ''" class="na-field-error" role="alert">{{ failure }}</p>
        <NDataTable
            remote
            size="small"
            :columns="columns"
            :data="rows"
            :loading="loading"
            :pagination="pagination"
            :row-key="(row: Item) => row.id"
            @update:page="load"
        >
            <template #empty>{{ t('empty') }}</template>
        </NDataTable>
    </section>
</template>

<style scoped>
.na-children + .na-children {
    margin-top: 24px;
}

.na-children-head {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 12px;
    margin-bottom: 8px;
}

.na-children-head h3 {
    margin: 0;
    font-size: 15px;
    font-weight: 600;
}

.na-field-error {
    color: #d03050;
}
</style>
