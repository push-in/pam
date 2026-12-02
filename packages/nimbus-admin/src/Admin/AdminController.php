<?php

declare(strict_types=1);

namespace Nimbus\Admin;

use Arcano\Database\Injection\Parameter;
use Arcano\ORM\Select;
use Nimbus\Auth\Gate;
use Nimbus\Container\Container;
use Nimbus\Database\ArcanoManager;
use Nimbus\Http\FormData;
use Nimbus\Http\HttpException;
use Nimbus\Http\ProblemCode;
use Nimbus\Pagination\Paginator;
use Nimbus\Validation\ValidationException;
use Pam\Http\Request;
use Pam\Http\Response;

/**
 * @internal The JSON API of the admin resources. Field definitions and entity metadata are
 * built once per resource and worker.
 */
final class AdminController
{
    private const int MAX_BULK = 1000;

    private const int MAX_OPTIONS = 500;

    private const int MAX_ID = 64;

    /** Text fields that may be stored empty instead of null. */
    private const array TEXTUAL = ['text', 'textarea', 'email', 'url', 'password'];

    /** @var array<class-string, EntityMetadata> */
    private array $metadata = [];

    /** @var array<string, array<string, AdminField>> */
    private array $fields = [];

    public function __construct(
        private readonly AdminPanel $panel,
        private readonly Container $container,
        private readonly ArcanoManager $arcano,
    ) {
    }

    /**
     * The resource as `GET /api/meta` describes it, or null when the user may not list it.
     *
     * @return array<string, mixed>|null
     */
    public function describe(string $slug, AdminResource $resource): ?array
    {
        if (!$this->allowed('viewAny', $resource->entity())) {
            return null;
        }
        $metadata = $this->metadata($resource);
        $fields = [];
        foreach ($this->fields($slug, $resource) as $field) {
            $fields[] = [
                'name' => $field->name,
                'label' => $field->label,
                'type' => $field->type,
                'required' => $field->required,
                'nullable' => $field->nullable,
                'readonly' => $field->readonly,
                'maxLength' => $field->maxLength,
                'help' => $field->help,
                'options' => $field->type === 'select'
                    ? array_map(static fn (int|string $value, string $label): array => ['value' => $value, 'label' => $label], array_keys($field->options), $field->options)
                    : null,
                'relation' => $field->type === 'belongsTo'
                    ? ['resource' => $field->target === null ? null : $this->panel->slugFor($field->target)]
                    : null,
                'list' => $field->onList,
                'form' => $field->onForm,
                'sortable' => $field->sortable && $field->onList,
                'filterable' => $field->filterable,
            ];
        }
        [$sort, $direction] = $resource->defaultSort() ?? [$metadata->primaryKey, 'desc'];
        $actions = [];
        foreach ($resource->actions() as $name => $action) {
            $actions[] = ['name' => $name, 'label' => $action->label, 'confirm' => $action->destructive];
        }
        return [
            'slug' => $slug,
            'label' => $resource->label(),
            'singular' => $resource->singularLabel(),
            'primaryKey' => $metadata->primaryKey,
            'perPage' => self::perPage($resource->perPage()),
            'searchable' => array_filter($this->fields($slug, $resource), static fn (AdminField $field): bool => $field->searchable) !== [],
            'defaultSort' => ['field' => $sort !== '' ? $sort : $metadata->primaryKey, 'dir' => $direction],
            'fields' => $fields,
            'actions' => $actions,
            'can' => [
                'create' => $this->allowed('create', $resource->entity()),
                'update' => $this->mayEver('update', $resource->entity()),
                'delete' => $this->mayEver('delete', $resource->entity()),
            ],
        ];
    }

