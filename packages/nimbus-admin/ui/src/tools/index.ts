import type { Component } from 'vue';

/**
 * Built-in views of the tools other packages register with `AdminPanel::tool()`. A tool
 * whose name has no view here is not shown.
 */
export const toolViews: Record<string, () => Promise<{ default: Component }>> = {
    queues: () => import('./QueuesView.vue'),
};
