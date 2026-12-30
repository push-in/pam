<?php

declare(strict_types=1);

namespace Nimbus\Admin;

use Nimbus\App;
use Nimbus\Database\ArcanoManager;
use Nimbus\RouteRegistrar;
use Pam\Http\Request;
use Pam\Http\Response;

/**
 * The admin panel of an application: its resources, tools and texts. Create it with
 * `Admin::panel()`; resources and tools can be added until the application starts serving.
 *
 * The panel is a Vue application shipped pre-built in `resources/dist`. Routes under the
 * prefix: `GET /` and every other non-API path answer the application shell,
 * `GET /assets/{file}` its hashed files, and `/api` the JSON API (`GET /api/meta`,
 * `GET|POST /api/resources/{resource}`, `GET|PUT|PATCH|DELETE /api/resources/{resource}/{id}`,
 * `POST /api/resources/{resource}/{id}/update` (a `PUT` the browser can send as a streamed upload),
 * `POST /api/resources/{resource}/bulk`, `GET /api/resources/{resource}/options/{field}` and
 * the routes of each tool under `/api/tools/{name}`).
 */
final class AdminPanel
{
    private const array MESSAGES = [
        'en' => [
            'lang' => 'en',
            'dashboard' => 'Dashboard',
            'records' => ':count records',
            'search' => 'Search',
            'filter' => 'Filter',
            'clear' => 'Clear',
            'all' => 'All',
            'yes' => 'Yes',
            'no' => 'No',
            'new' => 'New :resource',
            'edit' => 'Edit :title',
            'edit_link' => 'Edit',
            'save' => 'Save',
            'cancel' => 'Cancel',
            'delete' => 'Delete',
            'delete_confirm' => 'Delete :title? This cannot be undone.',
            'bulk_delete_confirm' => 'Delete the selected records? This cannot be undone.',
            'actions' => 'Actions',
            'apply' => 'Apply',
            'with_selected' => 'With selected',
            'select_all' => 'Select all rows',
            'select_row' => 'Select :title',
            'empty' => 'No records.',
            'created' => ':title created.',
            'updated' => ':title saved.',
            'deleted' => ':title deleted.',
            'bulk_deleted' => ':count records deleted.',
            'bulk_done' => 'Action applied to :count records.',
            'nothing_selected' => 'Select at least one record.',
            'required' => 'The :field field is required.',
            'invalid' => 'The :field field is invalid.',
            'too_long' => 'The :field field must have at most :max characters.',
            'file_too_large' => 'The :field file must be at most :max.',
            'file_type' => 'The :field file must be one of: :types.',
            'upload_failed' => 'The :field file did not arrive whole; send it again.',
            'file_choose' => 'Choose a file',
            'file_remove' => 'Remove the file',
            'file_open' => 'Open',
            'page' => 'Page :current of :last',
            'previous' => 'Previous',
            'next' => 'Next',
            'results' => ':total results',
            'theme' => 'Dark mode',
            'skip' => 'Skip to content',
            'forbidden' => 'You are not allowed to do this.',
            'not_found' => 'This page does not exist.',
            'back' => 'Back to the dashboard',
            'fix_errors' => 'Some fields need attention.',
            'conflict' => 'The record could not be saved: it conflicts with another record, points to a record that does not exist, or leaves out a required value.',
            'navigation' => 'Resources',
            'none' => 'None',
            'choose' => 'Choose...',
            'create' => 'Create',
            'view' => 'View',
            'copy' => 'Copy',
            'confirm' => 'Confirm',
            'delete_confirm_generic' => 'Delete this record? This cannot be undone.',
            'deleted_generic' => 'Record deleted.',
            'bulk_confirm' => 'Apply ":action" to :count records?',
            'selected' => ':count selected',
            'less_filters' => 'Fewer filters',
            'more_filters' => 'More filters',
            'refresh' => 'Refresh',
            'compact' => 'Compact',
            'columns' => 'Columns',
            'results_total' => ':total results',
            'tools' => 'Tools',
            'menu' => 'Menu',
            'nothing_here' => 'No resources or tools are available to you.',
            'queue_pending' => 'Pending',
            'queue_delayed' => 'Delayed',
            'queue_running' => 'Running',
            'queue_failed' => 'Failed',
            'queue_none' => 'No queues.',
            'queue_processed_hour' => ':count processed in the last hour',
            'queue_failed_hour' => ':count failed in the last hour',
            'queue_per_minute' => ':count per minute',
            'queue_avg_ms' => ':ms ms on average',
            'queue_updated' => 'Updated :time',
            'queue_series' => 'Jobs processed and failed per minute, last 60 minutes',
            'queue_retry' => 'Retry',
            'queue_forget' => 'Forget',
            'queue_retry_selected' => 'Retry selected',
            'queue_forget_selected' => 'Forget selected',
            'queue_retry_all' => 'Retry all failed',
            'queue_forget_all' => 'Forget all failed',
            'queue_confirm_all' => 'This applies to every failed job of the queue.',
            'queue_confirm_selected' => 'This applies to :count selected jobs.',
            'queue_retried' => ':count jobs sent back to the queue.',
            'queue_forgotten' => ':count failed jobs removed.',
            'queue_job_id' => 'ID',
            'queue_job_name' => 'Job',
            'queue_attempts' => 'Attempts',
            'queue_available_at' => 'Available at',
            'queue_lease_until' => 'Lease until',
            'queue_failed_at' => 'Failed at',
            'queue_failure' => 'Error',
        ],
        'pt_BR' => [
            'lang' => 'pt-BR',
            'dashboard' => 'Painel',
            'records' => ':count registros',
            'search' => 'Buscar',
            'filter' => 'Filtrar',
            'clear' => 'Limpar',
            'all' => 'Todos',
            'yes' => 'Sim',
            'no' => 'Não',
            'new' => 'Criar :resource',
            'edit' => 'Editar :title',
            'edit_link' => 'Editar',
            'save' => 'Salvar',
            'cancel' => 'Cancelar',
            'delete' => 'Excluir',
            'delete_confirm' => 'Excluir :title? Não dá para desfazer.',
            'bulk_delete_confirm' => 'Excluir os registros selecionados? Não dá para desfazer.',
            'actions' => 'Ações',
            'apply' => 'Aplicar',
            'with_selected' => 'Com os selecionados',
            'select_all' => 'Selecionar todas as linhas',
            'select_row' => 'Selecionar :title',
            'empty' => 'Nenhum registro.',
            'created' => ':title criado.',
            'updated' => ':title salvo.',
            'deleted' => ':title excluído.',
            'bulk_deleted' => ':count registros excluídos.',
            'bulk_done' => 'Ação aplicada a :count registros.',
            'nothing_selected' => 'Selecione ao menos um registro.',
            'required' => 'O campo :field é obrigatório.',
            'invalid' => 'O campo :field é inválido.',
            'too_long' => 'O campo :field aceita no máximo :max caracteres.',
            'file_too_large' => 'O arquivo de :field pode ter no máximo :max.',
            'file_type' => 'O arquivo de :field precisa ser de um destes tipos: :types.',
            'upload_failed' => 'O arquivo de :field não chegou inteiro; envie de novo.',
            'file_choose' => 'Escolher arquivo',
            'file_remove' => 'Remover o arquivo',
            'file_open' => 'Abrir',
            'page' => 'Página :current de :last',
            'previous' => 'Anterior',
            'next' => 'Próxima',
            'results' => ':total resultados',
            'theme' => 'Modo escuro',
            'skip' => 'Pular para o conteúdo',
            'forbidden' => 'Você não tem permissão para isso.',
            'not_found' => 'Esta página não existe.',
            'back' => 'Voltar ao painel',
            'fix_errors' => 'Alguns campos precisam de correção.',
            'conflict' => 'O registro não foi salvo: ele conflita com outro registro, aponta para um registro que não existe ou deixa de fora um valor obrigatório.',
            'navigation' => 'Recursos',
            'none' => 'Nenhum',
            'choose' => 'Selecione...',
            'create' => 'Criar',
            'view' => 'Ver',
            'copy' => 'Copiar',
            'confirm' => 'Confirmar',
            'delete_confirm_generic' => 'Excluir este registro? Não dá para desfazer.',
            'deleted_generic' => 'Registro excluído.',
            'bulk_confirm' => 'Aplicar ":action" a :count registros?',
            'selected' => ':count selecionados',
            'less_filters' => 'Menos filtros',
            'more_filters' => 'Mais filtros',
            'refresh' => 'Atualizar',
            'compact' => 'Compacto',
            'columns' => 'Colunas',
            'results_total' => ':total resultados',
            'tools' => 'Ferramentas',
            'menu' => 'Menu',
            'nothing_here' => 'Nenhum recurso ou ferramenta disponível para você.',
            'queue_pending' => 'Pendentes',
            'queue_delayed' => 'Agendados',
            'queue_running' => 'Rodando',
            'queue_failed' => 'Falharam',
            'queue_none' => 'Nenhuma fila.',
            'queue_processed_hour' => ':count processados na última hora',
            'queue_failed_hour' => ':count falharam na última hora',
            'queue_per_minute' => ':count por minuto',
            'queue_avg_ms' => ':ms ms em média',
            'queue_updated' => 'Atualizado :time',
            'queue_series' => 'Jobs processados e com falha por minuto, últimos 60 minutos',
            'queue_retry' => 'Repetir',
            'queue_forget' => 'Descartar',
            'queue_retry_selected' => 'Repetir selecionados',
            'queue_forget_selected' => 'Descartar selecionados',
            'queue_retry_all' => 'Repetir todos com falha',
            'queue_forget_all' => 'Descartar todos com falha',
            'queue_confirm_all' => 'Vale para todos os jobs com falha da fila.',
            'queue_confirm_selected' => 'Vale para os :count jobs selecionados.',
            'queue_retried' => ':count jobs devolvidos à fila.',
            'queue_forgotten' => ':count jobs com falha removidos.',
            'queue_job_id' => 'ID',
            'queue_job_name' => 'Job',
            'queue_attempts' => 'Tentativas',
            'queue_available_at' => 'Disponível em',
            'queue_lease_until' => 'Reservado até',
            'queue_failed_at' => 'Falhou em',
            'queue_failure' => 'Erro',
        ],
    ];

