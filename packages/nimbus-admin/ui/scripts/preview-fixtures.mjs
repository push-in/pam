// Serves resources/dist under /admin with fixture answers for the JSON API, to look at the
// built app (and take screenshots) without PHP. Not part of the bundle.
//   node scripts/preview-fixtures.mjs [port]   ->   http://127.0.0.1:4173/admin
import { createServer } from 'node:http';
import { readFile } from 'node:fs/promises';
import { extname, join } from 'node:path';
import { fileURLToPath } from 'node:url';

const dist = fileURLToPath(new URL('../../resources/dist', import.meta.url));
const port = Number(process.argv[2] ?? 4173);
const types = { '.js': 'text/javascript; charset=utf-8', '.css': 'text/css; charset=utf-8', '.svg': 'image/svg+xml' };

const field = (name, label, type, extra = {}) => ({
    name, label, type, required: false, nullable: false, readonly: false, maxLength: null, help: '', options: null,
    relation: null, list: true, form: true, sortable: !['textarea', 'json', 'belongsTo'].includes(type), filterable: false, ...extra,
});
const categories = [['1', 'Kitchen'], ['2', 'Office'], ['3', 'Garden']];
// A category outside the categories resource's scope: product 3 still points to it.
const archived = ['4', 'Archived'];
const products = [
    ['Steel kettle 1.7 L', 'KT-1700', 8990, true, '1', '2026-11-28T09:12:00'],
    ['Desk lamp LED', 'DL-0420', 15900, true, '2', '2026-11-27T16:40:00'],
    ['Garden hose 20 m', 'GH-2000', 12990, false, '4', '2026-11-25T11:05:00'],
    ['Ceramic mug 350 ml', 'MG-0350', 3490, true, '1', '2026-11-24T08:30:00'],
    ['Notebook A5 dotted', 'NB-A5D', 2990, true, '2', '2026-11-22T14:18:00'],
    ['Pruning shears', 'PS-0180', 7490, false, '3', '2026-11-20T10:02:00'],
    ['Chef knife 20 cm', 'CK-2000', 18900, true, '1', '2026-11-19T17:55:00'],
];
const productItems = products.map(([name, sku, price, active, category, created], index) => ({
    id: String(index + 1),
    title: name,
    values: { id: index + 1, name, sku, price: price / 100, active, category, notes: '', created_at: created },
    display: {
        id: String(index + 1), name, sku, price: (price / 100).toFixed(2), active: active ? 'Yes' : 'No',
        category: [...categories, archived].find(([id]) => id === category)[1], created_at: created.replace('T', ' ').slice(0, 16),
    },
    can: { update: true, delete: index !== 1 },
}));
const meta = {
    title: 'Store admin', locale: 'en', csrf: { header: 'X-CSRF-TOKEN', token: 'preview' }, user: { name: 'ada@example.com' },
    messages: null,
    resources: [
        {
            slug: 'products', label: 'Products', singular: 'Product', primaryKey: 'id', perPage: 25, searchable: true,
            defaultSort: { field: 'id', dir: 'desc' },
            fields: [
                field('id', 'Id', 'id', { readonly: true, form: false }),
                field('name', 'Name', 'text', { required: true, maxLength: 120 }),
                field('sku', 'SKU', 'text', { required: true, maxLength: 32, help: 'Stock keeping unit, unique per product.' }),
                field('price', 'Price', 'decimal', { required: true }),
                field('active', 'Active', 'boolean', { filterable: true }),
                field('category', 'Category', 'belongsTo', { required: true, relation: { resource: 'categories' }, filterable: true }),
                field('notes', 'Internal notes', 'textarea', { nullable: true, list: false }),
                field('created_at', 'Created at', 'datetime', { readonly: true }),
            ],
            actions: [{ name: 'archive', label: 'Archive', confirm: true }],
            can: { create: true, update: true, delete: true },
        },
        {
            slug: 'categories', label: 'Categories', singular: 'Category', primaryKey: 'id', perPage: 25, searchable: true,
            defaultSort: { field: 'id', dir: 'desc' }, fields: [
                field('id', 'Id', 'id', { readonly: true, form: false }),
                field('name', 'Name', 'text', { required: true, maxLength: 80 }),
                field('archived', 'Archived', 'boolean', { filterable: true }),
            ],
            actions: [], can: { create: true, update: true, delete: true },
        },
    ],
    tools: [{ name: 'queues', label: 'Queues', endpoint: '/admin/api/tools/queues' }],
};

const minute = 60_000;
const now = Date.UTC(2026, 11, 2, 15, 0, 0);
const series = (seed, scale) => Array.from({ length: 60 }, (_, i) => {
    const processed = Math.round(scale * (0.6 + 0.4 * Math.sin((i + seed) / 6)) + ((i * 7 + seed) % 5));
    const failed = (i * 13 + seed) % 17 === 0 ? 2 : (i * 11 + seed) % 23 === 0 ? 1 : 0;
    return { t: new Date(now - (59 - i) * minute).toISOString(), processed, failed, avgMs: 40 + ((i * 3 + seed) % 25) };
});
const queue = (name, driver, counts, seed, scale) => {
    const points = series(seed, scale);
    const processed = points.reduce((sum, point) => sum + point.processed, 0);
    const failed = points.reduce((sum, point) => sum + point.failed, 0);
    return { name, driver, counts, throughput: { window: 3600, processed, failed, perMinute: processed / 60, avgMs: 52.4, series: points } };
};
const queues = {
    queues: [queue('default', 'database', { pending: 42, delayed: 6, running: 3, failed: 4 }, 1, 30), queue('mail', 'redis', { pending: 3, delayed: 0, running: 1, failed: 0 }, 5, 8)],
    generatedAt: new Date(now).toISOString(),
    canManage: true,
};
const jobs = (state) => Array.from({ length: state === 'failed' ? 4 : 8 }, (_, i) => ({
    id: `01JE${(9000 + i * 37).toString(36).toUpperCase()}Q${i}`,
    name: ['send-invoice', 'sync-stock', 'resize-image'][i % 3],
    attempts: state === 'failed' ? 3 : i % 2, maxAttempts: 3,
    availableAt: new Date(now + (state === 'delayed' ? (i + 1) * 5 * minute : -i * minute)).toISOString(),
    leaseUntil: state === 'running' ? new Date(now + 90_000).toISOString() : null,
    failure: state === 'failed' ? ['RuntimeException', 'PDOException', 'RuntimeException'][i % 3] : null,
    failedAt: state === 'failed' ? new Date(now - (i + 2) * 7 * minute).toISOString() : null,
}));