    public function index(Request $request, Response $response): Response
    {
        [$slug, $resource] = $this->resource($request);
        $this->authorize('viewAny', $resource->entity());
        $metadata = $this->metadata($resource);
        $fields = $this->fields($slug, $resource);
        $query = $request->query();

        $select = $resource->query($this->arcano->select($resource->entity()), $request);
        foreach ($fields as $field) {
            if ($field->type === 'belongsTo' && $field->onList) {
                $select->load($field->name);
            }
        }
        $search = is_string($query['q'] ?? null) ? trim(mb_substr($query['q'], 0, 200)) : '';
        $searchable = array_keys(array_filter($fields, static fn (AdminField $field): bool => $field->searchable));
        if ($search !== '' && $searchable !== []) {
            $this->search($select, $searchable, $search);
        }

        $filters = is_array($query['filter'] ?? null) ? $query['filter'] : [];
        foreach ($filters as $name => $value) {
            $field = $fields[(string) $name] ?? null;
            if ($field === null || !$field->filterable || !is_string($value) || $value === '' || strlen($value) > self::MAX_ID) {
                continue;
            }
            match ($field->type) {
                'boolean' => $select->where($field->name, in_array($value, ['1', 'true'], true)),
                'belongsTo' => $select->where($metadata->innerKeys[$field->name] ?? $field->name . '_id', $value),
                default => array_key_exists($value, $field->options) ? $select->where($field->name, $value) : null,
            };
        }

        [$sort, $direction] = $resource->defaultSort() ?? [$metadata->primaryKey, 'desc'];
        $requested = is_string($query['sort'] ?? null) ? $query['sort'] : null;
        if ($requested !== null && isset($fields[$requested]) && $fields[$requested]->sortable && $fields[$requested]->onList) {
            $sort = $requested;
            $direction = ($query['dir'] ?? 'asc') === 'desc' ? 'desc' : 'asc';
        }
        $select->orderBy($sort !== '' ? $sort : $metadata->primaryKey, strtoupper($direction));

        $perPage = self::perPage(self::integer($query['perPage'] ?? null) ?? $resource->perPage());
        $page = max(1, self::integer($query['page'] ?? null) ?? 1);
        $total = (clone $select)->count();
        $items = [];
        foreach ((clone $select)->limit($perPage)->offset(($page - 1) * $perPage)->fetchAll() as $entity) {
            $items[] = $this->item($slug, $resource, $entity);
        }
        return $response->json([
            'data' => $items,
            'meta' => ['total' => $total, 'page' => $page, 'perPage' => $perPage, 'lastPage' => max(1, (int) ceil($total / $perPage))],
        ]);
    }

    public function show(Request $request, Response $response): Response
    {
        [$slug, $resource] = $this->resource($request);
        $entity = $this->find($request, $resource);
        $this->authorize('viewAny', $resource->entity());
        return $response->json(['data' => $this->item($slug, $resource, $entity)]);
    }

    public function store(Request $request, Response $response): Response
    {
        [$slug, $resource] = $this->resource($request);
        $this->authorize('create', $resource->entity());
        $entity = $this->newEntity($resource->entity());
        $this->save($request, $slug, $resource, $entity, true, false);
        return $response->json(['data' => $this->item($slug, $resource, $entity)], 201);
    }

    public function update(Request $request, Response $response): Response
    {
        [$slug, $resource] = $this->resource($request);
        $entity = $this->find($request, $resource);
        $this->authorize('update', $entity);
        $this->save($request, $slug, $resource, $entity, false, $request->method === 'PATCH');
        return $response->json(['data' => $this->item($slug, $resource, $entity)]);
    }

    public function destroy(Request $request, Response $response): Response
    {
        [, $resource] = $this->resource($request);
        $entity = $this->find($request, $resource);
        $this->authorize('delete', $entity);
        $this->arcano->entityManager()->delete($entity)->run();
        return $response->status(204)->send(null);
    }

