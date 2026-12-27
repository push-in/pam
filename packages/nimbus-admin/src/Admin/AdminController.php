<?php

declare(strict_types=1);

namespace Nimbus\Admin;

use Arcano\Database\Injection\Parameter;
use Arcano\Database\Schema\AbstractColumn;
use Arcano\ORM\Select;
use Nimbus\Auth\Gate;
use Nimbus\Container\Container;
use Nimbus\Database\ArcanoManager;
use Nimbus\Http\FormData;
use Nimbus\Http\HttpException;
use Nimbus\Http\ProblemCode;
use Nimbus\Http\UploadedFile;
use Nimbus\Pagination\Paginator;
use Nimbus\Storage\Disk;
use Nimbus\Storage\StorageManager;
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
            $children = $field->type === 'hasMany' ? $this->children($resource, $field) : null;
            if ($field->type === 'hasMany' ? $children === null : !$field->onList && !$field->onForm && !$field->filterable) {
                continue; // a hidden field, or children the user may not list, are no business of the client
            }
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
                'relation' => match ($field->type) {
                    'belongsTo' => ['resource' => $field->target === null ? null : $this->panel->slugFor($field->target)],
                    'hasMany' => $children,
                    default => null,
                },
                'file' => $field->type === 'file' ? ['image' => $field->image, 'accept' => $field->accept, 'maxSize' => $field->maxSize] : null,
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
        $matchesNothing = false;
        foreach ($filters as $name => $value) {
            $field = $fields[(string) $name] ?? null;
            if ($field === null || !$field->filterable || $value === '' || $value === null) {
                continue;
            }
            if ($field->type === 'belongsTo') {
                // Only a row the field could offer: the filter is no way around the target's scope.
                // Any other value (a deleted parent, an unknown id) matches no row, so the children
                // of a parent that is gone are never the whole list.
                if (is_string($value) && strlen($value) <= self::MAX_ID && $field->target !== null
                    && ($this->relationSelect($request, $field)?->where($this->metadataOf($field->target)->primaryKey, $value)->count() ?? 0) > 0) {
                    $select->where($metadata->innerKeys[$field->name] ?? $field->name . '_id', $value);
                } else {
                    $matchesNothing = true;
                }
                continue;
            }
            if (!is_string($value) || strlen($value) > self::MAX_ID) {
                continue;
            }
            match ($field->type) {
                'boolean' => $select->where($field->name, in_array($value, ['1', 'true'], true)),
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
        $total = $matchesNothing ? 0 : (clone $select)->count();
        $items = [];
        foreach ($matchesNothing ? [] : (clone $select)->limit($perPage)->offset(($page - 1) * $perPage)->fetchAll() as $entity) {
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
        [$slug, $resource] = $this->resource($request);
        $entity = $this->find($request, $resource);
        $this->authorize('delete', $entity);
        $this->arcano->entityManager()->delete($entity)->run();
        $this->deleteFilesOf($slug, $resource, $entity);
        return $response->status(204)->send(null);
    }

    public function bulk(Request $request, Response $response): Response
    {
        [$slug, $resource] = $this->resource($request);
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
            foreach ($entities as $entity) {
                $this->deleteFilesOf($slug, $resource, $entity);
            }
            $message = $this->panel->text('bulk_deleted', ['count' => count($entities)]);
        } else {
            $message = ($actions[$name]->handler)($entities, $this->arcano)
                ?? $this->panel->text('bulk_done', ['count' => count($entities)]);
        }
        return $response->json(['message' => $message, 'count' => count($entities)]);
    }

    /**
     * Choices of a `belongsTo` (or `select`) field, filtered by `q` over the target's searchable
     * fields. With `record`, the id of a record of this resource the user may update, the
     * choices keep the row that record points to, even outside the target's scope.
     */
    public function options(Request $request, Response $response): Response
    {
        [$slug, $resource] = $this->resource($request);
        $this->authorize('viewAny', $resource->entity());
        $field = $this->fields($slug, $resource)[(string) $request->route('field')] ?? null;
        if ($field === null || !in_array($field->type, ['belongsTo', 'select'], true) || (!$field->onForm && !$field->filterable)) {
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
        $record = $request->query()['record'] ?? null;
        $entity = is_string($record) && $record !== '' ? $this->findById($request, $resource, $record) : null;
        if ($entity !== null && !$this->allowed('update', $entity)) {
            $entity = null;
        }
        foreach ($this->relationOptions($request, $field, $search, $entity) as $value => $label) {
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

    /**
     * Where the children of a `hasMany` field are listed: the child resource and its
     * `belongsTo` field back to the parent, which filters its list (`filter[field]=id`) and
     * which a new child's form starts with. Null when the user may not list the children.
     *
     * @return array{resource: string, field: string}|null
     * @throws \LogicException When the panel or the schema cannot list the children.
     */
    private function children(AdminResource $resource, AdminField $field): ?array
    {
        $parent = $resource->entity();
        $target = $field->target ?? '';
        $slug = $this->panel->slugFor($target);
        $child = $slug === null ? null : $this->panel->resourceBySlug($slug);
        if ($slug === null || $child === null) {
            throw new \LogicException("The hasMany field {$field->name} of {$parent} needs an admin resource for {$target}.");
        }
        $relation = $this->metadataOf($parent)->hasMany[$field->name] ?? null;
        if ($relation === null || $relation['target'] !== $target) {
            throw new \LogicException("{$parent} has no has-many relation {$field->name} to {$target}.");
        }
        $childMetadata = $this->metadataOf($target);
        foreach ($this->fields($slug, $child) as $name => $candidate) {
            if ($candidate->type === 'belongsTo' && $candidate->target === $parent && $candidate->filterable
                && ($childMetadata->innerKeys[$name] ?? null) === $relation['outerKey']) {
                // Checked after the configuration, so a wrong field fails for every user.
                return $this->allowed('viewAny', $target) ? ['resource' => $slug, 'field' => $name] : null;
            }
        }
        throw new \LogicException("The admin resource of {$target} needs a filterable belongsTo field to {$parent} for the hasMany field {$field->name}.");
    }

    /** @return array{id: string, title: string, values: array<string, mixed>, display: array<string, string>, can: array{update: bool, delete: bool}} */
    private function item(string $slug, AdminResource $resource, object $entity): array
    {
        $metadata = $this->metadata($resource);
        $values = [];
        $display = [];
        $update = $this->allowed('update', $entity);
        foreach ($this->fields($slug, $resource) as $name => $field) {
            // A field only the form shows is for who may open the form: the list and the
            // record (viewAny) carry it only when the user may update the record.
            if ($field->type !== 'password' && ($field->onList || ($field->onForm && $update))) {
                $values[$name] = $this->value($field, $entity, $metadata);
            }
            if ($field->onList && $field->type !== 'password') {
                $display[$name] = $this->display($field, $entity, $metadata);
            }
        }
        return [
            'id' => $this->identifier($entity, $metadata),
            'title' => $resource->title($entity),
            'values' => $values,
            'display' => $display,
            'can' => ['update' => $update, 'delete' => $this->allowed('delete', $entity)],
        ];
    }

    /** Validates and writes the input, then persists; throws ValidationException (422) on invalid input. */
    private function save(Request $request, string $slug, AdminResource $resource, object $entity, bool $creating, bool $partial): void
    {
        $input = FormData::parse($request);
        $metadata = $this->metadata($resource);
        // fields() leaves credentials out already; the write checks again, so no later change
        // to the field list can make one writable.
        $fields = array_filter(
            $this->fields($slug, $resource),
            static fn (AdminField $field): bool => $field->onForm && !$field->readonly && $field->type !== 'id' && !$metadata->secret($field->name),
        );
        $uploads = array_filter($fields, static fn (AdminField $field): bool => $field->type === 'file');
        $fields = array_diff_key($fields, $uploads);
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
                    $values[$name] = match (true) {
                        $field->type === 'belongsTo' => $this->cast($request, $field, $value, $errors, $entity, $metadata),
                        // An Input reads a day at midnight of the application zone and keeps a
                        // time of day as text: store them as the API does.
                        $field->type === 'date' && $value instanceof \DateTimeInterface => $this->dayOrTime($field, $value->format('Y-m-d'), $entity, $metadata),
                        $field->type === 'time' && is_string($value) && self::holdsDates($entity, $name) => $this->dayOrTime($field, $value, $entity, $metadata)
                            ?? $this->reject($errors, $field),
                        default => $value,
                    };
                }
            }
        } else {
            foreach ($fields as $name => $field) {
                $raw = $input[$name] ?? null;
                if ($field->type === 'password' && !$creating && (!is_string($raw) || trim($raw) === '')) {
                    continue; // a password is never sent to the client: left blank, it keeps the value
                }
                $values[$name] = $this->cast($request, $field, $raw, $errors, $entity, $metadata);
            }
        }
        $files = [];
        foreach ($uploads as $name => $field) {
            $file = FormData::file($request, $name);
            $remove = in_array($input["{$name}__remove"] ?? null, ['1', 'true', 'on'], true);
            $current = self::read($entity, $name);
            $current = is_string($current) && $current !== '' ? $current : null;
            if ($file === null && !$remove) {
                if ($creating && $field->required) {
                    $errors[$name][] = $this->panel->text('required', ['field' => $field->label]);
                }
                continue; // nothing sent: the record keeps its file
            }
            if ($file === null) {
                if ($field->required) {
                    $errors[$name][] = $this->panel->text('required', ['field' => $field->label]);
                    continue;
                }
                $files[$name] = [$field->nullable ? null : '', null, $current];
                continue;
            }
            $message = $this->rejectFile($field, $file);
            if ($message !== null) {
                $errors[$name][] = $message;
                continue;
            }
            $files[$name] = [null, $file, $current];
        }
        if ($errors !== []) {
            throw new ValidationException($errors);
        }
        foreach ($values as $name => $value) {
            self::write($entity, $name, $value);
        }
        // New files are stored before the record is saved and deleted again if the save fails;
        // the files they replace are deleted only once the record points to the new ones.
        $stored = [];
        try {
            foreach ($files as $name => [$value, $file, ]) {
                if ($file !== null) {
                    $value = $file->store($this->disk($uploads[$name]), $slug . '/' . $name);
                    $stored[] = [$uploads[$name], $value];
                }
                self::write($entity, $name, $value);
            }
            $resource->saving($entity, $creating);
            $this->arcano->entityManager()->persist($entity)->run();
        } catch (\Throwable $failure) {
            foreach ($stored as [$field, $path]) {
                $this->deleteFile($field, $path);
            }
            throw $failure;
        }
        foreach ($files as $name => [, , $replaced]) {
            if ($replaced !== null && $replaced !== self::read($entity, $name)) {
                $this->deleteFile($uploads[$name], $replaced);
            }
        }
    }

    /** The validation message for an upload the field refuses, or null. */
    private function rejectFile(AdminField $field, UploadedFile $file): ?string
    {
        if (!$file->isValid() || $file->size > $field->maxSize) {
            // PHP's own size limits (upload_max_filesize) end as a failed upload too.
            return in_array($file->error, [\UPLOAD_ERR_OK, \UPLOAD_ERR_INI_SIZE, \UPLOAD_ERR_FORM_SIZE], true)
                ? $this->panel->text('file_too_large', ['field' => $field->label, 'max' => self::megabytes($field->maxSize)])
                : $this->panel->text('invalid', ['field' => $field->label]);
        }
        if ($field->accept !== [] && !in_array($file->mediaType(), $field->accept, true)) {
            return $this->panel->text('file_type', ['field' => $field->label]);
        }
        return null;
    }

    /** The files of the record's `file` fields, deleted with it unless a field keeps them. */
    private function deleteFilesOf(string $slug, AdminResource $resource, object $entity): void
    {
        foreach ($this->fields($slug, $resource) as $name => $field) {
            $path = self::read($entity, $name);
            if ($field->type === 'file' && !$field->keepOnDelete && is_string($path) && $path !== '') {
                $this->deleteFile($field, $path);
            }
        }
    }

    private function deleteFile(AdminField $field, string $path): void
    {
        try {
            $this->disk($field)->delete($path);
        } catch (\Throwable) {
            // A file already gone, or a disk that refuses, never undoes the record's change.
        }
    }

    /** The disk's public URL, or a signed one valid for 10 minutes on a disk without public URLs. */
    private function fileUrl(AdminField $field, string $path): ?string
    {
        $disk = $this->disk($field);
        try {
            return $disk->url($path);
        } catch (\Throwable) {
            try {
                return $disk->temporaryUrl($path, 600);
            } catch (\Throwable) {
                return null;
            }
        }
    }

    private function disk(AdminField $field): Disk
    {
        $storage = $this->container->get(StorageManager::class);
        if (!$storage instanceof StorageManager) {
            throw new \LogicException("The file field {$field->name} needs Nimbus storage (StorageServiceProvider).");
        }
        return $storage->disk($field->disk);
    }

    private static function megabytes(int $bytes): string
    {
        return rtrim(rtrim(number_format($bytes / 1048576, 1, '.', ''), '0'), '.') . ' MB';
    }

    /** @param array<string, list<string>> $errors */
    private function cast(Request $request, AdminField $field, mixed $raw, array &$errors, object $entity, EntityMetadata $metadata): mixed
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
        if ($field->type === 'json' && (is_array($raw) || is_bool($raw))) {
            // Decoded JSON from the client: kept when the property can hold it, sent back as text
            // to a property that only takes a string (a json column read as text).
            return match (true) {
                self::holds($entity, $name, $raw) => $raw,
                self::holds($entity, $name, '') => json_encode($raw, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
                default => $fail('invalid'),
            };
        }
        if (is_int($raw) || is_float($raw)) {
            $raw = (string) $raw;
        }
        if ($raw !== null && !is_string($raw)) {
            return $fail('invalid'); // a list or an object where the field takes one value
        }
        if ($raw === null || trim($raw) === '') {
            $default = !$field->required && !$field->nullable ? $metadata->defaultOf($name) : null;
            if ($default !== null && !in_array($field->type, self::TEXTUAL, true)) {
                // Left blank, a field the form shows as optional takes its default (a price
                // column `NOT NULL DEFAULT 0`), as a new record would, instead of failing.
                [$value, $input] = $default;
                if ($input !== null && strcasecmp($input, AbstractColumn::DATETIME_NOW) === 0 && in_array($field->type, ['date', 'datetime', 'time'], true)) {
                    // A column that defaults to the time of the insert: now, in the field's zone,
                    // written the way the field reads typed input.
                    $input = (new \DateTimeImmutable('now', $this->zone($field, $metadata)))
                        ->format(match ($field->type) { 'date' => 'Y-m-d', 'time' => 'H:i:s', default => 'Y-m-d H:i:s' });
                }
                return $input !== null ? $this->cast($request, $field, $input, $errors, $entity, $metadata) : $value;
            }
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
        $json = $field->type === 'json' && json_validate($raw) ? [json_decode($raw, true)] : null;
        $value = match ($field->type) {
            'number' => preg_match('/^-?\d{1,18}$/', $raw) === 1 ? (int) $raw : $fail('invalid'),
            'decimal' => is_numeric($raw) ? (float) $raw : $fail('invalid'),
            'email' => filter_var($raw, FILTER_VALIDATE_EMAIL) !== false ? $raw : $fail('invalid'),
            'url' => filter_var($raw, FILTER_VALIDATE_URL) !== false && preg_match('#^https?://#i', $raw) === 1 ? $raw : $fail('invalid'),
            'date', 'time' => $this->dayOrTime($field, $raw, $entity, $metadata) ?? $fail('invalid'),
            'datetime' => self::date(match (strlen($raw)) {
                19 => str_contains($raw, 'T') ? 'Y-m-d\TH:i:s' : 'Y-m-d H:i:s',
                default => 'Y-m-d\TH:i',
            }, $raw, $this->zone($field, $metadata)) ?? $fail('invalid'),
            // Valid JSON either way. A property typed to take a string and not an array (a json
            // column read as text) gets the text as typed, so `"dark"` and `null` stay JSON;
            // otherwise decoded when the property can hold it; anything else is a validation
            // error, not a TypeError.
            'json' => match (true) {
                $json === null => $fail('invalid'),
                self::holds($entity, $name, $raw) && !self::holds($entity, $name, []) => $raw,
                self::holds($entity, $name, $json[0]) => $json[0],
                self::holds($entity, $name, $raw) => $raw,
                default => $fail('invalid'),
            },
            'select' => array_key_exists($raw, $field->options)
                ? ($field->enum !== null ? $field->enum::tryFrom(is_numeric($raw) && is_int(array_key_first($field->options)) ? (int) $raw : $raw) : $raw)
                : $fail('invalid'),
            'belongsTo' => $this->related($request, $field, $raw, $entity) ?? $fail('invalid'),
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

    /**
     * The record a belongsTo field may point to: one the user could pick, or the one the
     * record already points to (saving another field must not unlink it).
     */
    private function related(Request $request, AdminField $field, string $id, object $entity): ?object
    {
        if ($field->target === null || strlen($id) > self::MAX_ID) {
            return null;
        }
        $metadata = $this->metadataOf($field->target);
        $current = $this->currentRelated($field, $entity);
        if ($current !== null && $this->identifier($current, $metadata) === $id) {
            return $current;
        }
        return $this->relationSelect($request, $field)?->where($metadata->primaryKey, $id)->fetchOne();
    }

    /**
     * The choices of a belongsTo field: the target rows the user may list, through the target
     * resource's query() and its viewAny ability, filtered by the target's searchable fields,
     * plus the record the edited one points to.
     *
     * @return array<string, string>
     */
    private function relationOptions(Request $request, AdminField $field, string $search, ?object $entity): array
    {
        if ($field->target === null) {
            return [];
        }
        $target = $this->panel->resourceFor($field->target);
        $metadata = $this->metadataOf($field->target);
        $options = [];
        $select = $this->relationSelect($request, $field);
        if ($select !== null && $search !== '') {
            $searchable = [];
            foreach ($this->fields($this->panel->slugFor($field->target) ?? "\0" . $field->target, $target) as $candidate) {
                if ($candidate->searchable) {
                    $searchable[] = $candidate->name;
                }
            }
            if ($searchable === []) {
                $select = null;
            } else {
                $this->search($select, $searchable, $search);
            }
        }
        if ($select !== null) {
            foreach ($select->orderBy($metadata->primaryKey)->limit(self::MAX_OPTIONS)->fetchAll() as $option) {
                $options[$this->identifier($option, $metadata)] = $target->title($option);
            }
        }
        $current = $entity === null ? null : $this->currentRelated($field, $entity);
        if ($current !== null && ($search === '' || mb_stripos($target->title($current), $search) !== false)) {
            $options[$this->identifier($current, $metadata)] ??= $target->title($current);
        }
        return $options;
    }

    /**
     * Target rows a belongsTo field may offer: none without viewAny on the target, else the
     * target resource's query() (a resource scoped to some rows must not leak the others
     * through a relation on another resource).
     *
     * @return Select<object>|null
     */
    private function relationSelect(Request $request, AdminField $field): ?Select
    {
        if ($field->target === null || !$this->allowed('viewAny', $field->target)) {
            return null;
        }
        return $this->panel->resourceFor($field->target)->query($this->arcano->select($field->target), $request);
    }

    private function currentRelated(AdminField $field, object $entity): ?object
    {
        $value = self::read($entity, $field->name);
        return is_object($value) && $field->target !== null && $value instanceof $field->target ? $value : null;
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
    private function value(AdminField $field, object $entity, EntityMetadata $metadata): mixed
    {
        $value = self::read($entity, $field->name);
        return match (true) {
            $value === null => null,
            $field->type === 'file' => is_string($value) && $value !== '' ? $this->fileUrl($field, $value) : null,
            $field->type === 'belongsTo' && is_object($value) => $this->identifier($value, $this->metadataOf($field->target ?? $value::class)),
            $value instanceof \DateTimeInterface => $this->dateText($field, $value, $metadata, true),
            $value instanceof \BackedEnum => $value->value,
            is_scalar($value), is_array($value) => $value,
            $value instanceof \JsonSerializable => $value->jsonSerialize(),
            $value instanceof \Stringable => (string) $value,
            default => null,
        };
    }

    private function display(AdminField $field, object $entity, EntityMetadata $metadata): string
    {
        $value = self::read($entity, $field->name);
        if ($field->format !== null) {
            return ($field->format)($value, $entity);
        }
        if ($value === null) {
            return '';
        }
        return match (true) {
            $field->type === 'file' => is_string($value) ? basename($value) : '',
            $field->type === 'belongsTo' && is_object($value) => $this->panel->resourceFor($field->target ?? $value::class)->title($value),
            is_bool($value) => $this->panel->text($value ? 'yes' : 'no'),
            $value instanceof \DateTimeInterface => $this->dateText($field, $value, $metadata, false),
            $value instanceof \BackedEnum => $field->options[$value->value] ?? (string) $value->value,
            $field->type === 'select' && (is_string($value) || is_int($value)) => $field->options[$value] ?? (string) $value,
            is_scalar($value) => mb_strimwidth((string) $value, 0, 80, '…'),
            $value instanceof \Stringable => mb_strimwidth((string) $value, 0, 80, '…'),
            default => mb_strimwidth((string) json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), 0, 80, '…'),
        };
    }

    /**
     * The zone a date or time field is shown and read in, the same both ways. A datetime is an
     * instant: the API shows it in the zone of the application (`date_default_timezone_get()`)
     * and reads a value without an offset in that zone. A date and a time of day are calendar
     * values: they stay in the zone of the database connection, the one Arcano reads and writes
     * them in, so the stored day never moves.
     */
    private function zone(AdminField $field, EntityMetadata $metadata): \DateTimeZone
    {
        return $field->type === 'date' || $field->type === 'time'
            ? $this->arcano->orm()->getSource($metadata->role)->getDatabase()->getDriver()->getTimezone()
            : new \DateTimeZone(date_default_timezone_get());
    }

    /** A date or time as the list shows it, or as the value the form edits. */
    private function dateText(AdminField $field, \DateTimeInterface $value, EntityMetadata $metadata, bool $input): string
    {
        $value = \DateTimeImmutable::createFromInterface($value)->setTimezone($this->zone($field, $metadata));
        $format = match ($field->type) {
            'date' => 'Y-m-d',
            'time' => 'H:i',
            default => $input ? 'Y-m-d\TH:i' : 'Y-m-d H:i',
        };
        // The edited value keeps the seconds when there are any, so saving does not drop them.
        if ($input && $field->type !== 'date' && $value->format('s') !== '00') {
            $format .= ':s';
        }
        return $value->format($format);
    }

    /**
     * A day or a time of day sent by the client, as the entity stores it; null when the text is
     * not one. A day is midnight of the connection zone. A time of day stays text, unless the
     * property holds dates (Arcano reads `time` columns as DateTimeImmutable): then it is that
     * time in the connection zone, on the day the property already has (1970-01-01 for a new
     * value), so an untouched record writes back the same value.
     */
    private function dayOrTime(AdminField $field, string $text, object $entity, EntityMetadata $metadata): \DateTimeImmutable|string|null
    {
        $zone = $this->zone($field, $metadata);
        if ($field->type === 'date') {
            return self::date('Y-m-d', $text, $zone);
        }
        if (preg_match('/^\d{2}:\d{2}(:\d{2})?$/', $text) !== 1) {
            return null;
        }
        if (!self::holdsDates($entity, $field->name)) {
            return $text;
        }
        $time = self::date(strlen($text) === 8 ? 'H:i:s' : 'H:i', $text, $zone);
        $current = self::read($entity, $field->name);
        return $time !== null && $current instanceof \DateTimeInterface
            ? \DateTimeImmutable::createFromInterface($current)->setTimezone($zone)
                ->setTime((int) $time->format('G'), (int) $time->format('i'), (int) $time->format('s'))
            : $time;
    }

    /** @param array<string, list<string>> $errors */
    private function reject(array &$errors, AdminField $field): null
    {
        $errors[$field->name][] = $this->panel->text('invalid', ['field' => $field->label]);
        return null;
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
        return $this->findById($request, $resource, (string) $request->route('id'))
            ?? throw new HttpException(404, ProblemCode::NotFound, 'Record not found.');
    }

    /** A record within the resource's query(), with the record each belongsTo field points to. */
    private function findById(Request $request, AdminResource $resource, string $id): ?object
    {
        if ($id === '' || strlen($id) > self::MAX_ID) {
            return null;
        }
        $metadata = $this->metadata($resource);
        $select = $resource->query($this->arcano->select($resource->entity()), $request)->where($metadata->primaryKey, $id);
        foreach ($metadata->fields as $name => $field) {
            if ($field->type === 'belongsTo') {
                $select->load($name);
            }
        }
        return $select->fetchOne();
    }

    /** @return array<string, AdminField> */
    private function fields(string $slug, AdminResource $resource): array
    {
        if (!isset($this->fields[$slug])) {
            $metadata = $this->metadata($resource);
            // Every resource of the entity starts from the same defaults, kept for the worker's
            // life: each one changes its own copies, so showing a field again or lifting
            // `readonly` in one resource never reaches another.
            $defaults = array_map(static fn (AdminField $field): AdminField => clone $field, $metadata->fields);
            $fields = [];
            foreach ($resource->fields($defaults) as $field) {
                // Credentials stay out of the list, search, filters, sorting, form and JSON, and
                // are never written, whatever the resource changed, now or later: they are not
                // panel fields at all.
                if ($metadata->secret($field->name)) {
                    continue;
                }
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

    /**
     * Whether the entity's property can take the value without a TypeError (a property it does
     * not declare, or one without a type, takes anything).
     */
    private static function holds(object $entity, string $property, mixed $value): bool
    {
        if (!property_exists($entity, $property)) {
            return true;
        }
        $type = (new \ReflectionProperty($entity, $property))->getType();
        if ($type === null) {
            return true;
        }
        if ($value === null) {
            return $type->allowsNull();
        }
        foreach ($type instanceof \ReflectionUnionType ? $type->getTypes() : [$type] as $member) {
            if (!$member instanceof \ReflectionNamedType) {
                return true; // an intersection type: PHP decides
            }
            $fits = match ($member->getName()) {
                'mixed' => true,
                'array', 'iterable' => is_array($value),
                'string' => is_string($value),
                'int' => is_int($value),
                'float' => is_float($value) || is_int($value),
                'bool' => is_bool($value),
                'true' => $value === true,
                'false' => $value === false,
                default => false, // a class: decoded JSON is never an object
            };
            if ($fits) {
                return true;
            }
        }
        return false;
    }

    private static function date(string $format, string $value, \DateTimeZone $zone): ?\DateTimeImmutable
    {
        $date = \DateTimeImmutable::createFromFormat('!' . $format, $value, $zone);
        return $date !== false && $date->format($format) === $value ? $date : null;
    }

    /** Whether the property is typed to hold dates and not text, like a `time` column read by Arcano. */
    private static function holdsDates(object $entity, string $property): bool
    {
        if (!property_exists($entity, $property)) {
            return false;
        }
        $type = (new \ReflectionProperty($entity, $property))->getType();
        $names = array_map(
            static fn (\ReflectionType $type): string => $type instanceof \ReflectionNamedType ? $type->getName() : '',
            $type instanceof \ReflectionUnionType ? $type->getTypes() : ($type === null ? [] : [$type]),
        );
        return !in_array('string', $names, true)
            && array_any($names, static fn (string $name): bool => is_a(\DateTimeImmutable::class, $name, true));
    }

    private static function scalar(mixed $value): string
    {
        return is_scalar($value) || $value instanceof \Stringable ? (string) $value : '';
    }
}
