<?php

declare(strict_types=1);

namespace Nimbus\Validation;

use Nimbus\Validation\Attributes\Field;

/**
 * Builds DTOs from validated arrays.
 *
 * Constructor parameters are filled by name. A class without constructor
 * parameters gets its public, non-static properties filled instead. A
 * parameter or property `$expiresInDays` reads the validated key
 * `expiresInDays`, or `expires_in_days` when that key is absent; on a property
 * (promoted parameters included) `#[Field('key')]` names the key instead.
 * Virtual properties without a `set` hook are computed and left alone. A
 * readonly property is refused, unless an empty constructor initialises it
 * and the validated data has no key for it.
 *
 * @internal Implementation detail of Nimbus, excluded from the semver promise; use the public API that wraps it.
 */
final class DtoHydrator
{
    /**
     * @template T of object
     * @param class-string<T> $class
     * @param array<string, mixed> $data
     * @return T
     */
    public function hydrate(string $class, array $data): object
    {
        $reflection = new \ReflectionClass($class);
        $constructor = $reflection->getConstructor();
        if ($constructor === null || $constructor->getNumberOfParameters() === 0) {
            return $this->fillProperties($reflection, $data);
        }
        $arguments = [];
        foreach ($constructor->getParameters() as $parameter) {
            $name = $parameter->getName();
            $field = $parameter->isPromoted() ? self::field($reflection->getProperty($name)) : null;
            $keys = self::keys($name, $field);
            $key = self::present($keys, $data);
            if ($key === null) {
                if ($parameter->isDefaultValueAvailable()) {
                    $arguments[] = $parameter->getDefaultValue();
                    continue;
                }
                throw new \InvalidArgumentException(self::missing($class, $name, $keys));
            }
            $arguments[] = self::value($parameter->getType(), $data[$key], $key);
        }
        return $reflection->newInstanceArgs($arguments);
    }

    /**
     * @template T of object
     * @param \ReflectionClass<T> $reflection
     * @param array<string, mixed> $data
     * @return T
     */
    private function fillProperties(\ReflectionClass $reflection, array $data): object
    {
        $class = $reflection->getName();
        $constructor = $reflection->getConstructor();
        $properties = array_values(array_filter(
            $reflection->getProperties(\ReflectionProperty::IS_PUBLIC),
            static fn (\ReflectionProperty $property): bool => !$property->isStatic()
                && !($property->isVirtual() && !$property->hasHook(\PropertyHookType::Set)),
        ));
        if ($constructor === null) {
            foreach ($properties as $property) {
                if ($property->isReadOnly()) {
                    throw new \InvalidArgumentException(self::readonly($class, $property->getName()));
                }
            }
        }
        $instance = $constructor === null
            ? $reflection->newInstanceWithoutConstructor()
            : $reflection->newInstance();
        foreach ($properties as $property) {
            $name = $property->getName();
            $keys = self::keys($name, self::field($property));
            $key = self::present($keys, $data);
            if ($property->isReadOnly()) {
                // Only an empty constructor reaches here; it owns its readonly properties.
                if ($key !== null || !$property->isInitialized($instance)) {
                    throw new \InvalidArgumentException(self::readonly($class, $name));
                }
                continue;
            }
            if ($key !== null) {
                $property->setValue($instance, self::value($property->getType(), $data[$key], $key));
            } elseif (!$property->isVirtual() && !$property->isInitialized($instance)) {
                if (!$property->getType()?->allowsNull()) {
                    throw new \InvalidArgumentException(self::missing($class, $name, $keys));
                }
                $property->setValue($instance, null);
            }
        }
        /** @var T $instance */
        return $instance;
    }

    private static function readonly(string $class, string $name): string
    {
        return "DTO {$class} has readonly property \${$name} and no constructor parameter to set it;"
            . ' add a constructor parameter or drop readonly.';
    }

    private static function field(\ReflectionProperty $property): ?string
    {
        $attribute = $property->getAttributes(Field::class)[0] ?? null;
        return $attribute?->newInstance()->name;
    }

    /** @return non-empty-list<string> The validated keys a parameter or property reads, in order. */
    private static function keys(string $name, ?string $field): array
    {
        if ($field !== null) {
            return [$field];
        }
        $snake = strtolower((string) preg_replace('/(?<=[a-z0-9])([A-Z])/', '_$1', $name));
        return $snake === $name ? [$name] : [$name, $snake];
    }

    /**
     * @param non-empty-list<string> $keys
     * @param array<string, mixed> $data
     */
    private static function present(array $keys, array $data): ?string
    {
        foreach ($keys as $key) {
            if (array_key_exists($key, $data)) {
                return $key;
            }
        }
        return null;
    }

    /** @param non-empty-list<string> $keys */
    private static function missing(string $class, string $name, array $keys): string
    {
        return "DTO {$class} requires \${$name}, but the validated data has no "
            . implode(' or ', $keys) . ' key.';
    }

    private static function value(?\ReflectionType $type, mixed $value, string $key): mixed
    {
        if (!$type instanceof \ReflectionNamedType || $type->isBuiltin() || ($value === null && $type->allowsNull())) {
            return $value;
        }
        $typeName = $type->getName();
        if (is_a($typeName, \BackedEnum::class, true)) {
            if (!is_int($value) && !is_string($value)) {
                throw new \InvalidArgumentException("DTO enum field {$key} must be an integer or string.");
            }
            return $typeName::tryFrom($value)
                ?? throw new \InvalidArgumentException("DTO enum field {$key} is invalid.");
        }
        return $value;
    }
}