    public function bulk(Request $request, Response $response): Response
    {
        [, $resource] = $this->resource($request);
        $input = FormData::parse($request);
        $name = is_string($input['action'] ?? null) ? $input['action'] : '';
        $actions = $resource->actions();
        if ($name !== 'delete' && !isset($actions[$name])) {
            throw new HttpException(404, ProblemCode::NotFound, 'Unknown admin action.');
        }
        $ids = array_values(array_unique(array_map(
            static fn (int|string $id): string => (string) $id,
            array_filter(
                is_array($input['ids'] ?? null) ? $input['ids'] : [],
                static fn (mixed $id): bool => (is_string($id) && $id !== '' && strlen($id) <= self::MAX_ID) || is_int($id),
            ),
        )));
        if ($ids === []) {
            throw new ValidationException(['ids' => [$this->panel->text('nothing_selected')]]);
        }
        if (count($ids) > self::MAX_BULK) {
            throw new ValidationException(['ids' => ['Too many records selected.']]);
        }
        $metadata = $this->metadata($resource);
        $entities = [...$resource->query($this->arcano->select($resource->entity()), $request)
            ->where([$metadata->primaryKey => ['in' => new Parameter($ids)]])
            ->fetchAll()];
        $ability = $name === 'delete' ? 'delete' : $actions[$name]->ability;
        foreach ($entities as $entity) {
            $this->authorize($ability, $entity);
        }
        if ($name === 'delete') {
            $manager = $this->arcano->entityManager();
            foreach ($entities as $entity) {
                $manager->delete($entity);
            }
            $manager->run();
            $message = $this->panel->text('bulk_deleted', ['count' => count($entities)]);
        } else {
            $message = ($actions[$name]->handler)($entities, $this->arcano)
                ?? $this->panel->text('bulk_done', ['count' => count($entities)]);
        }
        return $response->json(['message' => $message, 'count' => count($entities)]);
    }

    /** Choices of a `belongsTo` (or `select`) field, filtered by `q` over the target's searchable fields. */
    public function options(Request $request, Response $response): Response
    {
        [$slug, $resource] = $this->resource($request);
        $this->authorize('viewAny', $resource->entity());
        $field = $this->fields($slug, $resource)[(string) $request->route('field')] ?? null;
        if ($field === null || !in_array($field->type, ['belongsTo', 'select'], true)) {
            throw new HttpException(404, ProblemCode::NotFound, 'Unknown admin field.');
        }
        $q = $request->query()['q'] ?? null;
        $search = is_string($q) ? trim(mb_substr($q, 0, 200)) : '';
        $options = [];
        if ($field->type === 'select') {
            foreach ($field->options as $value => $label) {
                if ($search === '' || mb_stripos($label, $search) !== false) {
                    $options[] = ['value' => $value, 'label' => $label];
                }
            }
            return $response->json(['data' => $options]);
        }
        foreach ($this->relationOptions($field, $search) as $value => $label) {
            $options[] = ['value' => (string) $value, 'label' => $label];
        }
        return $response->json(['data' => $options]);
    }

    /**
     * Whether the ability is granted; resources without a policy or Gate rule only need `viewAdmin`.
     *
     * @param object|class-string $subject
     */
    public function allowed(string $ability, object|string $subject): bool
    {
        $gate = $this->container->get(Gate::class);
        if (!$gate instanceof Gate) {
            return false;
        }
        if ($gate->policyFor($subject) === null && !$gate->has($ability)) {
            return true;
        }
        return $gate->check($gate->principal(), $ability, [$subject]);
    }

    /** @return array{id: string, title: string, values: array<string, mixed>, display: array<string, string>, can: array{update: bool, delete: bool}} */
    private function item(string $slug, AdminResource $resource, object $entity): array
    {
        $values = [];
        $display = [];
        foreach ($this->fields($slug, $resource) as $name => $field) {
            if ($field->type !== 'password' && ($field->onForm || $field->onList)) {
                $values[$name] = $this->value($field, $entity);
            }
            if ($field->onList) {
                $display[$name] = $this->display($field, $entity);
            }
        }
        return [
            'id' => $this->identifier($entity, $this->metadata($resource)),
            'title' => $resource->title($entity),
            'values' => $values,
            'display' => $display,
            'can' => ['update' => $this->allowed('update', $entity), 'delete' => $this->allowed('delete', $entity)],
        ];
    }

