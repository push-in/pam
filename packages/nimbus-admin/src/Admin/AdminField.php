<?php

declare(strict_types=1);

namespace Nimbus\Admin;

use Nimbus\Validation\ValidationRule;

/**
 * One property of an admin resource: how it is listed, filtered, edited and validated.
 * The panel builds the defaults from the entity's Arcano columns; resources adjust them
 * fluently (`$fields['price']->label('Price')->rules(new Min(0))`) or add their own.
 *
 * Types: `id`, `text`, `email`, `url`, `password`, `textarea`, `number`, `decimal`,
 * `boolean`, `date`, `datetime`, `time`, `select`, `json`, `belongsTo`, `hasMany`, `file`
 * and `image`.
 */
final class AdminField
{
    public const array TYPES = [
        'id', 'text', 'email', 'url', 'password', 'textarea', 'number', 'decimal', 'boolean',
        'date', 'datetime', 'time', 'select', 'json', 'belongsTo', 'hasMany', 'file', 'image',
    ];

    /** What an `image` field accepts unless `accept()` says otherwise: no SVG, which can carry scripts. */
    public const array IMAGE_TYPES = ['image/png', 'image/jpeg', 'image/webp', 'image/gif'];

    /** The default `maxBytes()` of a `file` or `image` field: 10 MiB. */
    public const int MAX_BYTES = 10 * 1024 * 1024;

    public string $label;

    public bool $required = false;

    public bool $nullable = false;

    public ?int $maxLength = null;

    /** @var list<ValidationRule> */
    public array $rules = [];

    /** @var array<int|string, string> Value => label, for `select` fields. */
    public array $options = [];

    /** @var class-string<\BackedEnum>|null Backed enum the select maps to. */
    public ?string $enum = null;

    /** @var class-string|null Entity of a `belongsTo` or `hasMany` field. */
    public ?string $target = null;

    /** Disk of a `file` or `image` field, by its `Nimbus\Storage` name; null is the default disk. */
    public ?string $disk = null;

    /** @var list<string> Media types a `file` or `image` field takes, read from the content; empty takes any. */
    public array $accept = [];

    public int $maxBytes = self::MAX_BYTES;

    /** Directory of the disk a `file` or `image` field writes to (`''` is the disk's root). */
    public string $directory = '';

    public string $help = '';

    public bool $readonly = false;

    public bool $onList;

    public bool $onForm;

    public bool $sortable;

    public bool $searchable;

    public bool $filterable;

    /** Whether the resource called filterable() itself (a field off the list filters only then). */
    private bool $filterChosen = false;

    /** @var (\Closure(mixed, object): string)|null */
    public ?\Closure $format = null;

    public function __construct(public readonly string $name, public readonly string $type = 'text')
    {
        if ($name === '' || !in_array($type, self::TYPES, true)) {
            throw new \InvalidArgumentException("Invalid admin field {$name} of type {$type}.");
        }
        $this->label = self::headline($name);
        $this->onList = !in_array($type, ['textarea', 'json', 'password'], true);
        $this->onForm = $type !== 'id';
        $this->sortable = !in_array($type, ['textarea', 'json', 'password', 'belongsTo', 'file', 'image'], true);
        $this->searchable = in_array($type, ['text', 'email', 'url'], true);
        $this->filterable = in_array($type, ['boolean', 'select', 'belongsTo'], true);
        if ($type === 'id') {
            $this->readonly = true;
        }
        if ($type === 'image') {
            $this->accept = self::IMAGE_TYPES;
        }
        if ($type === 'hasMany') {
            // The children are listed on the record's detail, never in the list, the form or the JSON of a row.
            $this->onList = false;
            $this->onForm = false;
            $this->sortable = false;
            $this->readonly = true;
        }
    }

    public static function text(string $name): self
    {
        return new self($name, 'text');
    }

    public static function textarea(string $name): self
    {
        return new self($name, 'textarea');
    }

    public static function email(string $name): self
    {
        return new self($name, 'email');
    }

    public static function number(string $name): self
    {
        return new self($name, 'number');
    }

    public static function decimal(string $name): self
    {
        return new self($name, 'decimal');
    }

    public static function boolean(string $name): self
    {
        return new self($name, 'boolean');
    }

    public static function date(string $name): self
    {
        return new self($name, 'date');
    }

    public static function datetime(string $name): self
    {
        return new self($name, 'datetime');
    }

    /** @param array<int|string, string>|string $options Value => label, or a backed enum class. */
    public static function select(string $name, array|string $options): self
    {
        return (new self($name, 'select'))->options($options);
    }

    /** @param class-string $target The related entity; its options come from its admin resource title. */
    public static function belongsTo(string $name, string $target): self
    {
        $field = new self($name, 'belongsTo');
        $field->target = $target;
        return $field;
    }

    /**
     * The records of a has-many relation, shown on the parent's detail: a paginated table with
     * the list columns of the child entity's admin resource, a link to edit each child and a
     * button that opens the child's form with the parent already chosen. The child resource
     * needs a `belongsTo` field back to this entity (the defaults have one) that stays filterable.
     *
     * @param class-string $target The child entity, registered in the panel.
     */
    public static function hasMany(string $name, string $target): self
    {
        $field = new self($name, 'hasMany');
        $field->target = $target;
        return $field;
    }

