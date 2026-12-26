/**
 * Theme tokens and Naive UI overrides.
 *
 * Colors, radius and layout sizes follow soybean-admin's defaults
 * (src/theme/settings.ts and src/store/modules/theme/shared.ts,
 * https://github.com/soybeanjs/soybean-admin, MIT, Copyright (c) 2021 Soybean).
 * The palette is precomputed instead of generated at runtime, and backgrounds are solid
 * token colors only.
 */
import { computed, ref } from 'vue';
import {
    buttonDark,
    cardDark,
    checkboxDark,
    commonDark,
    dataTableDark,
    datePickerDark,
    dialogDark,
    dividerDark,
    dropdownDark,
    formDark,
    inputDark,
    inputNumberDark,
    menuDark,
    messageDark,
    modalDark,
    notificationDark,
    paginationDark,
    popoverDark,
    selectDark,
    spinDark,
    switchDark,
    tabsDark,
    tagDark,
    timePickerDark,
    tooltipDark,
    type GlobalTheme,
    type GlobalThemeOverrides,
} from 'naive-ui';

export type Scheme = 'light' | 'dark';

const STORAGE_KEY = 'nimbus-admin-theme';

export const layoutSizes = {
    headerHeight: 56,
    siderWidth: 220,
    siderCollapsedWidth: 64,
};

const tokens = {
    light: { container: '#ffffff', layout: '#f7fafc', text: '#1f1f1f', border: '#e5e7eb', muted: '#6b7280' },
    dark: { container: '#1c1c1c', layout: '#121212', text: '#e0e0e0', border: '#2e2e2e', muted: '#9ca3af' },
};

const colors = {
    primary: { base: '#646cff', hover: '#8188ff', pressed: '#4d54d6', active: 'rgba(100, 108, 255, 0.1)' },
    info: { base: '#2080f0', hover: '#4098fc', pressed: '#1060c9', active: 'rgba(32, 128, 240, 0.1)' },
    success: { base: '#52c41a', hover: '#73d13d', pressed: '#389e0d', active: 'rgba(82, 196, 26, 0.1)' },
    warning: { base: '#faad14', hover: '#ffc53d', pressed: '#d48806', active: 'rgba(250, 173, 20, 0.1)' },
    error: { base: '#f5222d', hover: '#ff4d4f', pressed: '#cf1322', active: 'rgba(245, 34, 45, 0.1)' },
};

function stored(): Scheme | null {
    try {
        const value = window.localStorage.getItem(STORAGE_KEY);
        return value === 'light' || value === 'dark' ? value : null;
    } catch {
        return null;
    }
}

export const scheme = ref<Scheme>(stored() ?? (window.matchMedia('(prefers-color-scheme: dark)').matches ? 'dark' : 'light'));

export function toggleScheme(): void {
    scheme.value = scheme.value === 'dark' ? 'light' : 'dark';
    try {
        window.localStorage.setItem(STORAGE_KEY, scheme.value);
    } catch {
        // Private mode: the choice lasts for this page only.
    }
    applyDocumentScheme();
}

/** Solid page colors as CSS variables on <html>, used by the layout and the admin CSS. */
export function applyDocumentScheme(): void {
    const root = document.documentElement;
    const palette = tokens[scheme.value];
    root.classList.toggle('dark', scheme.value === 'dark');
    root.style.colorScheme = scheme.value;
    root.style.setProperty('--na-container', palette.container);
    root.style.setProperty('--na-layout', palette.layout);
    root.style.setProperty('--na-text', palette.text);
    root.style.setProperty('--na-border', palette.border);
    root.style.setProperty('--na-muted', palette.muted);
    root.style.setProperty('--na-primary', colors.primary.base);
}

/** Naive's dark theme limited to the components the admin renders (the full one ships them all). */
const darkTheme: GlobalTheme = { name: 'dark', common: commonDark };
for (const component of [
    buttonDark, cardDark, checkboxDark, dataTableDark, datePickerDark, dialogDark, dividerDark, dropdownDark, formDark,
    inputDark, inputNumberDark, menuDark, messageDark, modalDark, notificationDark, paginationDark, popoverDark,
    selectDark, spinDark, switchDark, tabsDark, tagDark, timePickerDark, tooltipDark,
]) {
    (darkTheme as Record<string, unknown>)[component.name] = component;
}

export const naiveTheme = computed(() => (scheme.value === 'dark' ? darkTheme : null));

export const naiveOverrides = computed<GlobalThemeOverrides>(() => {
    const common: Record<string, string> = { borderRadius: '6px' };
    for (const [name, color] of Object.entries(colors)) {
        common[`${name}Color`] = color.base;
        common[`${name}ColorSuppl`] = color.base;
        common[`${name}ColorHover`] = color.hover;
        common[`${name}ColorPressed`] = color.pressed;
    }
    const palette = tokens[scheme.value];
    common.bodyColor = palette.layout;
    common.cardColor = palette.container;
    common.modalColor = palette.container;
    common.popoverColor = palette.container;
    return {
        common,
        LoadingBar: { colorLoading: colors.primary.base },
        Tag: { borderRadius: '6px' },
    };
});