    /** Validates and writes the input, then persists; throws ValidationException (422) on invalid input. */
    private function save(Request $request, string $slug, AdminResource $resource, object $entity, bool $creating, bool $partial): void
    {
        $input = FormData::parse($request);
        $fields = array_filter(
            $this->fields($slug, $resource),
            static fn (AdminField $field): bool => $field->onForm && !$field->readonly && $field->type !== 'id',
        );
        if ($partial) {
            $fields = array_intersect_key($fields, $input);
        }
        $errors = [];
        $values = [];
        $class = $resource->input();
        if ($class !== null) {
            $validated = $class::from(array_intersect_key($input, $fields));
            foreach ($fields as $name => $field) {
                if (property_exists($validated, $name)) {
                    $value = (new \ReflectionProperty($validated, $name))->getValue($validated);
                    $values[$name] = $field->type === 'belongsTo' ? $this->cast($field, $value, $errors) : $value;
                }
            }
        } else {
            foreach ($fields as $name => $field) {
                $values[$name] = $this->cast($field, $input[$name] ?? null, $errors);
            }
        }
        if ($errors !== []) {
            throw new ValidationException($errors);
        }
        foreach ($values as $name => $value) {
            self::write($entity, $name, $value);
        }
        $resource->saving($entity, $creating);
        $this->arcano->entityManager()->persist($entity)->run();
    }

    /** @param array<string, list<string>> $errors */
    private function cast(AdminField $field, mixed $raw, array &$errors): mixed
    {
        $name = $field->name;
        $fail = function (string $key, array $replace = []) use (&$errors, $name, $field): null {
            /** @var array<string, int|string> $replace */
            $errors[$name][] = $this->panel->text($key, ['field' => $field->label] + $replace);
            return null;
        };
        if ($field->type === 'boolean') {
            return in_array($raw, ['1', 'on', 'true', true, 1], true);
        }
        if ($field->type === 'json' && is_array($raw)) {
            return $raw;
        }
        if (is_int($raw) || is_float($raw)) {
            $raw = (string) $raw;
        }
        if (!is_string($raw) || trim($raw) === '') {
            if ($field->required || (!$field->nullable && !in_array($field->type, self::TEXTUAL, true))) {
                return $fail('required');
            }
            return $field->nullable ? null : '';
        }
        if (in_array($field->type, self::TEXTUAL, true)) {
            $raw = str_replace("\r\n", "\n", $field->type === 'textarea' ? $raw : trim($raw));
        } else {
            $raw = trim($raw);
        }
        $value = match ($field->type) {
            'number' => preg_match('/^-?\d{1,18}$/', $raw) === 1 ? (int) $raw : $fail('invalid'),
            'decimal' => is_numeric($raw) ? (float) $raw : $fail('invalid'),
            'email' => filter_var($raw, FILTER_VALIDATE_EMAIL) !== false ? $raw : $fail('invalid'),
            'url' => filter_var($raw, FILTER_VALIDATE_URL) !== false && preg_match('#^https?://#i', $raw) === 1 ? $raw : $fail('invalid'),
            'date' => self::date('Y-m-d', $raw) ?? $fail('invalid'),
            'datetime' => self::date('Y-m-d\TH:i', $raw) ?? self::date('Y-m-d\TH:i:s', $raw) ?? self::date('Y-m-d H:i:s', $raw) ?? $fail('invalid'),
            'time' => preg_match('/^\d{2}:\d{2}(:\d{2})?$/', $raw) === 1 ? $raw : $fail('invalid'),
            'json' => json_validate($raw) ? json_decode($raw, true) : $fail('invalid'),
            'select' => array_key_exists($raw, $field->options)
                ? ($field->enum !== null ? $field->enum::tryFrom(is_numeric($raw) && is_int(array_key_first($field->options)) ? (int) $raw : $raw) : $raw)
                : $fail('invalid'),
            'belongsTo' => $this->related($field, $raw) ?? $fail('invalid'),
            default => $raw,
        };
        if ($value === null) {
            return null;
        }
        if (is_string($value) && $field->maxLength !== null && mb_strlen($value) > $field->maxLength) {
            return $fail('too_long', ['max' => $field->maxLength]);
        }
        foreach ($field->rules as $rule) {
            $message = $rule->validate($field->label, $value instanceof \BackedEnum ? $value->value : $value);
            if ($message !== null) {
                $errors[$name][] = $message;
            }
        }
        return $value;
    }

