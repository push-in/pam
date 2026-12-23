<?php

declare(strict_types=1);

namespace Nimbus\Validation;

/**
 * @internal `connection.table` of the database rules, and the check that every table and
 * column name they send to the query builder is an identifier. The builder quotes names but
 * passes expressions through, so a request value in a string rule
 * (`'unique:users,email,' . $id`) would otherwise become SQL.
 */
final class TableReference
{
    /**
     * One plain name or two dot-separated ones: `email`, `users.email`, `schema.users`. Never
     * three: the query builder quotes `a.b` as `"a"."b"` and drops whatever follows a second dot,
     * so `app.users.email` would query another column without an error.
     */
    private const string IDENTIFIER = '/^[A-Za-z_][A-Za-z0-9_]*(?:\.[A-Za-z_][A-Za-z0-9_]*)?$/D';

    private const string CLASS_NAME = '/^\\\\?[A-Za-z_][A-Za-z0-9_]*(?:\\\\[A-Za-z_][A-Za-z0-9_]*)*$/D';

    /**
     * The name, if it is a plain identifier; the message never repeats it, since it may come from the request.
     *
     * @throws \InvalidArgumentException
     */
    public static function identifier(string $name, string $role): string
    {
        if (preg_match(self::IDENTIFIER, $name) !== 1) {
            throw new \InvalidArgumentException(
                "The {$role} of a database validation rule must be a plain identifier (letters, digits and _,"
                . ' optionally one dot: table.column). Never build a rule string from request input; use'
                . ' Rule::unique($table, $column)->ignore($id) instead.',
            );
        }
        return $name;
    }

    /**
     * @param array<string, scalar|null> $wheres
     * @throws \InvalidArgumentException
     */
    public static function wheres(array $wheres): void
    {
        foreach (array_keys($wheres) as $column) {
            self::identifier((string) $column, 'where column');
        }
    }

    /** @return array{?string, string} */
    public static function parse(string $table): array
    {
        if ($table === '') {
            throw new \InvalidArgumentException('A database validation rule needs a table.');
        }
        // Checked before class_exists(), which would hand a request value to the autoloaders.
        if (preg_match(self::CLASS_NAME, $table) === 1 && class_exists($table)) {
            throw new \InvalidArgumentException('Database validation rules take a table name, not an entity class.');
        }
        $parts = explode('.', $table, 2);
        return count($parts) === 2
            ? [$parts[0], self::identifier($parts[1], 'table')]
            : [null, self::identifier($table, 'table')];
    }
}
