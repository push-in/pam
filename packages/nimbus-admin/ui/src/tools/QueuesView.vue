<script setup lang="ts">
/**
 * Queues tool (backend: pushinbr/nimbus-queue-dashboard). Polls the overview every 5 s while
 * the page is visible and this view is open; stops when the tab is hidden or the view closes.
 */
import { computed, h, onBeforeUnmount, onMounted, ref, watch } from 'vue';
import { NButton, NDataTable, NTab, NTabs, useDialog, useMessage, type DataTableColumns } from 'naive-ui';
import { ApiError, request, type ToolMeta } from '../api';
import { t } from '../i18n';
import { pageTitle } from '../state';

interface Point {
    t: number | string;
    processed: number;
    failed: number;
    avgMs: number | null;
}

interface Queue {
    name: string;
    driver: string;
    counts: { pending: number; delayed: number; running: number; failed: number };
    throughput: { window: number; processed: number; failed: number; perMinute: number; avgMs: number | null; series: Point[] };
}

interface Job {
    id: string;
    name: string | null;
    attempts: number;
    maxAttempts: number | null;
    availableAt: string | number | null;
    leaseUntil: string | number | null;
    failure: string | null;
    failedAt: string | number | null;
}

type JobState = 'pending' | 'delayed' | 'running' | 'failed';

const STATES: JobState[] = ['pending', 'delayed', 'running', 'failed'];
const INTERVAL = 5000;

const props = defineProps<{ tool: ToolMeta }>();

pageTitle.value = props.tool.label;

const message = useMessage();
const dialog = useDialog();
const queues = ref<Queue[]>([]);
const canManage = ref(false);
const generatedAt = ref<string | number | null>(null);
const error = ref<string | null>(null);
const current = ref<string | null>(null);
const jobState = ref<JobState>('pending');
const jobs = ref<Job[]>([]);
const checked = ref<string[]>([]);
const busy = ref(false);
let timer: ReturnType<typeof setTimeout> | null = null;
let alive = true;

const base = props.tool.endpoint.replace(/\/$/, '');
const queue = computed(() => queues.value.find((candidate) => candidate.name === current.value) ?? null);

function when(value: string | number | null): string {
    if (value === null || value === '') {
        return '';
    }
    const date = typeof value === 'number' ? new Date(value < 1e12 ? value * 1000 : value) : new Date(value);
    return Number.isNaN(date.getTime()) ? String(value) : date.toLocaleString(undefined, { dateStyle: 'short', timeStyle: 'medium' });
}

async function loadJobs(): Promise<void> {
    if (current.value === null) {
        jobs.value = [];
        return;
    }
    const url = `${base}/${encodeURIComponent(current.value)}/jobs?state=${jobState.value}&limit=50`;
    const result = await request<{ data: Job[] }>('GET', url);
    jobs.value = result.data;
    const ids = new Set(result.data.map((job) => job.id));
    checked.value = checked.value.filter((id) => ids.has(id));
}

async function load(): Promise<void> {
    try {
        const overview = await request<{ queues: Queue[]; generatedAt: string | number; canManage: boolean }>('GET', base);
        queues.value = overview.queues;
        canManage.value = overview.canManage;
        generatedAt.value = overview.generatedAt;
        if (current.value === null || !overview.queues.some((candidate) => candidate.name === current.value)) {
            current.value = overview.queues[0]?.name ?? null;
        }
        await loadJobs();
        error.value = null;
    } catch (failure) {
        error.value = failure instanceof Error ? failure.message : String(failure);
    }
}

function stop(): void {
    if (timer !== null) {
        clearTimeout(timer);
        timer = null;
    }
}

async function tick(): Promise<void> {
    stop();
    if (!alive || document.visibilityState !== 'visible') {
        return;
    }
    await load();
    if (alive && document.visibilityState === 'visible') {
        timer = setTimeout(tick, INTERVAL);
    }
}

function onVisibility(): void {
    if (document.visibilityState === 'visible') {
        void tick();
    } else {
        stop();
    }
}

onMounted(() => {
    document.addEventListener('visibilitychange', onVisibility);
    void tick();
});

onBeforeUnmount(() => {
    alive = false;
    stop();
    document.removeEventListener('visibilitychange', onVisibility);
});

