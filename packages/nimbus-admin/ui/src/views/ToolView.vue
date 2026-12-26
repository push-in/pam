<script setup lang="ts">
import { computed, defineAsyncComponent } from 'vue';
import { meta } from '../state';
import { toolViews } from '../tools';
import MissingView from './MissingView.vue';

const props = defineProps<{ name: string }>();

const tool = computed(() => meta.value?.tools.find((candidate) => candidate.name === props.name) ?? null);
const view = computed(() => {
    const loader = toolViews[props.name];
    return tool.value === null || loader === undefined ? null : defineAsyncComponent(loader);
});
</script>

<template>
    <component :is="view" v-if="view !== null && tool !== null" :tool="tool" />
    <MissingView v-else />
</template>