    public readonly string $prefix;

    /** @var array<string, AdminResource> By slug. */
    private array $resources = [];

    /** @var array<string, array{label: string, ability: string}> By name. */
    private array $tools = [];

    /** @var array<string, string> */
    private array $messages;

    /** @var list<string> Origins the panel's pages may load images from, besides its own. */
    private array $imageOrigins = [];

    private ?AdminController $controller = null;

    private ?AdminShell $shell = null;

    /**
     * @param ?string $viewPath Deprecated and ignored since 0.8.8: the panel has no server-side templates.
     */
    public function __construct(
        private readonly App $app,
        string $prefix = '/admin',
        private ?string $loginUrl = null,
        private string $title = 'Admin',
        ?string $viewPath = null,
    ) {
        $this->prefix = '/' . trim($prefix, '/');
        if ($this->prefix === '/') {
            throw new \InvalidArgumentException('The admin panel needs a path prefix such as /admin.');
        }
        if ($viewPath !== null) {
            self::deprecated('The $views argument of Admin::panel() is ignored: the panel is a Vue application and has no templates to override. Use messages() for texts and tool() for new screens.');
        }
        $this->messages = self::MESSAGES['en'];
        $this->registerRoutes();
    }

    /**
     * Adds a resource: an AdminResource subclass, an instance, or an entity class for the defaults.
     *
     * @param AdminResource|class-string $resource
     */
    public function resource(AdminResource|string $resource): self
    {
        if (is_string($resource)) {
            $resource = is_a($resource, AdminResource::class, true)
                ? $this->instantiate($resource)
                : new AdminResource($resource);
        }
        $slug = $resource->slug();
        if (preg_match('/^[a-z0-9][a-z0-9_-]*$/', $slug) !== 1) {
            throw new \InvalidArgumentException("Invalid admin resource slug {$slug}.");
        }
        if (isset($this->resources[$slug])) {
            throw new \LogicException("The admin resource {$slug} is already registered.");
        }
        $this->resources[$slug] = $resource;
        return $this;
    }

