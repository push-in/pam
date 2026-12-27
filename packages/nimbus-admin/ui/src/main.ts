import { createApp } from 'vue';
import App from './App.vue';
import { router } from './router';
import { applyDocumentScheme } from './theme';
import './layout/layout.css';

applyDocumentScheme();

const app = createApp(App);
app.use(router);
app.mount('#app');