    /**
     * An uploaded file, kept on a `Nimbus\Storage` disk; the column holds its path on the disk.
     * The server names the file (random, with the extension of the type read from the content)
     * and never uses the client's name or `Content-Type`. Replacing or clearing the file deletes
     * the old one once the record is saved. The list and the record link to it through a
     * temporary URL of the disk (its public URL when the disk has no temporary URLs).
     *
     * @param ?string $disk The disk's name; null is the default disk.
     */
    public static function file(string $name, ?string $disk = null): self
    {
        $field = new self($name, 'file');
        $field->disk = $disk;
        return $field;
    }

    /**
     * A `file` field for pictures, shown as a thumbnail; it takes PNG, JPEG, WebP and GIF
     * (`IMAGE_TYPES`) unless `accept()` says otherwise.
     *
     * @param ?string $disk The disk's name; null is the default disk.
     */
    public static function image(string $name, ?string $disk = null): self
    {
        $field = new self($name, 'image');
        $field->disk = $disk;
        return $field;
    }

    /**
     * Media types a `file` or `image` field takes (`application/pdf`, `image/png`), compared
     * with the type read from the file's content, never with what the client claims.
     *
     * @param list<string> $mediaTypes
     */
    public function accept(array $mediaTypes): self
    {
        $accept = [];
        foreach ($mediaTypes as $type) {
            $type = strtolower(trim($type));
            if (preg_match('#^[a-z0-9][a-z0-9!\#$&^_.+-]*/[a-z0-9][a-z0-9!\#$&^_.+-]*$#', $type) !== 1) {
                throw new \InvalidArgumentException("Invalid media type {$type} for the admin field {$this->name}.");
            }
            $accept[] = $type;
        }
        $this->accept = array_values(array_unique($accept));
        return $this;
    }

    /** Largest file a `file` or `image` field takes, in bytes (10 MiB by default). */
    public function maxBytes(int $bytes): self
    {
        if ($bytes < 1) {
            throw new \InvalidArgumentException("The admin field {$this->name} needs a positive size limit.");
        }
        $this->maxBytes = $bytes;
        return $this;
    }

    /** Directory of the disk the files of a `file` or `image` field go to (`products/photos`). */
    public function directory(string $directory): self
    {
        $directory = trim(str_replace('\\', '/', $directory), '/');
        if ($directory !== '' && array_any(explode('/', $directory), static fn (string $part): bool => $part === '' || $part === '.' || $part === '..')) {
            throw new \InvalidArgumentException("Invalid directory {$directory} for the admin field {$this->name}.");
        }
        $this->directory = $directory;
        return $this;
    }

    public function label(string $label): self
    {
        $this->label = $label;
        return $this;
    }

    public function required(bool $required = true): self
    {
        $this->required = $required;
        if ($required) {
            $this->nullable = false;
        }
        return $this;
    }

    public function nullable(bool $nullable = true): self
    {
        $this->nullable = $nullable;
        if ($nullable) {
            $this->required = false;
        }
        return $this;
    }

    public function maxLength(?int $length): self
    {
        $this->maxLength = $length;
        return $this;
    }

    /** Extra rules, checked after the value is cast (`new Min(0)`, `new Email()`...). */
    public function rules(ValidationRule ...$rules): self
    {
        $this->rules = [...$this->rules, ...array_values($rules)];
        return $this;
    }

    /** @param array<int|string, string>|string $options Value => label, or a backed enum class. */
    public function options(array|string $options): self
    {
        if (is_string($options)) {
            if (!is_a($options, \BackedEnum::class, true)) {
                throw new \InvalidArgumentException("{$options} is not a backed enum.");
            }
            $this->enum = $options;
            $labels = [];
            foreach ($options::cases() as $case) {
                $labels[$case->value] = self::headline($case->name);
            }
            $options = $labels;
        }
        $this->options = $options;
        return $this;
    }

    public function help(string $help): self
    {
        $this->help = $help;
        return $this;
    }

    /** Shown on the form but never written. */
    public function readonly(bool $readonly = true): self
    {
        $this->readonly = $readonly;
        return $this;
    }

    public function onList(bool $show = true): self
    {
        $this->onList = $show;
        return $this;
    }

    public function onForm(bool $show = true): self
    {
        $this->onForm = $show;
        return $this;
    }

    public function hidden(): self
    {
        $this->onList = false;
        $this->onForm = false;
        $this->searchable = false;
        $this->filterable = false;
        $this->filterChosen = false;
        return $this;
    }

    public function sortable(bool $sortable = true): self
    {
        $this->sortable = $sortable;
        return $this;
    }

    public function searchable(bool $searchable = true): self
    {
        $this->searchable = $searchable;
        return $this;
    }

    public function filterable(bool $filterable = true): self
    {
        $this->filterable = $filterable;
        $this->filterChosen = $filterable;
        return $this;
    }

    /** Whether filterable() was called on the field, rather than filterable being its type's default. */
    public function filterChosen(): bool
    {
        return $this->filterChosen;
    }

    /** @param \Closure(mixed, object): string $format Text shown in the list for the value. */
    public function format(\Closure $format): self
    {
        $this->format = $format;
        return $this;
    }

    /** `created_at` => `Created at`, `authorId` => `Author id`. */
    public static function headline(string $name): string
    {
        $words = strtolower(trim((string) preg_replace(['/([a-z0-9])([A-Z])/', '/[_\-\s]+/'], ['$1 $2', ' '], $name)));
        return ucfirst($words);
    }
}
