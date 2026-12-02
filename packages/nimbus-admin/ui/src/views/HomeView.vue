<script setup lang="ts">
import { computed } from 'vue';
import { RouterLink } from 'vue-router';
import { t } from '../i18n';
import { meta, pageTitle } from '../state';
import { toolViews } from '../tools';

pageTitle.value = t('dashboard');

const resources = computed(() => meta.value?.resources ?? []);
const tools = computed(() => (meta.value?.tools ?? []).filter((tool) => tool.name in toolViews));
</script>

<template>
    <section class="na-page">
        <h1 class="na-page-title">{{ t('navigation') }}</h1>
        <p v-if="resources.length === 0 && tools.length === 0" class="na-muted">{{ t('nothing_here') }}</p>
        <ul class="na-home">
            <li v-for="resource in resources" :key="resource.slug">
                <RouterLink :to="`/resources/${resource.slug}`">{{ resource.label }}</RouterLink>
            </li>
            <li v-for="tool in tools" :key="tool.name">
                <RouterLink :to="`/tools/${tool.name}`">{{ tool.label }}</RouterLink>
            </li>
        </ul>
    </section>
</template>

<style scoped>
.na-home {
    list-style: none;
    margin: 0;
    padding: 0;
    display: grid;
    grid-template-columns: repeat(auto-fill, minmax(220px, 1fr));
    gap: 12px;
}

.na-home a {
    display: block;
    padding: 16px;
    border: 1px solid var(--na-border);
    border-radius: 6px;
    background: var(--na-container);
    color: var(--na-text);
    text-decoration: none;
    font-weight: 600;
}

.na-home a:hover,
.na-home a:focus-visible {
    border-color: var(--na-primary);
}
</style>
