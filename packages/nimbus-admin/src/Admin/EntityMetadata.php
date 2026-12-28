<?php

declare(strict_types=1);

namespace Nimbus\Admin;

use Arcano\Annotated\Annotation\Column;
use Arcano\ORM\Relation;
use Arcano\ORM\SchemaInterface;
use Nimbus\Database\EntityFields;
use Nimbus\Validation\ValidationRule;

/**
 * @internal What the admin knows about an entity: its role, primary key and the default
 * fields read from the compiled Arcano schema and the `#[Column]` attributes.
 *
 * A field whose property or column name is a credential (`EntityFields::SECRETS`, in any
 * spelling: `apiToken`, `api_token`) is a hidden `password` field, whatever its column type.
 * Any other field with a secret name (`EntityFields::isSecretName()`, the rule of nimbus-audit
 * too: `accessToken`, `client_secret`, `smtpPassword`) is hidden too, unless it holds a number,
 * a boolean, a date or a time; a number named as a code (`otpCode`, `pin`,
 * `EntityFields::isSecretCodeName()`) is hidden as well. It keeps the widget of its column (a `text` column a textarea, a
 * `json` one the JSON editor, an `enum` a select), so a resource's `fields()` that shows it
 * again round-trips its value; only a plain string column is a `password` input.
 */