    /**
     * Adds a tool: a screen of another package (queues, logs...) with its own JSON routes.
     * `$routes` receives a registrar for `{prefix}/api/tools/{name}`, behind the panel's
     * middleware (session, `viewAdmin`, CSRF on writes) and the tool's ability. The panel lists
     * the tool in `GET /api/meta` for users granted `$ability`; an ability other than
     * `viewAdmin` must be granted explicitly by the Gate (a rule or a before() hook). The Vue
     * app shows the tools it has a view for (`queues`).
     *
     * @param \Closure(RouteRegistrar): void $routes
     */
    public function tool(string $name, string $label, \Closure $routes, string $ability = 'viewAdmin'): self
    {
        if (preg_match('/^[a-z0-9][a-z0-9_-]*$/', $name) !== 1) {
            throw new \InvalidArgumentException("Invalid admin tool name {$name}.");
        }
        if (isset($this->tools[$name])) {
            throw new \LogicException("The admin tool {$name} is already registered.");
        }
        if ($label === '' || $ability === '') {
            throw new \InvalidArgumentException('An admin tool needs a label and an ability.');
        }
        $this->tools[$name] = ['label' => $label, 'ability' => $ability];
        $routes($this->app
            ->prefix($this->url('api/tools/' . $name))
            ->middleware(new AdminMiddleware($this, $this->app->container()))
            ->middleware(new AdminToolMiddleware($this->app->container(), $ability)));
        return $this;
    }