    private function related(AdminField $field, string $id): ?object
    {
        if ($field->target === null || strlen($id) > self::MAX_ID) {
            return null;
        }
        $metadata = $this->metadataOf($field->target);
        return $this->arcano->select($field->target)->where($metadata->primaryKey, $id)->fetchOne();
    }

    /** @return array<string, string> */
    private function relationOptions(AdminField $field, string $search): array
    {
        if ($field->target === null) {
            return [];
        }
        $target = $this->panel->resourceFor($field->target);
        $metadata = $this->metadataOf($field->target);
        $select = $this->arcano->select($field->target)->orderBy($metadata->primaryKey)->limit(self::MAX_OPTIONS);
        if ($search !== '') {
            $searchable = [];
            foreach ($target->fields($metadata->fields) as $candidate) {
                if ($candidate->searchable) {
                    $searchable[] = $candidate->name;
                }
            }
            if ($searchable === []) {
                return [];
            }
            $this->search($select, $searchable, $search);
        }
        $options = [];
        foreach ($select->fetchAll() as $entity) {
            $options[$this->identifier($entity, $metadata)] = $target->title($entity);
        }
        return $options;
    }

    /**
     * @template T of object
     * @param Select<T> $select
     * @param list<string> $columns
     */
    private function search(Select $select, array $columns, string $search): void
    {
        $operator = $this->arcano->database()->getType() === 'Postgres' ? 'ILIKE' : 'LIKE';
        $pattern = '%' . addcslashes($search, '%_\\') . '%';
        $select->where(['@or' => array_map(static fn (string $name): array => [$name => [$operator => $pattern]], $columns)]);
    }

    /** The JSON value a form edits: ids for relations, `Y-m-d`/`Y-m-d\TH:i:s`/`H:i` for dates, enum values. */
    private function value(AdminField $field, object $entity): mixed
    {
        $value = self::read($entity, $field->name);
        return match (true) {
            $value === null => null,
            $field->type === 'belongsTo' && is_object($value) => $this->identifier($value, $this->metadataOf($value::class)),
            $value instanceof \DateTimeInterface => $value->format(match ($field->type) {
                'date' => 'Y-m-d',
                'time' => 'H:i',
                default => 'Y-m-d\TH:i:s',
            }),
            $value instanceof \BackedEnum => $value->value,
            is_scalar($value), is_array($value) => $value,
            $value instanceof \JsonSerializable => $value->jsonSerialize(),
            $value instanceof \Stringable => (string) $value,
            default => null,
        };
    }