final readonly class EntityMetadata
{
    /**
     * @param class-string $class
     * @param non-empty-string $primaryKey
     * @param array<string, AdminField> $fields
     * @param array<string, string> $innerKeys Relation name => inner key field of belongs-to relations.
     * @param array<string, string> $columns Property => column name, from the schema.
     * @param array<string, array{target: class-string, outerKey: string}> $hasMany Relation name =>
     *        child entity and the child's field that holds this entity's key, of has-many relations.
     */
    public function __construct(
        public string $role,
        public string $class,
        public string $primaryKey,
        public array $fields,
        public array $innerKeys,
        public array $columns = [],
        public array $hasMany = [],
    ) {
    }

    /** Whether a field holds a credential, by its property or its column name. */
    public function secret(string $field): bool
    {
        return EntityFields::isSecretField($field, $this->columns);
    }

    /**
     * What a blank value of a property that is neither nullable nor required stands for: the
     * property's own default (what a new entity holds), else the scalar default of its
     * `#[Column]`, as written in the attribute. Null when it has neither.
     *
     * @return array{mixed, ?string}|null The property's default as a value, or the column's as text
     *         (second item), to be read like typed input.
     */
    public function defaultOf(string $property): ?array
    {
        if (!property_exists($this->class, $property)) {
            return null;
        }
        $reflection = new \ReflectionProperty($this->class, $property);
        if ($reflection->hasType() && $reflection->hasDefaultValue() && $reflection->getDefaultValue() !== null) {
            return [$reflection->getDefaultValue(), null];
        }
        $column = ($reflection->getAttributes(Column::class)[0] ?? null)?->newInstance();
        $default = $column?->hasDefault() === true ? $column->getDefault() : null;
        if ($default === true || $default === false) {
            $default = (int) $default;
        }
        return is_scalar($default) && trim((string) $default) !== '' ? [null, (string) $default] : null;
    }

    /** @param class-string $class */
    public static function of(SchemaInterface $schema, string $class): self
    {
        $role = $schema->resolveAlias($class) ?? $class;
        if (!$schema->defines($role)) {
            throw new \InvalidArgumentException("{$class} is not an Arcano entity of the application schema.");
        }
        $primary = $schema->define($role, SchemaInterface::PRIMARY_KEY);
        $first = is_array($primary) ? reset($primary) : $primary;
        $primary = is_string($first) && $first !== '' ? $first : 'id';
        $columns = EntityFields::columns($schema, $role);
        $typecast = $schema->define($role, SchemaInterface::TYPECAST);
        $typecast = is_array($typecast) ? $typecast : [];
        $reflection = new \ReflectionClass($class);

        $innerKeys = [];
        $relations = [];
        $hasMany = [];
        foreach ($schema->getRelations($role) as $name) {
            if (!is_string($name)) {
                continue;
            }
            $relation = $schema->defineRelation($role, $name);
            $type = $relation[Relation::TYPE] ?? null;
            if ($type !== Relation::BELONGS_TO && $type !== Relation::HAS_MANY) {
                continue;
            }
            $targetRole = $relation[Relation::TARGET] ?? null;
            $target = is_string($targetRole) ? $schema->define($targetRole, SchemaInterface::ENTITY) : null;
            $options = is_array($relation[Relation::SCHEMA] ?? null) ? $relation[Relation::SCHEMA] : [];
            if ($type === Relation::HAS_MANY) {
                $outer = $options[Relation::OUTER_KEY] ?? null;
                $outer = is_array($outer) ? reset($outer) : $outer;
                if (is_string($target) && class_exists($target) && is_string($outer)) {
                    $hasMany[$name] = ['target' => $target, 'outerKey' => $outer];
                }
                continue;
            }
            $inner = $options[Relation::INNER_KEY] ?? null;
            $inner = is_array($inner) ? reset($inner) : $inner;
            if (!is_string($target) || !class_exists($target) || !is_string($inner)) {
                continue;
            }
            $innerKeys[$name] = $inner;
            $field = AdminField::belongsTo($name, $target);
            $field->nullable((bool) ($options[Relation::NULLABLE] ?? false));
            $field->required(!$field->nullable);
            $relations[$name] = $field;
        }

        $fields = [];
        foreach ($columns as $property => $column) {
            if (in_array($property, $innerKeys, true) || !$reflection->hasProperty($property)) {
                continue;
            }
            $fields[$property] = self::field(
                $reflection->getProperty($property),
                $column,
                $property === $primary,
                is_string($typecast[$property] ?? null) ? $typecast[$property] : null,
            );
        }
        // Relations follow the scalar columns, in declaration order.
        return new self($role, $class, $primary, $fields + $relations, $innerKeys, $columns, $hasMany);
    }

    private static function field(\ReflectionProperty $property, string $column, bool $primary, ?string $typecast): AdminField
    {
        $name = $property->getName();
        $attribute = $property->getAttributes(Column::class)[0] ?? null;
        $definition = $attribute?->newInstance();
        $type = strtolower($definition?->getType() ?? ($typecast ?? 'string'));
        $base = (string) preg_replace('/\(.*$/', '', $type);
        $arguments = preg_match('/\((.*)\)/', $type, $match) === 1
            ? array_map(static fn (string $part): string => trim($part, " '\""), explode(',', $match[1]))
            : [];
        $phpType = $property->getType();
        $phpClass = $phpType instanceof \ReflectionNamedType && !$phpType->isBuiltin() ? $phpType->getName() : null;

        $integers = ['integer', 'int', 'tinyinteger', 'smallinteger', 'biginteger', 'bigint'];
        $decimals = ['float', 'double', 'decimal', 'real'];
        $booleans = ['boolean', 'bool'];
        $datetimes = ['datetime', 'timestamp', 'datetimetz', 'timestamptz'];
        // Other fields with a secret name (EntityFields::isSecretName(), the rule of the audit
        // log too: accessToken, client_secret, smtp_password, a text or json password_history)
        // are hidden by default whatever their column type; only a number, boolean, date or
        // time (passwordChangedAt, tokenExpiresAt) cannot hold one and stays shown. A plain
        // string column is a `password` input; the others keep their column's widget: shown
        // again by a resource, a `password` input would come back empty and the save would
        // write NULL over the value.
        // A number named as a code (otpCode, pin, verification_code) is the code itself: hidden
        // too, with its number widget.
        $passwordLike = (!in_array($base, [...$integers, ...$decimals, ...$booleans, 'date', ...$datetimes, 'time'], true)
            && (EntityFields::isSecretName($name) || EntityFields::isSecretName($column)))
            || (in_array($base, [...$integers, ...$decimals], true)
                && (self::isSecretCodeName($name) || self::isSecretCodeName($column)));
        $field = match (true) {
            // A credential is never shown or edited, whatever the column type (text, json...).
            EntityFields::isSecret($name) || EntityFields::isSecret($column) => new AdminField($name, 'password'),
            $primary || in_array($base, ['primary', 'bigprimary', 'smallprimary'], true) => new AdminField($name, 'id'),
            $phpClass !== null && is_a($phpClass, \BackedEnum::class, true) => AdminField::select($name, $phpClass),
            $base === 'enum' => AdminField::select($name, array_combine($arguments, array_map(AdminField::headline(...), $arguments))),
            in_array($base, ['text', 'tinytext', 'mediumtext', 'longtext'], true) => new AdminField($name, 'textarea'),
            in_array($base, ['json', 'jsonb'], true) => new AdminField($name, 'json'),
            in_array($base, $integers, true) => new AdminField($name, 'number'),
            in_array($base, $decimals, true) => new AdminField($name, 'decimal'),
            in_array($base, $booleans, true) => new AdminField($name, 'boolean'),
            $base === 'date' => new AdminField($name, 'date'),
            in_array($base, $datetimes, true) => new AdminField($name, 'datetime'),
            $base === 'time' => new AdminField($name, 'time'),
            $name === 'email' || str_ends_with($name, '_email') => new AdminField($name, 'email'),
            $name === 'url' || str_ends_with($name, '_url') => new AdminField($name, 'url'),
            $passwordLike => new AdminField($name, 'password'),
            default => new AdminField($name, 'text'),
        };
        if ($field->type === 'password' || $passwordLike) {
            $field->hidden();
        }
        if (in_array($field->type, ['text', 'email', 'url'], true)) {
            $size = in_array($base, ['string', 'char'], true) ? (int) ($arguments[0] ?? 255) : null;
            $field->maxLength($size !== null && $size > 0 ? $size : null);
        }
        $nullable = $definition?->isNullable() ?? ($phpType === null || $phpType->allowsNull());
        $hasDefault = ($definition?->hasDefault() ?? false) || $field->type === 'boolean';
        $field->nullable = $nullable;
        $field->required = !$nullable && !$hasDefault && $field->type !== 'id';
        foreach ($property->getAttributes() as $rule) {
            if (is_a($rule->getName(), ValidationRule::class, true)) {
                $instance = $rule->newInstance();
                if ($instance instanceof ValidationRule) {
                    $field->rules($instance);
                }
            }
        }
        return $field;
    }

    /**
     * EntityFields::isSecretCodeName(), new in the pushinbr/nimbus release after 0.8.21. With an
     * older core no number counts as a code (the field keeps its widget), as before; the release
     * that ships the method raises this package's floor and calls it directly.
     */
    private static function isSecretCodeName(string $name): bool
    {
        // @phpstan-ignore function.alreadyNarrowedType (true with the monorepo core, false with 0.8.21)
        return method_exists(EntityFields::class, 'isSecretCodeName') && EntityFields::isSecretCodeName($name);
    }
}
