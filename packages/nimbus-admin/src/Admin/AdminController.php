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
use Nimbus\Session\Session;
use Nimbus\Validation\Input;
use Nimbus\Validation\ValidationException;
use Pam\Http\Request;
use Pam\Http\Response;

/**
 * @internal The admin routes. Field definitions and entity metadata are built once per
 * resource and worker.
 */
final class AdminController
{
    private const string FLASH = '_admin.status';

    private const int MAX_BULK = 1000;

    private const int MAX_OPTIONS = 500;

    /** @var array<string, string> */
    private static array $assets = [];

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

    public static function asset(string $file): string
    {
        return self::$assets[$file] ??= (string) file_get_contents(dirname(__DIR__, 2) . '/resources/admin/' . basename($file));
    }

    /** Cache-busting version of the assets. */
    public static function assetVersion(): string
    {
        return substr(hash('xxh3', self::asset('admin.css') . self::asset('admin.js')), 0, 10);
    }

    public function dashboard(Request $request, Response $response): Response
    {
        $cards = [];
        foreach ($this->panel->resources() as $slug => $resource) {
            if (!$this->allowed('viewAny', $resource->entity())) {
                continue;
            }
            $cards[] = [
                'label' => $resource->label(),
                'url' => $this->panel->url($slug),
                'count' => $resource->query($this->arcano->select($resource->entity()), $request)->count(),
            ];
        }
        return $this->page($response, 'dashboard', ['cards' => $cards, 'current' => null]);
    }

    public function index(Request $request, Response $response): Response
    {
        [$slug, $resource] = $this->resource($request);
        $this->authorize('viewAny', $resource->entity());
        $metadata = $this->metadata($resource);
        $fields = $this->fields($slug, $resource);
        $listed = array_filter($fields, static fn (AdminField $field): bool => $field->onList);
        $query = $request->query();

        $select = $resource->query($this->arcano->select($resource->entity()), $request);
        foreach ($listed as $field) {
            if ($field->type === 'belongsTo') {
                $select->load($field->name);
            }
        }
        $search = is_string($query['q'] ?? null) ? trim(mb_substr($query['q'], 0, 200)) : '';
        $searchable = array_keys(array_filter($fields, static fn (AdminField $field): bool => $field->searchable));
        if ($search !== '' && $searchable !== []) {
            $operator = $this->arcano->database()->getType() === 'Postgres' ? 'ILIKE' : 'LIKE';
            $pattern = '%' . addcslashes($search, '%_') . '%';
            $select->where(['@or' => array_map(static fn (string $name): array => [$name => [$operator => $pattern]], $searchable)]);
        }

        $filters = [];
        $active = is_array($query['f'] ?? null) ? $query['f'] : [];
        foreach ($fields as $name => $field) {
            if (!$field->filterable) {
                continue;
            }
            $options = match ($field->type) {
                'boolean' => ['1' => $this->panel->text('yes'), '0' => $this->panel->text('no')],
                'belongsTo' => $this->relationOptions($field, $request),
                default => $field->options,
            };
            $value = $active[$name] ?? null;
            $value = is_string($value) && array_key_exists($value, $options) ? $value : '';
            if ($value !== '') {
                match ($field->type) {
                    'boolean' => $select->where($name, $value === '1'),
                    'belongsTo' => $select->where($metadata->innerKeys[$name] ?? $name . '_id', $value),
                    default => $select->where($name, $value),
                };
            }
            $filters[] = ['name' => $name, 'label' => $field->label, 'options' => $options, 'value' => $value];
        }

        [$sort, $direction] = $resource->defaultSort() ?? [$metadata->primaryKey, 'desc'];
        $requested = is_string($query['sort'] ?? null) ? $query['sort'] : null;
        if ($requested !== null && isset($listed[$requested]) && $listed[$requested]->sortable) {
            $sort = $requested;
            $direction = ($query['dir'] ?? 'asc') === 'desc' ? 'desc' : 'asc';
        }
        $select->orderBy($sort !== '' ? $sort : $metadata->primaryKey, strtoupper($direction));

        $page = Paginator::paginate($select, $request, max(1, min(Paginator::MAX_PER_PAGE, $resource->perPage())));
        $rows = [];
        $canDelete = false;
        foreach ($page->items as $entity) {
            $id = $this->identifier($entity, $metadata);
            $deletable = $this->allowed('delete', $entity);
            $canDelete = $canDelete || $deletable;
            $rows[] = [
                'id' => $id,
                'title' => $resource->title($entity),
                'cells' => array_map(fn (AdminField $field): string => $this->display($field, $entity, $metadata), $listed),
                'edit' => $this->allowed('update', $entity) ? $this->panel->url("{$slug}/" . rawurlencode($id) . '/edit') : null,
                'delete' => $deletable ? $this->panel->url("{$slug}/" . rawurlencode($id)) : null,
            ];
        }
        $columns = [];
        foreach ($listed as $name => $field) {
            $sorted = $sort === $name ? $direction : null;
            $columns[] = [
                'label' => $field->label,
                'type' => $field->type,
                'sorted' => $sorted,
                'url' => $field->sortable ? $this->link($request, ['sort' => $name, 'dir' => $sorted === 'asc' ? 'desc' : 'asc', 'page' => null]) : null,
            ];
        }
        $actions = [];
        foreach ($resource->actions() as $name => $action) {
            $actions[$name] = $action->label;
        }
        if ($canDelete) {
            $actions['delete'] = $this->panel->text('delete');
        }

        return $this->page($response, 'index', [
            'current' => $slug,
            'resource' => $resource,
            'columns' => $columns,
            'rows' => $rows,
            'meta' => $page->meta,
            'links' => $page->links,
            'search' => $search,
            'back' => ($back = http_build_query($query)) !== '' ? '?' . $back : '',
            'searchable' => $searchable !== [],
            'filters' => $filters,
            'actions' => $actions,
            'indexUrl' => $this->panel->url($slug),
            'bulkUrl' => $this->panel->url("{$slug}/bulk"),
            'createUrl' => $this->allowed('create', $resource->entity()) ? $this->panel->url("{$slug}/create") : null,
        ]);
    }