function json(response, status, body) {
    response.writeHead(status, { 'content-type': 'application/json' });
    response.end(body === undefined ? '' : JSON.stringify(body));
}

async function api(request, response, path, query) {
    if (path === '/meta') {
        const messages = meta.messages ?? (meta.messages = await loadMessages());
        return json(response, 200, { ...meta, messages });
    }
    if (path === '/resources/products' && request.method === 'GET') {
        const q = (query.get('q') ?? '').toLowerCase();
        const data = productItems.filter((item) => item.title.toLowerCase().includes(q));
        return json(response, 200, { data, meta: { total: data.length, page: 1, perPage: 25, lastPage: 1 } });
    }
    if (path === '/resources/categories' && request.method === 'GET') {
        const data = categories.map(([id, name]) => ({ id, title: name, values: { id: Number(id), name, archived: false }, display: { id, name, archived: 'No' }, can: { update: true, delete: true } }));
        return json(response, 200, { data, meta: { total: data.length, page: 1, perPage: 25, lastPage: 1 } });
    }
    if (path === '/resources/products/options/category') {
        if (process.env.PREVIEW_LOG) {
            console.log(`options ${path}?${query}`);
        }
        const record = productItems.find((item) => item.id === query.get('record'));
        const choices = record?.values.category === archived[0] ? [...categories, archived] : categories;
        return json(response, 200, { data: choices.map(([value, label]) => ({ value, label })) });
    }
    if (path.startsWith('/resources/') && request.method !== 'GET') {
        const chunks = [];
        for await (const chunk of request) {
            chunks.push(chunk);
        }
        const body = chunks.length > 0 ? JSON.parse(Buffer.concat(chunks).toString('utf8')) : {};
        if (typeof body.name === 'string' && body.name.trim() === '') {
            return json(response, 422, { status: 422, detail: 'The submitted data is invalid.', errors: { name: ['The Name field is required.'] } });
        }
        // A created category shows up first (newest first), so every row of the table moves down one.
        if (path === '/resources/categories' && request.method === 'POST') {
            const id = String(Math.max(...[...categories, archived].map(([key]) => Number(key))) + 1);
            categories.unshift([id, String(body.name ?? '')]);
            return json(response, 201, { data: { id, title: body.name, values: { id: Number(id), name: body.name }, display: { id, name: body.name }, can: { update: true, delete: true } } });
        }
        return request.method === 'DELETE' ? json(response, 204) : json(response, 200, { data: productItems[0], message: 'Done.', count: 1 });
    }
    if (path === '/tools/queues') {
        return json(response, 200, queues);
    }
    const jobsMatch = /^\/tools\/queues\/[^/]+\/jobs$/.exec(path);
    if (jobsMatch) {
        return json(response, 200, { data: jobs(query.get('state') ?? 'pending') });
    }
    if (path.startsWith('/tools/queues/')) {
        return json(response, 200, { retried: 1, forgotten: 1 });
    }
    return json(response, 404, { title: 'Not Found', status: 404 });
}

// The English texts of the PHP panel, read from AdminPanel.php so the preview matches.
async function loadMessages() {
    const source = await readFile(fileURLToPath(new URL('../../src/Admin/AdminPanel.php', import.meta.url)), 'utf8');
    const block = source.slice(source.indexOf("'en' => ["), source.indexOf("'pt_BR' => ["));
    return Object.fromEntries([...block.matchAll(/'([a-z_]+)' => '((?:[^'\\]|\\.)*)'/g)].map(([, key, value]) => [key, value.replace(/\\'/g, "'")]));
}

createServer(async (request, response) => {
    const url = new URL(request.url ?? '/', 'http://localhost');
    if (url.pathname.startsWith('/admin/api/')) {
        return api(request, response, url.pathname.slice('/admin/api'.length), url.searchParams);
    }
    if (url.pathname.startsWith('/admin/assets/')) {
        const name = url.pathname.slice('/admin/assets/'.length);
        if (!/^[A-Za-z0-9_-][A-Za-z0-9._-]*$/.test(name)) {
            return json(response, 404);
        }
        try {
            const body = await readFile(join(dist, 'assets', name));
            response.writeHead(200, { 'content-type': types[extname(name)] ?? 'application/octet-stream' });
            return response.end(body);
        } catch {
            return json(response, 404);
        }
    }
    if (url.pathname === '/admin' || url.pathname.startsWith('/admin/')) {
        const html = (await readFile(join(dist, 'index.html'), 'utf8')).replaceAll('"./assets/', '"/admin/assets/').replace('<title>Admin</title>', '<title>Store admin</title>');
        response.writeHead(200, { 'content-type': 'text/html; charset=utf-8' });
        return response.end(html);
    }
    response.writeHead(302, { location: '/admin' });
    response.end();
}).listen(port, '127.0.0.1', () => console.log(`http://127.0.0.1:${port}/admin`));
