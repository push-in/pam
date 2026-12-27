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
 * `boolean`, `date`, `datetime`, `time`, `select`, `json`, `belongsTo`, `hasMany` and `file`.
 */
final class AdminField
{
    public const array TYPES = [
        'id', 'text', 'email', 'url', 'password', 'textarea', 'number', 'decimal', 'boolean',
        'date', 'datetime', 'time', 'select', 'json', 'belongsTo', 'hasMany', 'file',
    ];

    /** What `image()` accepts: raster formats a browser shows; never SVG, which can carry script. */
    public const array IMAGE_TYPES = ['image/png', 'image/jpeg', 'image/gif', 'image/webp', 'image/avif'];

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

    public string $help = '';

    /** Disk of a `file` field; null is the application's default disk. */
    public ?string $disk = null;

    /** A `file` field that holds an image: a thumbnail in the list. */
    public bool $image = false;

    /** @var list<string> Media types a `file` field accepts, read from the content; empty accepts any. */
    public array $accept = [];

    /** Largest upload of a `file` field, in bytes. */
    public int $maxSize = 10 * 1024 * 1024;

    /** Whether deleting the record leaves its file on the disk. */
    public bool $keepOnDelete = false;

    public bool $readonly = false;

    public bool $onList;

    public bool $onForm;

    public bool $sortable;

    public bool $searchable;

    public bool $filterable;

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
        $this->sortable = !in_array($type, ['textarea', 'json', 'password', 'belongsTo', 'file'], true);
        $this->searchable = in_array($type, ['text', 'email', 'url'], true);
        $this->filterable = in_array($type, ['boolean', 'select', 'belongsTo'], true);
        if ($type === 'id') {
            $this->readonly = true;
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
     * A file stored on a disk, with its path in the column. The form sends it as
     * multipart/form-data; the panel checks its type by the content and its size, stores it
     * under a generated name in `{resource}/{field}/` and deletes the file it replaces, and the
     * record's file when the record is deleted (`keepOnDelete()` keeps it). The list and the
     * record link to it by the disk's public URL, or by a temporary signed URL on a disk
     * without one.
     *
     * @param string|null $disk A disk of the application's StorageManager; null is the default disk.
     */
    public static function file(string $name, ?string $disk = null): self
    {
        $field = new self($name, 'file');
        $field->disk = $disk;
        return $field;
    }

    /** Only images (PNG, JPEG, GIF, WebP, AVIF), shown as thumbnails in the list. */
    public function image(bool $image = true): self
    {
        $this->image = $image;
        $this->accept = $image ? self::IMAGE_TYPES : [];
        return $this;
    }

    /** Media types the file may have, read from its content (`application/pdf`, `image/png`). */
    public function accept(string ...$types): self
    {
        $this->accept = array_values(array_unique(array_map(strtolower(...), $types)));
        return $this;
    }

    public function maxSize(int $bytes): self
    {
        if ($bytes < 1) {
            throw new \InvalidArgumentException('The largest file size must be positive.');
        }
        $this->maxSize = $bytes;
        return $this;
    }

    public function keepOnDelete(bool $keep = true): self
    {
        $this->keepOnDelete = $keep;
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
        return $this;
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
