/**
 * Stand-in for `@iconify/vue`. fast-crud renders `prefix:name` icons through Iconify, which
 * downloads them from api.iconify.design at runtime; the admin is same-origin only (CSP
 * `connect-src 'self'`), so such icons render nothing. The admin only uses component icons.
 */
import { defineComponent, h } from 'vue';

export const Icon = defineComponent({
    name: 'IconifyIcon',
    props: { icon: { type: [String, Object], default: '' } },
    setup() {
        return () => h('span', { class: 'na-icon', 'aria-hidden': 'true' });
    },
});

export function addIcon(): boolean {
    return false;
}

export function addCollection(): boolean {
    return false;
}
