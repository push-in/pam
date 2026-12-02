<!--
  Adapted from soybean-admin's AdminLayout (packages/materials/src/libs/admin-layout),
  https://github.com/soybeanjs/soybean-admin, MIT License, Copyright (c) 2021 Soybean.
  Changes: vertical mode and content scroll only, no tab bar or footer, plain CSS instead of
  UnoCSS utilities.
-->
<script setup lang="ts">
import { computed } from 'vue';

defineOptions({ name: 'AdminLayout' });

const props = withDefaults(
    defineProps<{
        isMobile?: boolean;
        headerHeight?: number;
        siderCollapse?: boolean;
        siderWidth?: number;
        siderCollapsedWidth?: number;
        maxZIndex?: number;
    }>(),
    { isMobile: false, headerHeight: 56, siderCollapse: false, siderWidth: 220, siderCollapsedWidth: 64, maxZIndex: 100 },
);

const emit = defineEmits<{ (e: 'update:siderCollapse', collapse: boolean): void }>();

const cssVars = computed(() => ({
    '--soy-header-height': `${props.headerHeight}px`,
    '--soy-header-z-index': props.maxZIndex - 3,
    '--soy-sider-width': `${props.siderWidth}px`,
    '--soy-sider-collapsed-width': `${props.siderCollapsedWidth}px`,
    '--soy-sider-z-index': props.maxZIndex - 1,
    '--soy-mobile-sider-z-index': props.isMobile ? props.maxZIndex - 2 : 0,
}));

const leftGap = computed(() => (props.isMobile ? '' : props.siderCollapse ? 'soy-left-gap_collapsed' : 'soy-left-gap'));
</script>

<template>
    <div class="soy-layout" :style="cssVars">
        <header class="soy-layout-header" :class="leftGap">
            <slot name="header"></slot>
        </header>
        <div class="soy-layout-header-placement"></div>

        <aside v-if="!isMobile" class="soy-layout-sider" :class="siderCollapse ? 'soy-layout-sider_collapsed' : ''">
            <slot name="sider"></slot>
        </aside>
        <template v-else>
            <aside class="soy-layout-sider soy-layout-mobile-sider" :class="siderCollapse ? 'soy-layout-mobile-sider_hidden' : ''">
                <slot name="sider"></slot>
            </aside>
            <div v-show="!siderCollapse" class="soy-layout-mobile-sider-mask" @click="emit('update:siderCollapse', true)"></div>
        </template>

        <main id="na-main" class="soy-layout-main" :class="leftGap">
            <slot></slot>
        </main>
    </div>
</template>
