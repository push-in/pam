# pushinbr/nimbus-admin

[Documentation](https://github.com/push-in/pam/blob/main/docs/nimbus/admin.md)

Admin panel over Arcano entities for Nimbus: a JSON API plus a Vue 3 application that
ships pre-built inside the package. The application serves it from its own prefix
(`/admin`); it needs no Node, npm or build step.

Up to Nimbus 0.7 the panel was part of `pushinbr/nimbus`. From 0.8 the core keeps only
the base framework and the extension points; the panel lives here, with the same
namespaces. Since 0.8.8 the screens are the Vue app instead of server-rendered templates
(see [CHANGELOG.md](CHANGELOG.md) for the upgrade notes).

## Start here

Install PAM first (`curl -fsSL https://pamphp.com/install | sh`), then add the package to
a Nimbus application:

```bash
pam composer require pushinbr/nimbus-admin
```

```php
use App\Admin\ProductAdmin; // your AdminResource subclass
use App\Entity\Category;
use App\Entity\User;
use Nimbus\Admin\Admin;

Admin::panel($app, '/admin', loginUrl: '/login', title: 'Store')
    ->locale('pt_BR')
    ->resource(ProductAdmin::class)   // an AdminResource subclass
    ->resource(Category::class);      // or just the entity, with the defaults

$app->gate()->define('viewAdmin', static fn (User $user): bool => $user->isAdmin);
```

Open `/admin`. The panel needs the session (`SessionServiceProvider`, which also checks
CSRF), an `Auth\Authenticator` such as `SessionAuthenticator`, and `ArcanoServiceProvider`
for the resources. It stays closed (403) until the application defines `viewAdmin`.

Fields whose property or column is a credential (`Nimbus\Database\EntityFields::SECRETS`:
`password_hash`, `remember_token`, `api_token`, `two_factor_secret` and the rest, in any
spelling such as `apiToken`) never reach the panel or its JSON, whatever the column type or
the resource.

`AdminField::image('photo')` and `AdminField::file('manual', disk: 's3')` store uploads on a
`Nimbus\Storage` disk (needs `league/flysystem` and `pushinbr/nimbus` 0.8.22): the server
names the file, `accept()` checks the type read from the content (images take PNG, JPEG,
WebP and GIF; no SVG), `maxBytes()` caps the size (10 MiB), and a replaced or cleared file
is deleted once the record is saved. Lists link to the file through a temporary URL of the
disk and show a thumbnail for images.

Other packages add screens with `tool()`. `pushinbr/nimbus-queue-dashboard` adds the
`queues` tool with `QueueDashboard::admin($panel)`; your own routes go the same way:

```php
use App\Http\ReportController;
use Nimbus\RouteRegistrar;

$panel->tool('reports', 'Reports', static function (RouteRegistrar $routes): void {
    $routes->get('', [ReportController::class, 'index']);   // GET /admin/api/tools/reports
}, ability: 'viewReports');
```

The full guide (fields, permissions, the API and its JSON) is in
[docs/nimbus/admin.md](https://github.com/push-in/pam/blob/main/docs/nimbus/admin.md).

## The UI

| Piece | Package | Version |
| --- | --- | --- |
| Framework | `vue`, `vue-router` | 3.5.48, 4.6.5 |
| Components | `naive-ui` (only the components the admin renders are registered) | 2.45.3 |
| Lists and forms | `@fast-crud/fast-crud` + `@fast-crud/ui-naive` | 1.29.2 |
| Layout and theme tokens | soybean-admin's `AdminLayout` and theme settings, vendored in `ui/src/layout` and `ui/src/theme.ts` | v2.3.1 |

`ui/src/crud/mapper.ts` turns the resource description of `GET /api/meta` into fast-crud
options, with a REST data provider behind `pageRequest`/`addRequest`/`editRequest`/
`delRequest`. Menu and routes come from the resources and tools the user may open.
Texts (en and pt_BR, plus the application's `messages()`) come from the server, so the
bundle carries no translation tables. Icons are a handful of inline SVGs; Iconify (which
downloads icons at runtime) and the Ant Design icon pack that `@fast-crud/ui-naive` imports
are replaced by local stand-ins, and fast-crud's spreadsheet export (SheetJS) is left out.
Backgrounds are solid theme colors, light and dark. The queues view polls every 5 s only
while the page is visible and the view is open.

### Rebuilding

The sources are in `ui/` (not in the Composer archive); the build goes to
`resources/dist`, which is committed. With Node 22:

```bash
cd packages/nimbus-admin/ui
npm ci
npm run build    # vite build, then the size report; fails over the budget
```

The build is deterministic (content hashes, no timestamps): the `nimbus-admin UI` workflow
runs `npm ci && npm run build` and fails if `resources/dist` differs from what is
committed or if JS + CSS exceed `sizeBudget.gzipBytes` in `ui/package.json`.
`npm run preview:fixtures` serves the build at `http://127.0.0.1:4173/admin` with fixture
answers for the API (products, categories and the queues tool), without PHP.

### Bundle size

Measured on the 0.8.8 build (`node scripts/size.mjs`, gzip level 9). Routes are split:
the first screen loads `index-*.js` and `index-*.css`; the resource screens load
`ResourceView-*` (fast-crud) and the shared `Add-*` chunk (Naive data table, form and
pickers); the queues tool loads `QueuesView-*` and `Add-*`.

| File | Raw | Gzip |
| --- | ---: | ---: |
| `assets/index-*.js` (Vue, router, layout, menu, theme) | 411.7 KB | 123.5 KB |
| `assets/index-*.css` | 3.0 KB | 1.0 KB |
| `assets/ResourceView-*.js` (fast-crud and the mapper) | 518.8 KB | 147.0 KB |
| `assets/ResourceView-*.css` (fast-crud styles) | 25.5 KB | 4.3 KB |
| `assets/Add-*.js` (shared Naive components) | 227.2 KB | 62.3 KB |
| `assets/QueuesView-*.js` + `.css` | 39.5 KB | 11.7 KB |
| `assets/HomeView-*`, `MissingView-*`, `ToolView-*` and helpers | 3.1 KB | 1.8 KB |
| `index.html` | 0.5 KB | 0.3 KB |
| **JS + CSS** | **1,228.9 KB** | **351.7 KB (360,146 bytes)** |
| `THIRD_PARTY_LICENSES.md` (not served) | 33.9 KB | 5.6 KB |

First screen: 124.5 KB gzip. Budget: 438,000 bytes (about 20% over the first Vue build, 365,306 bytes).
The PHP side gzips each asset once per worker when the client accepts it.

## Evaluated packages

| Package | Stars | License | Last release | Used? |
| --- | ---: | --- | --- | --- |
| [soybeanjs/soybean-admin](https://github.com/soybeanjs/soybean-admin) | 15.4k | MIT | v2.3.1, 2026-12-02 | Yes, vendored in part: its `AdminLayout` and theme tokens. The template as a whole is a pnpm monorepo (`@sa/*`) with UnoCSS, ECharts, Iconify, Pinia, vue-i18n, mocks and demo pages; pulling it in would multiply the bundle, so only the layout and tokens were copied (MIT notice in [NOTICE](NOTICE)). |
| [fast-crud/fast-crud](https://github.com/fast-crud/fast-crud) (`@fast-crud/fast-crud`) | 1.1k, 1,080 npm downloads/week | MIT | v1.29.2, 2026-11-03 | Yes: lists, search, forms and dialogs from a column description, with a Naive UI adapter. Its export (SheetJS) and icon dependencies are stubbed at build time. Its `xlsx` dependency (SheetJS 0.18.5 on npm, with advisories GHSA-4r6h-8v6p-xvw6 and GHSA-5pgg-2g8v-p4x9 and no fixed release on npm) is replaced through `overrides` by the empty `ui/stubs/xlsx`, so it is not even installed. |
| [tusen-ai/naive-ui](https://github.com/tusen-ai/naive-ui) | 18.6k, 203k npm downloads/week | MIT | 2.45.3 | Yes: soybean-admin's and fast-crud's component library; tree-shaken, dark theme limited to the components used. |
| [thephpleague/flysystem](https://github.com/thephpleague/flysystem) (`league/flysystem`) | 13.6k | MIT | 3.36.0, 2026-09-02 | Yes, suggested (dev dependency for the tests): the disks of `file` and `image` fields come from `Nimbus\Storage`, which is built on it and already lists it. The type of an upload is read with `finfo` through `Nimbus\Http\UploadedFile`, the same detection that picks the stored extension, so `league/mime-type-detection` is not used directly. |
| [marmelab/react-admin](https://github.com/marmelab/react-admin) | 27.0k, 214k npm downloads/week | MIT | v5.15.7, 2026-11-13 | No: React; the panel is built on Vue. |
| [PanJiaChen/vue-element-admin](https://github.com/PanJiaChen/vue-element-admin) | 90.1k | MIT | 4.4.0, 2020-06-21 | No: Vue 2 and Element UI, no release in six years. |
| [vbenjs/vue-vben-admin](https://github.com/vbenjs/vue-vben-admin) | 33.9k | MIT | v5.7.0, 2026-05-21 | No: a large monorepo (several UI kits, its own form/table layers, many workspace packages); heavier to vendor and to keep small. |
| [pure-admin/vue-pure-admin](https://github.com/pure-admin/vue-pure-admin) | 20.8k | MIT | v7.0.0, 2026-04-07 | No: Element Plus and a full template with many features to strip; no CRUD generator from metadata. |

Stars and releases from GitHub, downloads from npm, on 2026-12-02. On 2026-12-26 every pinned package was checked again: still maintained, MIT, on its latest patch release (`vue` 3.5.48, `vite` 8.4.6, `@vitejs/plugin-vue` 6.1.2; `vue-router` stays on 4.6.5, the latest 4.x), and `npm audit` reports 0 vulnerabilities, with or without the dev dependencies.

## Development

The package is developed in the [push-in/pam](https://github.com/push-in/pam) monorepo
(`packages/nimbus-admin`); `push-in/nimbus-admin` is a read-only split. Its tests share the
runtime stubs and fixtures of `packages/nimbus/tests`:

```bash
scripts/nimbus-package-test.sh nimbus-admin
```

## License

Apache-2.0. See [LICENSE](LICENSE). Third-party code: [NOTICE](NOTICE) and
`resources/dist/THIRD_PARTY_LICENSES.md`.
