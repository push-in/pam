<script setup lang="ts">
import { computed, h, onBeforeUnmount, onMounted, ref } from 'vue';
import { RouterLink, RouterView, useRoute } from 'vue-router';
import { NButton, NConfigProvider, NDialogProvider, NMenu, NMessageProvider, NNotificationProvider, NSpin, type MenuOption } from 'naive-ui';
import AdminLayout from './layout/AdminLayout.vue';
import { api, useCsrf } from './api';
import { setMessages, t } from './i18n';
import { meta, pageTitle } from './state';
import { layoutSizes, naiveOverrides, naiveTheme, scheme, toggleScheme } from './theme';
import { toolViews } from './tools';

const route = useRoute();
const error = ref<string | null>(null);
const collapsed = ref(false);
const mobileQuery = window.matchMedia('(max-width: 720px)');
const isMobile = ref(mobileQuery.matches);

function onMobileChange(event: MediaQueryListEvent): void {
    isMobile.value = event.matches;
    collapsed.value = event.matches;
}

onMounted(async () => {
    mobileQuery.addEventListener('change', onMobileChange);
    collapsed.value = isMobile.value;
    try {
        const loaded = await api.meta();
        setMessages(loaded.messages);
        useCsrf(loaded.csrf);
        document.title = loaded.title;
        document.documentElement.lang = loaded.messages.lang ?? 'en';
        meta.value = loaded;
    } catch (failure) {
        error.value = failure instanceof Error ? failure.message : String(failure);
    }
});

onBeforeUnmount(() => mobileQuery.removeEventListener('change', onMobileChange));

const menu = computed<MenuOption[]>(() => {
    const current = meta.value;
    if (current === null) {
        return [];
    }
    const link = (to: string, label: string) => () => h(RouterLink, { to }, { default: () => label });
    const options: MenuOption[] = current.resources.map((resource) => ({
        key: `/resources/${resource.slug}`,
        label: link(`/resources/${resource.slug}`, resource.label),
        icon: () => h('span', { class: 'na-icon' }, resource.label.charAt(0).toUpperCase()),
    }));
    const tools = current.tools.filter((tool) => tool.name in toolViews);
    if (tools.length > 0) {
        options.push({
            type: 'group',
            key: 'tools',
            label: t('tools'),
            children: tools.map((tool) => ({
                key: `/tools/${tool.name}`,
                label: link(`/tools/${tool.name}`, tool.label),
                icon: () => h('span', { class: 'na-icon' }, tool.label.charAt(0).toUpperCase()),
            })),
        });
    }
    return options;
});

const selected = computed(() => {
    const match = /^\/(resources|tools)\/[^/]+/.exec(route.path);
    return match === null ? null : match[0];
});

function afterNavigate(): void {
    if (isMobile.value) {
        collapsed.value = true;
    }
}
</script>

<template>
    <NConfigProvider :theme="naiveTheme" :theme-overrides="naiveOverrides" abstract>
        <NMessageProvider>
            <NDialogProvider>
                <NNotificationProvider>
                    <div v-if="meta === null" class="na-page" style="align-items: center; justify-content: center; height: 100%">
                        <p v-if="error !== null" role="alert">{{ error }}</p>
                        <NSpin v-else />
                    </div>
                    <AdminLayout
                        v-else
                        v-model:sider-collapse="collapsed"
                        :is-mobile="isMobile"
                        :header-height="layoutSizes.headerHeight"
                        :sider-width="layoutSizes.siderWidth"
                        :sider-collapsed-width="layoutSizes.siderCollapsedWidth"
                    >
                        <template #header>
                            <div class="na-header">
                                <NButton quaternary circle :aria-label="t('menu')" @click="collapsed = !collapsed">
                                    <svg viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" aria-hidden="true"><path d="M4 6h16M4 12h16M4 18h16" /></svg>
                                </NButton>
                                <span class="na-header-title">{{ pageTitle }}</span>
                                <span v-if="meta.user !== null" class="na-header-user">{{ meta.user.name }}</span>
                                <NButton quaternary circle :aria-label="t('theme')" :title="t('theme')" @click="toggleScheme">
                                    <svg v-if="scheme === 'dark'" viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" aria-hidden="true"><path d="M12 4V2M12 22v-2M4 12H2M22 12h-2M5.6 5.6L4.2 4.2M19.8 19.8l-1.4-1.4M5.6 18.4l-1.4 1.4M19.8 4.2l-1.4 1.4M12 8a4 4 0 1 0 0 8a4 4 0 0 0 0-8z" /></svg>
                                    <svg v-else viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M20 14.5A8 8 0 0 1 9.5 4a8 8 0 1 0 10.5 10.5z" /></svg>
                                </NButton>
                            </div>
                        </template>
                        <template #sider>
                            <nav class="na-sider" :aria-label="t('navigation')">
                                <RouterLink to="/" class="na-logo">
                                    <span class="na-logo-mark" aria-hidden="true">{{ meta.title.charAt(0).toUpperCase() }}</span>
                                    <span v-show="!collapsed || isMobile">{{ meta.title }}</span>
                                </RouterLink>
                                <div class="na-menu">
                                    <NMenu
                                        :value="selected"
                                        :options="menu"
                                        :collapsed="collapsed && !isMobile"
                                        :collapsed-width="layoutSizes.siderCollapsedWidth"
                                        :collapsed-icon-size="18"
                                        :indent="18"
                                        @update:value="afterNavigate"
                                    />
                                </div>
                            </nav>
                        </template>
                        <RouterView :key="route.path" />
                    </AdminLayout>
                </NNotificationProvider>
            </NDialogProvider>
        </NMessageProvider>
    </NConfigProvider>
</template>