    private function display(AdminField $field, object $entity): string
    {
        $value = self::read($entity, $field->name);
        if ($field->format !== null) {
            return ($field->format)($value, $entity);
        }
        if ($value === null) {
            return '';
        }
        return match (true) {
            $field->type === 'belongsTo' && is_object($value) => $this->panel->resourceFor($value::class)->title($value),
            is_bool($value) => $this->panel->text($value ? 'yes' : 'no'),
            $value instanceof \DateTimeInterface => $value->format(match ($field->type) {
                'date' => 'Y-m-d',
                'time' => 'H:i',
                default => 'Y-m-d H:i',
            }),
            $value instanceof \BackedEnum => $field->options[$value->value] ?? (string) $value->value,
            $field->type === 'select' && (is_string($value) || is_int($value)) => $field->options[$value] ?? (string) $value,
            is_scalar($value) => mb_strimwidth((string) $value, 0, 80, '…'),
            $value instanceof \Stringable => mb_strimwidth((string) $value, 0, 80, '…'),
            default => mb_strimwidth((string) json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), 0, 80, '…'),
        };
    }

    /** @return array{string, AdminResource} */
    private function resource(Request $request): array
    {
        $slug = (string) $request->route('resource');
        $resource = $this->panel->resourceBySlug($slug)
            ?? throw new HttpException(404, ProblemCode::NotFound, 'Unknown admin resource.');
        return [$slug, $resource];
    }

    private function find(Request $request, AdminResource $resource): object
    {
        $id = (string) $request->route('id');
        $metadata = $this->metadata($resource);
        $entity = $id === '' || strlen($id) > self::MAX_ID ? null : $resource
            ->query($this->arcano->select($resource->entity()), $request)
            ->where($metadata->primaryKey, $id)
            ->fetchOne();
        return $entity ?? throw new HttpException(404, ProblemCode::NotFound, 'Record not found.');
    }

    /** @return array<string, AdminField> */
    private function fields(string $slug, AdminResource $resource): array
    {
        if (!isset($this->fields[$slug])) {
            $fields = [];
            foreach ($resource->fields($this->metadata($resource)->fields) as $field) {
                $fields[$field->name] = $field;
            }
            $this->fields[$slug] = $fields;
        }
        return $this->fields[$slug];
    }

    private function metadata(AdminResource $resource): EntityMetadata
    {
        return $this->metadataOf($resource->entity());
    }

    private function metadataOf(string $class): EntityMetadata
    {
        $class = $this->panel->resourceFor($class)->entity();
        return $this->metadata[$class] ??= EntityMetadata::of($this->arcano->orm()->getSchema(), $class);
    }

    private function identifier(object $entity, EntityMetadata $metadata): string
    {
        return self::scalar(self::read($entity, $metadata->primaryKey));
    }

    /**
     * Whether some record may get the ability: rules that need the record itself (a policy
     * method or a Gate closure with a second required parameter) are decided per record.
     *
     * @param class-string $class
     */
    private function mayEver(string $ability, string $class): bool
    {
        $gate = $this->container->get(Gate::class);
        if (!$gate instanceof Gate) {
            return false;
        }
        $policy = $gate->policyFor($class);
        $method = lcfirst(str_replace(['-', '_', ' '], '', ucwords($ability, '-_ ')));
        if ($policy !== null && method_exists($policy, $method)) {
            if ((new \ReflectionMethod($policy, $method))->getNumberOfRequiredParameters() > 1) {
                return true;
            }
        } elseif ($policy === null && $gate->has($ability)) {
            // A Gate closure may type its subject as the entity; the record decides.
            return true;
        }
        return $this->allowed($ability, $class);
    }

    /** @param object|class-string $subject */
    private function authorize(string $ability, object|string $subject): void
    {
        if (!$this->allowed($ability, $subject)) {
            throw new HttpException(403, ProblemCode::Forbidden, 'This action is not authorized.');
        }
    }

    /** @param class-string $class */
    private function newEntity(string $class): object
    {
        $reflection = new \ReflectionClass($class);
        $constructor = $reflection->getConstructor();
        return $constructor === null || $constructor->getNumberOfRequiredParameters() === 0
            ? $reflection->newInstance()
            : $reflection->newInstanceWithoutConstructor();
    }

    private static function perPage(int $perPage): int
    {
        return max(1, min(Paginator::MAX_PER_PAGE, $perPage));
    }

    private static function integer(mixed $value): ?int
    {
        return is_string($value) && preg_match('/^\d{1,9}$/', $value) === 1 ? (int) $value : (is_int($value) ? $value : null);
    }

    private static function read(object $entity, string $property): mixed
    {
        if (!property_exists($entity, $property)) {
            return null;
        }
        $reflection = new \ReflectionProperty($entity, $property);
        return $reflection->isInitialized($entity) ? $reflection->getValue($entity) : null;
    }

    private static function write(object $entity, string $property, mixed $value): void
    {
        if (property_exists($entity, $property)) {
            (new \ReflectionProperty($entity, $property))->setValue($entity, $value);
        }
    }

    private static function date(string $format, string $value): ?\DateTimeImmutable
    {
        $date = \DateTimeImmutable::createFromFormat('!' . $format, $value);
        return $date !== false && $date->format($format) === $value ? $date : null;
    }

    private static function scalar(mixed $value): string
    {
        return is_scalar($value) || $value instanceof \Stringable ? (string) $value : '';
    }
}