    public function create(Request $request, Response $response): Response
    {
        [$slug, $resource] = $this->resource($request);
        $this->authorize('create', $resource->entity());
        return $this->form($request, $response, $slug, $resource, null);
    }

    public function store(Request $request, Response $response): Response
    {
        [$slug, $resource] = $this->resource($request);
        $this->authorize('create', $resource->entity());
        $entity = $this->newEntity($resource->entity());
        $invalid = $this->save($request, $response, $slug, $resource, $entity, true);
        if ($invalid !== null) {
            return $invalid;
        }
        $this->flash($this->panel->text('created', ['title' => $resource->title($entity)]));
        return $this->redirect($response, $this->panel->url($slug));
    }

    public function edit(Request $request, Response $response): Response
    {
        [$slug, $resource] = $this->resource($request);
        $entity = $this->find($request, $resource);
        $this->authorize('update', $entity);
        return $this->form($request, $response, $slug, $resource, $entity);
    }

    public function update(Request $request, Response $response): Response
    {
        [$slug, $resource] = $this->resource($request);
        $entity = $this->find($request, $resource);
        $this->authorize('update', $entity);
        $invalid = $this->save($request, $response, $slug, $resource, $entity, false);
        if ($invalid !== null) {
            return $invalid;
        }
        $this->flash($this->panel->text('updated', ['title' => $resource->title($entity)]));
        return $this->redirect($response, $this->panel->url($slug));
    }

    public function destroy(Request $request, Response $response): Response
    {
        [$slug, $resource] = $this->resource($request);
        $entity = $this->find($request, $resource);
        $this->authorize('delete', $entity);
        $title = $resource->title($entity);
        $this->arcano->entityManager()->delete($entity)->run();
        $this->flash($this->panel->text('deleted', ['title' => $title]));
        return $this->redirect($response, $this->panel->url($slug));
    }