    /** Built-in texts: `en` (default) or `pt_BR`. */
    public function locale(string $locale): self
    {
        $this->messages = self::MESSAGES[$locale] ?? throw new \InvalidArgumentException("No admin texts for {$locale}; use messages().");
        return $this;
    }

    /** @param array<string, string> $messages Replaces built-in texts by key (see the `en` set). */
    public function messages(array $messages): self
    {
        $this->messages = $messages + $this->messages;
        return $this;
    }

    public function title(string $title): self
    {
        $this->title = $title;
        return $this;
    }

    /**
     * Lets the panel's pages show images from these origins (`https://media.example.com`),
     * besides its own: the thumbnails of `image` fields on a disk whose URLs point elsewhere,
     * such as an S3 bucket. Without it the CSP blocks them and the list shows a link instead.
     */
    public function allowImagesFrom(string ...$origins): self
    {
        foreach ($origins as $origin) {
            if (preg_match('#^https?://[a-z0-9.-]+(:\d{1,5})?$#i', $origin) !== 1) {
                throw new \InvalidArgumentException("{$origin} is not an origin such as https://media.example.com.");
            }
            $this->imageOrigins[] = strtolower($origin);
        }
        $this->imageOrigins = array_values(array_unique($this->imageOrigins));
        return $this;
    }

    /** @internal The Content-Security-Policy of the panel's responses. */
    public function contentSecurityPolicy(): string
    {
        return $this->imageOrigins === []
            ? AdminMiddleware::CSP
            : str_replace("img-src 'self' data: blob:;", "img-src 'self' data: blob: " . implode(' ', $this->imageOrigins) . ';', AdminMiddleware::CSP);
    }

    public function loginUrl(?string $url): self
    {
        $this->loginUrl = $url;
        return $this;
    }

    /** @return array<string, AdminResource> */
    public function resources(): array
    {
        return $this->resources;
    }

    /**
     * @internal
     * @return array<string, array{label: string, ability: string}>
     */
    public function tools(): array
    {
        return $this->tools;
    }

    /** @internal */
    public function resourceBySlug(string $slug): ?AdminResource
    {
        return $this->resources[$slug] ?? null;
    }

    /** @internal The resource registered for an entity class, or a default one. */
    public function resourceFor(string $class): AdminResource
    {
        return $this->registeredFor($class) ?? (class_exists($class)
            ? new AdminResource($class)
            : throw new \InvalidArgumentException("{$class} is not a class."));
    }

    /** @internal The slug of the resource registered for an entity class. */
    public function slugFor(string $class): ?string
    {
        $resource = $this->registeredFor($class);
        $slug = $resource === null ? false : array_search($resource, $this->resources, true);
        return $slug === false ? null : $slug;
    }

    /**
     * @internal
     * @param array<string, int|string|float> $replace
     */
    public function text(string $key, array $replace = []): string
    {
        $text = $this->messages[$key] ?? $key;
        foreach ($replace as $name => $value) {
            $text = str_replace(':' . $name, (string) $value, $text);
        }
        return $text;
    }

    /**
     * @internal
     * @return array<string, string>
     */
    public function allMessages(): array
    {
        return $this->messages;
    }

