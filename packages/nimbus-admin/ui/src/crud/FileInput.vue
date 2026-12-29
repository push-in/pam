<script setup lang="ts">
/**
 * Form control of a `file` or `image` field. The value is the stored path (kept as it is), a
 * `File` the user picked (sent as multipart/form-data) or null (the file is removed on save).
 * The server checks the type and the size again; `accept` here only filters the file dialog.
 */
import { computed, onBeforeUnmount, ref, watch } from 'vue';
import { NButton } from 'naive-ui';
import { t } from '../i18n';

const props = defineProps<{
    modelValue: string | File | null | undefined;
    accept: string[];
    image: boolean;
    /** The link of the stored file, from the record. */
    current: { url: string | null; name: string } | undefined;
    disabled?: boolean;
}>();
const emit = defineEmits<{ 'update:modelValue': [value: string | File | null] }>();

const input = ref<HTMLInputElement | null>(null);
const preview = ref<string | null>(null);

const picked = computed(() => (props.modelValue instanceof File ? props.modelValue : null));
const stored = computed(() => (typeof props.modelValue === 'string' && props.modelValue !== '' ? props.current : undefined));

watch(
    picked,
    (file) => {
        if (preview.value !== null) {
            URL.revokeObjectURL(preview.value);
        }
        preview.value = file !== null && props.image && file.type.startsWith('image/') ? URL.createObjectURL(file) : null;
    },
    { immediate: true },
);
onBeforeUnmount(() => {
    if (preview.value !== null) {
        URL.revokeObjectURL(preview.value);
    }
});

function choose(event: Event): void {
    const file = (event.target as HTMLInputElement).files?.[0];
    if (file !== undefined) {
        emit('update:modelValue', file);
    }
}

function remove(): void {
    if (input.value !== null) {
        input.value.value = '';
    }
    emit('update:modelValue', null);
}
</script>

<template>
    <div class="na-file">
        <img v-if="preview !== null" :src="preview" alt="" class="na-file-thumb" />
        <a v-else-if="stored?.url" :href="stored.url" target="_blank" rel="noopener noreferrer" class="na-file-current">
            <img v-if="image" :src="stored.url" :alt="stored.name" class="na-file-thumb" />
            <span v-else>{{ stored.name }}</span>
        </a>
        <span v-else-if="stored !== undefined" class="na-file-current">{{ stored.name }}</span>
        <span v-if="picked !== null" class="na-file-name">{{ picked.name }}</span>
        <div class="na-file-actions">
            <label class="na-file-choose">
                <input
                    ref="input"
                    type="file"
                    class="na-file-input"
                    :accept="accept.length > 0 ? accept.join(',') : undefined"
                    :disabled="disabled"
                    @change="choose"
                />
                <span>{{ t('file_choose') }}</span>
            </label>
            <NButton v-if="(picked !== null || stored !== undefined) && !disabled" size="small" secondary type="error" @click="remove">
                {{ t('file_remove') }}
            </NButton>
        </div>
    </div>
</template>

<style scoped>
.na-file {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    gap: 8px 12px;
}
.na-file-thumb {
    width: 64px;
    height: 64px;
    object-fit: cover;
    border-radius: 4px;
    display: block;
}
.na-file-actions {
    display: flex;
    gap: 8px;
}
.na-file-choose {
    position: relative;
    display: inline-flex;
    align-items: center;
    padding: 0 12px;
    height: 28px;
    border: 1px solid currentColor;
    border-radius: 3px;
    cursor: pointer;
    font-size: 14px;
    opacity: 0.85;
}
.na-file-choose:focus-within {
    outline: 2px solid currentColor;
    outline-offset: 2px;
}
.na-file-input {
    position: absolute;
    inset: 0;
    opacity: 0;
    cursor: pointer;
}
</style>