    public function bulk(Request $request, Response $response): Response
    {
        [$slug, $resource] = $this->resource($request);
        $form = FormData::parse($request);
        $name = is_string($form['action'] ?? null) ? $form['action'] : '';
        $actions = $resource->actions();
        if ($name !== 'delete' && !isset($actions[$name])) {
            throw new HttpException(404, ProblemCode::NotFound, 'Unknown admin action.');
        }
        $ids = array_values(array_unique(array_filter(
            is_array($form['ids'] ?? null) ? $form['ids'] : [],
            static fn (mixed $id): bool => is_string($id) && $id !== '' && strlen($id) <= 64,
        )));
        $back = $this->panel->url($slug) . (is_string($form['_back'] ?? null) && str_starts_with($form['_back'], '?') ? $form['_back'] : '');
        if ($ids === []) {
            $this->flash($this->panel->text('nothing_selected'));
            return $this->redirect($response, $back);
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
        $this->flash($message);
        return $this->redirect($response, $back);
    }

    private function form(Request $request, Response $response, string $slug, AdminResource $resource, ?object $entity): Response
    {
        $metadata = $this->metadata($resource);
        $session = $this->session();
        $errors = $session->errors();
        $old = $session->old();
        $old = is_array($old) && $old !== [] ? $old : null;
        $inputs = [];
        foreach ($this->fields($slug, $resource) as $name => $field) {
            if (!$field->onForm || ($entity === null && $field->readonly)) {
                continue;
            }
            $value = $old !== null && !$field->readonly
                ? self::scalar($old[$name] ?? null)
                : ($entity === null ? '' : $this->formValue($field, $entity, $metadata));
            $inputs[] = [
                'field' => $field,
                'id' => 'field-' . $name,
                'value' => $value,
                'options' => $field->type === 'belongsTo' ? $this->relationOptions($field, $request, $entity) : $field->options,
                'error' => $errors->first($name),
            ];
        }
        $id = $entity === null ? null : $this->identifier($entity, $metadata);
        return $this->page($response, 'form', [
            'current' => $slug,
            'resource' => $resource,
            'heading' => $entity === null
                ? $this->panel->text('new', ['resource' => $resource->singularLabel()])
                : $this->panel->text('edit', ['title' => $resource->title($entity)]),
            'inputs' => $inputs,
            'hasErrors' => $errors->any(),
            'action' => $id === null ? $this->panel->url($slug) : $this->panel->url("{$slug}/" . rawurlencode($id)),
            'method' => $id === null ? null : 'PUT',
            'indexUrl' => $this->panel->url($slug),
            'deleteUrl' => $entity !== null && $this->allowed('delete', $entity) ? $this->panel->url("{$slug}/" . rawurlencode((string) $id)) : null,
            'title' => $entity === null ? '' : $resource->title($entity),
        ]);
    }

    /** Writes and persists the form; on invalid input, returns the redirect back to the form. */
    private function save(Request $request, Response $response, string $slug, AdminResource $resource, object $entity, bool $creating): ?Response
    {
        $form = FormData::parse($request);
        $metadata = $this->metadata($resource);
        // fields() leaves credentials out already; the write checks again, so no later change
        // to the field list can make one writable.
        $fields = array_filter(
            $this->fields($slug, $resource),
            static fn (AdminField $field): bool => $field->onForm && !$field->readonly && !$metadata->secret($field->name),
        );
        $errors = [];
        $values = [];
        $input = $resource->input();
        if ($input !== null) {
            try {
                $validated = $input::from(array_intersect_key($form, $fields));
            } catch (ValidationException $invalid) {
                return $this->invalid($response, $slug, $entity, $metadata, $invalid->errors, $form);
            }
            foreach ($fields as $name => $field) {
                if (property_exists($validated, $name)) {
                    $value = (new \ReflectionProperty($validated, $name))->getValue($validated);
                    $values[$name] = match (true) {
                        $field->type === 'belongsTo' => $this->cast($request, $field, $value, $errors, $entity, $metadata),
                        // An Input reads a day at midnight of the application zone and keeps a
                        // time of day as text: store them as the form does.
                        $field->type === 'date' && $value instanceof \DateTimeInterface => $this->dayOrTime($field, $value->format('Y-m-d'), $entity, $metadata),
                        $field->type === 'time' && is_string($value) && self::holdsDates($entity, $name) => $this->dayOrTime($field, $value, $entity, $metadata)
                            ?? $this->reject($errors, $field),
                        default => $value,
                    };
                }
            }
        } else {
            foreach ($fields as $name => $field) {
                $raw = $form[$name] ?? null;
                if ($field->type === 'password' && !$creating && (!is_string($raw) || trim($raw) === '')) {
                    continue; // a password input is rendered empty: left blank, it keeps the value
                }
                $values[$name] = $this->cast($request, $field, $raw, $errors, $entity, $metadata);
            }
        }
        if ($errors !== []) {
            return $this->invalid($response, $slug, $entity, $metadata, $errors, $form);
        }
        foreach ($values as $name => $value) {
            self::write($entity, $name, $value);
        }
        $resource->saving($entity, $creating);
        $this->arcano->entityManager()->persist($entity)->run();
        return null;
    }

    /**
     * @param array<string, list<string>> $errors
     * @param array<array-key, mixed> $form
     */
    private function invalid(Response $response, string $slug, object $entity, EntityMetadata $metadata, array $errors, array $form): Response
    {
        $this->session()->flashErrors($errors)->flashInput($form);
        $id = $this->identifier($entity, $metadata);
        $url = $id === '' ? $this->panel->url("{$slug}/create") : $this->panel->url("{$slug}/" . rawurlencode($id) . '/edit');
        return $this->redirect($response, $url);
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
        if (is_int($raw) || is_float($raw)) {
            $raw = (string) $raw;
        }
        if (!is_string($raw) || trim($raw) === '') {
            if ($field->required || (!$field->nullable && !in_array($field->type, ['text', 'textarea', 'email', 'url', 'password'], true))) {
                return $fail('required');
            }
            return $field->nullable ? null : '';
        }
        if (in_array($field->type, ['text', 'email', 'url', 'textarea', 'password'], true)) {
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
            'datetime' => self::date(strlen($raw) === 19 ? 'Y-m-d\TH:i:s' : 'Y-m-d\TH:i', $raw, $this->zone($field, $metadata))
                ?? $fail('invalid'),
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
        $current = $this->currentRelated($field, $entity);
        if ($current !== null && $field->target !== null && $this->identifier($current, $this->metadataOf($field->target)) === $id) {
            return $current;
        }
        $select = $this->relationSelect($request, $field);
        if ($select === null || $field->target === null) {
            return null;
        }
        return $select->where($this->metadataOf($field->target)->primaryKey, $id)->fetchOne();
    }

    /**
     * The options of a belongsTo field: the target rows the user may list, through the target
     * resource's query() and its viewAny ability, plus the record the edited one points to.
     *
     * @return array<string, string>
     */
    private function relationOptions(AdminField $field, Request $request, ?object $entity = null): array
    {
        if ($field->target === null) {
            return [];
        }
        $target = $this->panel->resourceFor($field->target);
        $metadata = $this->metadataOf($field->target);
        $options = [];
        $select = $this->relationSelect($request, $field);
        if ($select !== null) {
            foreach ($select->orderBy($metadata->primaryKey)->limit(self::MAX_OPTIONS)->fetchAll() as $option) {
                $options[$this->identifier($option, $metadata)] = $target->title($option);
            }
        }
        $current = $entity === null ? null : $this->currentRelated($field, $entity);
        if ($current !== null) {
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

    private function formValue(AdminField $field, object $entity, EntityMetadata $metadata): string
    {
        $value = self::read($entity, $field->name);
        return match (true) {
            $value === null => '',
            $field->type === 'belongsTo' && is_object($value) => $this->identifier($value, $this->metadataOf($field->target ?? $value::class)),
            is_bool($value) => $value ? '1' : '0',
            $value instanceof \DateTimeInterface => $this->dateText($field, $value, $metadata, true),
            $value instanceof \BackedEnum => (string) $value->value,
            is_scalar($value) => (string) $value,
            $value instanceof \Stringable => (string) $value,
            default => (string) json_encode($value, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
        };
    }

    /**
     * The zone a date or time field is shown and read in, the same both ways. A datetime is an
     * instant: the list and the form show it in the zone of the application
     * (`date_default_timezone_get()`), and the form value is read back in that zone. A date and
     * a time of day are calendar values: they stay in the zone of the database connection, the
     * one Arcano reads and writes them in, so the stored day never moves.
     */
    private function zone(AdminField $field, EntityMetadata $metadata): \DateTimeZone
    {
        return $field->type === 'date' || $field->type === 'time'
            ? $this->arcano->orm()->getSource($metadata->role)->getDatabase()->getDriver()->getTimezone()
            : new \DateTimeZone(date_default_timezone_get());
    }

    /** A date or time as the list shows it, or as the value of its form input. */
    private function dateText(AdminField $field, \DateTimeInterface $value, EntityMetadata $metadata, bool $input): string
    {
        $value = \DateTimeImmutable::createFromInterface($value)->setTimezone($this->zone($field, $metadata));
        $format = match ($field->type) {
            'date' => 'Y-m-d',
            'time' => 'H:i',
            default => $input ? 'Y-m-d\TH:i' : 'Y-m-d H:i',
        };
        // The input keeps the seconds when there are any, so saving the form does not drop them.
        if ($input && $field->type !== 'date' && $value->format('s') !== '00') {
            $format .= ':s';
        }
        return $value->format($format);
    }

    /**
     * A day or a time of day typed in the form, as the entity stores it; null when the text is
     * not one. A day is midnight of the connection zone. A time of day stays text, unless the
     * property holds dates (Arcano reads `time` columns as DateTimeImmutable): then it is that
     * time in the connection zone, on the day the property already has (1970-01-01 for a new
     * value), so an untouched form writes back the same value.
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
        $id = (string) $request->route('id');
        $metadata = $this->metadata($resource);
        if ($id === '' || strlen($id) > 64) {
            throw new HttpException(404, ProblemCode::NotFound, 'Record not found.');
        }
        $select = $resource->query($this->arcano->select($resource->entity()), $request)->where($metadata->primaryKey, $id);
        // The form shows and keeps the record each belongsTo field points to.
        foreach ($metadata->fields as $name => $field) {
            if ($field->type === 'belongsTo') {
                $select->load($name);
            }
        }
        $entity = $select->fetchOne();
        return $entity ?? throw new HttpException(404, ProblemCode::NotFound, 'Record not found.');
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
                // Credentials stay out of the list, search, filters, sorting and form, and are
                // never written, whatever the resource changed, now or later: they are not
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
     * Whether the ability is granted; resources without a policy or Gate rule only need `viewAdmin`.
     *
     * @param object|class-string $subject
     */
    private function allowed(string $ability, object|string $subject): bool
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

    /** @param object|class-string $subject */
    private function authorize(string $ability, object|string $subject): void
    {
        if (!$this->allowed($ability, $subject)) {
            throw new HttpException(403, ProblemCode::Forbidden, 'This action is not authorized.');
        }
    }

    /** @param array<string, mixed> $data */
    private function page(Response $response, string $view, array $data): Response
    {
        $navigation = [];
        foreach ($this->panel->resources() as $slug => $resource) {
            if ($this->allowed('viewAny', $resource->entity())) {
                $navigation[] = ['slug' => $slug, 'label' => $resource->label(), 'url' => $this->panel->url($slug)];
            }
        }
        $flash = $this->session()->get(self::FLASH);
        $html = $this->panel->views()->render($view, $data + [
            'admin' => $this->panel,
            't' => $this->panel->text(...),
            'navigation' => $navigation,
            'flash' => is_string($flash) ? $flash : null,
        ]);
        return $response->header('content-type', 'text/html; charset=utf-8')->send($html);
    }

    private function redirect(Response $response, string $location): Response
    {
        return $response->status(303)->header('location', $location)->send(null);
    }

    private function flash(string $message): void
    {
        $this->session()->flash(self::FLASH, $message);
    }

    private function session(): Session
    {
        $session = $this->container->scopedValue(Session::class);
        return $session instanceof Session ? $session : throw new \LogicException('The admin panel requires a session.');
    }

    /** @param array<string, string|null> $replace */
    private function link(Request $request, array $replace): string
    {
        $query = array_filter(array_replace($request->query(), $replace), static fn (mixed $value): bool => $value !== null && $value !== '');
        return $request->path . ($query === [] ? '' : '?' . http_build_query($query));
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
