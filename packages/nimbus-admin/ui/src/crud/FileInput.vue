<script setup lang="ts">
/**
 * The form control of a `file` field. The value is the current file's URL (a string), a File
 * the user picked, or null once the user removed the current file. The server checks the
 * type and the size; `accept` only narrows the browser's file picker.
 */
import { computed } from 'vue';
import { NCheckbox } from 'naive-ui';
import { t } from '../i18n';

const props = defineProps<{
    modelValue?: string | File | null;
    accept?: string[];
    image?: boolean;
    removable?: boolean;
    disabled?: boolean;
}>();
const emit = defineEmits<{ 'update:modelValue': [value: string | File | null] }>();

// The URL the record had when the form opened, kept to undo a removal.
const initial: string | null = typeof props.modelValue === 'string' && props.modelValue !== '' ? props.modelValue : null;
const current = computed(() => (typeof props.modelValue === 'string' && props.modelValue !== '' ? props.modelValue : null));
const picked = computed(() => (props.modelValue instanceof File ? props.modelValue : null));
const removed = computed(() => props.modelValue === null && initial !== null);
// The stored file's name: the `path` of a signed local URL, or the last segment of the URL.
const currentName = computed(() => {
    if (current.value === null) {
        return '';
    }
    const url = new URL(current.value, window.location.origin);
    const path = url.searchParams.get('path') ?? url.pathname;
    return decodeURIComponent(path.split('/').pop() ?? '');
});

function choose(event: Event): void {
    const file = (event.target as HTMLInputElement).files?.[0];
    if (file !== undefined) {
        emit('update:modelValue', file);
    }
}

function toggleRemove(remove: boolean): void {
    emit('update:modelValue', remove ? null : initial);
}
</script>

<template>
    <div class="na-file">
        <a v-if="current !== null" class="na-file-current" :href="current" target="_blank" rel="noopener noreferrer">
            <img v-if="image" :src="current" alt="" class="na-file-thumb" />
            <span>{{ currentName }}</span>
        </a>
        <input
            type="file"
            class="na-file-input"
            :accept="accept && accept.length > 0 ? accept.join(',') : undefined"
            :disabled="disabled || removed"
            @change="choose"
        />
        <span v-if="picked !== null" class="na-muted">{{ picked.name }} ({{ Math.ceil(picked.size / 1024) }} KB)</span>
        <NCheckbox v-if="removable && initial !== null && picked === null" :checked="removed" :disabled="disabled" @update:checked="toggleRemove">
            {{ t('remove_file') }}
        </NCheckbox>
    </div>
</template>

<style scoped>
.na-file {
    display: flex;
    flex-direction: column;
    gap: 6px;
    align-items: flex-start;
}

.na-file-current {
    display: inline-flex;
    align-items: center;
    gap: 8px;
}

.na-file-thumb {
    width: 48px;
    height: 48px;
    object-fit: cover;
    border-radius: 4px;
}
</style>