    /** @internal */
    public function displayTitle(): string
    {
        return $this->title;
    }

    /** @internal */
    public function login(): ?string
    {
        return $this->loginUrl;
    }

    /** @internal */
    public function url(string $path = ''): string
    {
        return $this->prefix . ($path === '' ? '' : '/' . ltrim($path, '/'));
    }

    /** @internal Whether the request goes to the JSON API (tools included). */
    public function isApi(Request $request): bool
    {
        $api = $this->url('api');
        return $request->path === $api || str_starts_with($request->path, $api . '/');
    }

    private function registerRoutes(): void
    {
        $shell = fn (): AdminShell => $this->shell ??= new AdminShell($this);
        // Hashed, immutable files of the Vue build: public, like any static asset.
        $this->app->get($this->url('assets/{file}'), static fn (Request $request, Response $response): Response => $shell()->asset($request, $response))
            ->where('file', '[A-Za-z0-9_-][A-Za-z0-9._-]{0,127}');

        $routes = $this->app->prefix($this->prefix)->middleware(new AdminMiddleware($this, $this->app->container()));
        $controller = function (): AdminController {
            $container = $this->app->container();
            $arcano = $container->has(ArcanoManager::class) ? $container->get(ArcanoManager::class) : null;
            if (!$arcano instanceof ArcanoManager) {
                throw new \LogicException('The admin resources require Nimbus\\Database\\ArcanoServiceProvider.');
            }
            return $this->controller ??= new AdminController($this, $container, $arcano);
        };
        $routes->get('api/meta', fn (Response $response): Response => (new AdminMeta($this, $this->app->container(), $this->resources === [] ? null : $controller()))->handle($response));
        $api = $routes->prefix('api/resources');
        $api->get('{resource}', static fn (Request $request, Response $response): Response => $controller()->index($request, $response));
        $api->post('{resource}', static fn (Request $request, Response $response): Response => $controller()->store($request, $response));
        $api->post('{resource}/bulk', static fn (Request $request, Response $response): Response => $controller()->bulk($request, $response));
        $api->get('{resource}/options/{field}', static fn (Request $request, Response $response): Response => $controller()->options($request, $response));
        $api->get('{resource}/{id}', static fn (Request $request, Response $response): Response => $controller()->show($request, $response));
        $api->put('{resource}/{id}', static fn (Request $request, Response $response): Response => $controller()->update($request, $response));
        // A form with a file saves through POST: the runtime streams a POST multipart body and applies
        // the upload limits per file, while a PUT or PATCH body is buffered whole and capped by the
        // listener body limit before the application can answer a field error.
        $api->post('{resource}/{id}/update', static fn (Request $request, Response $response): Response => $controller()->update($request, $response));
        $api->patch('{resource}/{id}', static fn (Request $request, Response $response): Response => $controller()->update($request, $response));
        $api->delete('{resource}/{id}', static fn (Request $request, Response $response): Response => $controller()->destroy($request, $response));

        // Every other path under the prefix is a screen of the Vue app.
        $routes->get('', static fn (Response $response): Response => $shell()->page($response));
        $routes->get('{path}', static fn (Response $response): Response => $shell()->page($response))
            ->where('path', '(?!api(?:/|$))(?!assets/).+');
    }

    private function registeredFor(string $class): ?AdminResource
    {
        foreach ($this->resources as $resource) {
            if ($resource->entity() === $class || is_a($class, $resource->entity(), true)) {
                return $resource;
            }
        }
        return null;
    }

    /** @param class-string<AdminResource> $class */
    private function instantiate(string $class): AdminResource
    {
        $container = $this->app->container();
        $resource = $container->has($class) ? $container->get($class) : new $class();
        if (!$resource instanceof AdminResource) {
            throw new \LogicException("{$class} must extend " . AdminResource::class . '.');
        }
        return $resource;
    }

    /** @internal Emits a deprecation notice of this package (symfony/deprecation-contracts format). */
    public static function deprecated(string $message): void
    {
        if (function_exists('trigger_deprecation')) {
            trigger_deprecation('pushinbr/nimbus-admin', '0.8.8', $message);
            return;
        }
        @trigger_error('Since pushinbr/nimbus-admin 0.8.8: ' . $message, E_USER_DEPRECATED);
    }
}
