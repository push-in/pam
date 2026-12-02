import { createRouter, createWebHistory } from 'vue-router';
import { BASE } from './api';

export const router = createRouter({
    history: createWebHistory(`${BASE}/`),
    routes: [
        { path: '/', name: 'home', component: () => import('./views/HomeView.vue') },
        { path: '/resources/:slug', name: 'resource', component: () => import('./views/ResourceView.vue'), props: true },
        { path: '/tools/:name', name: 'tool', component: () => import('./views/ToolView.vue'), props: true },
        { path: '/:path(.*)*', name: 'missing', component: () => import('./views/MissingView.vue') },
    ],
});
