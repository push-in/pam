import { ref, shallowRef } from 'vue';
import type { Meta } from './api';

/** The panel description loaded once from `GET {api}/meta`. */
export const meta = shallowRef<Meta | null>(null);

/** Title of the current view, shown in the header. */
export const pageTitle = ref('');