watch([current, jobState], () => {
    checked.value = [];
    void loadJobs().catch((failure) => {
        error.value = failure instanceof Error ? failure.message : String(failure);
    });
});

async function manage(method: string, path: string, body: unknown, key: 'retried' | 'forgotten'): Promise<void> {
    if (queue.value === null) {
        return;
    }
    busy.value = true;
    try {
        const result = await request<Record<string, number>>(method, `${base}/${encodeURIComponent(queue.value.name)}${path}`, body);
        message.success(t(key === 'retried' ? 'queue_retried' : 'queue_forgotten', { count: result[key] ?? 0 }));
        checked.value = [];
        await load();
    } catch (failure) {
        message.error(failure instanceof ApiError ? failure.message : String(failure));
    } finally {
        busy.value = false;
    }
}

const retryOne = (id: string) => manage('POST', `/failed/${encodeURIComponent(id)}/retry`, undefined, 'retried');
const forgetOne = (id: string) => manage('DELETE', `/failed/${encodeURIComponent(id)}`, undefined, 'forgotten');

function bulk(kind: 'retry' | 'forget', all: boolean): void {
    const body = all ? { all: true } : { ids: checked.value };
    const run = () => manage('POST', `/failed/${kind}`, body, kind === 'retry' ? 'retried' : 'forgotten');
    if (kind === 'retry' && !all) {
        void run();
        return;
    }
    dialog.warning({
        title: t(kind === 'retry' ? 'queue_retry_all' : all ? 'queue_forget_all' : 'queue_forget'),
        content: t(all ? 'queue_confirm_all' : 'queue_confirm_selected', { count: checked.value.length }),
        positiveText: t('confirm'),
        negativeText: t('cancel'),
        onPositiveClick: run,
    });
}

const columns = computed<DataTableColumns<Job>>(() => {
    const list: DataTableColumns<Job> = [];
    const failed = jobState.value === 'failed';
    if (failed && canManage.value) {
        list.push({ type: 'selection' });
    }
    list.push(
        { title: t('queue_job_id'), key: 'id', width: 120, ellipsis: { tooltip: true }, render: (job) => h('span', { class: 'na-mono' }, job.id) },
        { title: t('queue_job_name'), key: 'name', minWidth: 160, ellipsis: { tooltip: true }, render: (job) => job.name ?? '' },
        { title: t('queue_attempts'), key: 'attempts', width: 100, render: (job) => (job.maxAttempts === null ? String(job.attempts) : `${job.attempts} / ${job.maxAttempts}`) },
    );
    if (failed) {
        list.push(
            { title: t('queue_failed_at'), key: 'failedAt', width: 190, render: (job) => when(job.failedAt) },
            { title: t('queue_failure'), key: 'failure', minWidth: 220, ellipsis: { tooltip: true }, render: (job) => h('span', { class: 'na-mono' }, job.failure ?? '') },
        );
        if (canManage.value) {
            list.push({
                title: t('actions'),
                key: 'actions',
                width: 170,
                render: (job) =>
                    h('div', { class: 'na-bulk' }, [
                        h(NButton, { size: 'tiny', disabled: busy.value, onClick: () => retryOne(job.id) }, { default: () => t('queue_retry') }),
                        h(NButton, { size: 'tiny', type: 'error', ghost: true, disabled: busy.value, onClick: () => forgetOne(job.id) }, { default: () => t('queue_forget') }),
                    ]),
            });
        }
    } else {
        list.push({
            title: jobState.value === 'running' ? t('queue_lease_until') : t('queue_available_at'),
            key: 'when',
            width: 200,
            render: (job) => when(jobState.value === 'running' ? job.leaseUntil : job.availableAt),
        });
    }
    return list;
});

/** 60 one-minute bars: processed in the primary color, failed stacked in red. */
const bars = computed(() => {
    const series = queue.value?.throughput.series ?? [];
    const peak = Math.max(1, ...series.map((point) => point.processed + point.failed));
    const width = 600 / Math.max(series.length, 60);
    return series.map((point, index) => {
        const ok = (point.processed / peak) * 46;
        const ko = (point.failed / peak) * 46;
        return { x: index * width + 1, width: Math.max(width - 2, 1), ok, ko, label: `${when(point.t)}: ${point.processed} / ${point.failed}` };
    });
});

