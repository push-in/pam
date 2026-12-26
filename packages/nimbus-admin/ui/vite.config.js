import { fileURLToPath } from 'node:url';
import { defineConfig } from 'vite';
import vue from '@vitejs/plugin-vue';

const here = (path) => fileURLToPath(new URL(path, import.meta.url));

// fast-crud lazy-loads its spreadsheet export (SheetJS, ~900 KB) from this chunk. The admin
// never exports, so the chunk is replaced by an empty module instead of shipping in dist.
// The name is tied to the pinned @fast-crud/fast-crud version; a bump that renames it fails
// the build here instead of silently shipping the export code.
const FAST_CRUD_EXPORT_CHUNK = './index-74d1d56f.mjs';

function stubFastCrudExport() {
    let seen = false;
    return {
        name: 'nimbus-admin:stub-fast-crud-export',
        enforce: 'pre',
        resolveId(source, importer) {
            if (source === FAST_CRUD_EXPORT_CHUNK && importer?.includes('@fast-crud/fast-crud/dist/')) {
                seen = true;
                return '\0nimbus-admin-export-stub';
            }
            return null;
        },
        load(id) {
            return id === '\0nimbus-admin-export-stub' ? 'export const exportUtil = {};' : null;
        },
        generateBundle() {
            if (!seen) {
                this.error(`fast-crud no longer imports ${FAST_CRUD_EXPORT_CHUNK}; update vite.config.js.`);
            }
        },
    };
}

export default defineConfig({
    // Assets are referenced relative to the importing module; PHP rewrites index.html to the
    // configured prefix, so the same build works under any path.
    base: './',
    plugins: [vue(), stubFastCrudExport()],
    resolve: {
        alias: {
            '@ant-design/icons-vue': here('./src/upstream/icons.ts'),
            '@iconify/vue': here('./src/upstream/iconify.ts'),
        },
    },
    define: {
        __VUE_OPTIONS_API__: 'true',
        __VUE_PROD_DEVTOOLS__: 'false',
        __VUE_PROD_HYDRATION_MISMATCH_DETAILS__: 'false',
    },
    build: {
        outDir: '../resources/dist',
        emptyOutDir: true,
        assetsDir: 'assets',
        target: 'es2022',
        cssCodeSplit: true,
        sourcemap: false,
        modulePreload: { polyfill: false },
        reportCompressedSize: false,
        // Licenses of every bundled package, next to the build (not under assets/, so not served).
        license: { fileName: 'THIRD_PARTY_LICENSES.md' },
        chunkSizeWarningLimit: 1024,
        rolldownOptions: {
            output: {
                entryFileNames: 'assets/[name]-[hash].js',
                chunkFileNames: 'assets/[name]-[hash].js',
                assetFileNames: 'assets/[name]-[hash][extname]',
                ...(process.env.ANALYZE ? { codeSplitting: { groups: [
                    { name: 'v-fastcrud', test: /@fast-crud[\\/]fast-crud/ },
                    { name: 'v-uinaive', test: /@fast-crud[\\/]ui/ },
                    { name: 'v-naive', test: /naive-ui/ },
                    { name: 'v-naive-deps', test: /(date-fns|css-render|vueuc|vooks|seemly|treemate|evtd|vdirs|async-validator|@css-render|@juggle)/ },
                    { name: 'v-lodash', test: /lodash/ },
                    { name: 'v-vue', test: /@vue|vue-router/ },
                    { name: 'v-other', test: /node_modules/ },
                ] } } : {}),
            },
        },
    },
});