const tabLabel = (state: JobState) => `${t(`queue_${state}`)} (${queue.value?.counts[state] ?? 0})`;
</script>

<template>
    <section class="na-page">
        <p v-if="error !== null" role="alert" class="na-field-error">{{ error }}</p>
        <p v-if="queues.length === 0 && error === null" class="na-muted">{{ t('queue_none') }}</p>

        <div class="na-queues">
            <button
                v-for="item in queues"
                :key="item.name"
                type="button"
                class="na-queue"
                :class="{ active: item.name === current }"
                :aria-pressed="item.name === current"
                @click="current = item.name"
            >
                <span class="na-queue-name">{{ item.name }} <span class="na-muted">{{ item.driver }}</span></span>
                <span class="na-counts">
                    <span v-for="state in STATES" :key="state" class="na-count">
                        <strong :class="{ 'na-field-error': state === 'failed' && item.counts.failed > 0 }">{{ item.counts[state] }}</strong>
                        <span class="na-muted">{{ t(`queue_${state}`) }}</span>
                    </span>
                </span>
            </button>
        </div>

        <div v-if="queue !== null" class="na-crud">
            <div class="na-throughput">
                <span>{{ t('queue_processed_hour', { count: queue.throughput.processed }) }}</span>
                <span>{{ t('queue_failed_hour', { count: queue.throughput.failed }) }}</span>
                <span>{{ t('queue_per_minute', { count: queue.throughput.perMinute.toFixed(1) }) }}</span>
                <span v-if="queue.throughput.avgMs !== null">{{ t('queue_avg_ms', { ms: Math.round(queue.throughput.avgMs) }) }}</span>
                <span v-if="generatedAt !== null" class="na-muted">{{ t('queue_updated', { time: when(generatedAt) }) }}</span>
            </div>
            <svg class="na-bars" viewBox="0 0 600 48" preserveAspectRatio="none" role="img" :aria-label="t('queue_series')">
                <g v-for="(bar, index) in bars" :key="index">
                    <title>{{ bar.label }}</title>
                    <rect class="ok" :x="bar.x" :y="48 - bar.ok - bar.ko" :width="bar.width" :height="bar.ok" />
                    <rect class="ko" :x="bar.x" :y="48 - bar.ko" :width="bar.width" :height="bar.ko" />
                </g>
            </svg>

            <NTabs v-model:value="jobState" type="line">
                <NTab v-for="state in STATES" :key="state" :name="state">{{ tabLabel(state) }}</NTab>
            </NTabs>
            <div v-if="jobState === 'failed' && canManage" class="na-bulk" style="margin: 8px 0">
                <NButton size="small" :disabled="busy || checked.length === 0" @click="bulk('retry', false)">{{ t('queue_retry_selected') }}</NButton>
                <NButton size="small" :disabled="busy || checked.length === 0" @click="bulk('forget', false)">{{ t('queue_forget_selected') }}</NButton>
                <NButton size="small" :disabled="busy || queue.counts.failed === 0" @click="bulk('retry', true)">{{ t('queue_retry_all') }}</NButton>
                <NButton size="small" type="error" ghost :disabled="busy || queue.counts.failed === 0" @click="bulk('forget', true)">{{ t('queue_forget_all') }}</NButton>
            </div>
            <NDataTable
                v-model:checked-row-keys="checked"
                :columns="columns"
                :data="jobs"
                :row-key="(job: Job) => job.id"
                size="small"
                :bordered="false"
            />
        </div>
    </section>
</template>

<style scoped>
.na-queues {
    display: grid;
    grid-template-columns: repeat(auto-fill, minmax(320px, 1fr));
    gap: 12px;
}

.na-queue {
    text-align: left;
    font: inherit;
    color: inherit;
    background: var(--na-container);
    border: 1px solid var(--na-border);
    border-radius: 6px;
    padding: 12px;
    cursor: pointer;
    display: flex;
    flex-direction: column;
    gap: 8px;
}

.na-queue.active {
    border-color: var(--na-primary);
    box-shadow: inset 0 0 0 1px var(--na-primary);
}

.na-queue-name {
    font-weight: 600;
}

.na-throughput {
    display: flex;
    flex-wrap: wrap;
    gap: 16px;
    margin-bottom: 8px;
    font-variant-numeric: tabular-nums;
}

.na-field-error {
    color: #d03050;
}
</style>
