<?php

declare(strict_types=1);

namespace Nimbus\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Runs bin/api-compat over tests/Fixtures/ApiCompat laid out as a package of
 * its own. CI runs it on every supported PHP version, so the spellings below
 * hold on PHP 8.4 (self and parent reflected as keywords) and on PHP 8.5 and
 * 8.6 (reflected as class names) alike.
 */
final class PublicApiCanonicalTypesTest extends TestCase
{
    private const string WIDGET = 'Nimbus\\Tests\\Fixtures\\ApiCompat\\Widget';
    private const string NODE = 'Nimbus\\Tests\\Fixtures\\ApiCompat\\Node';
    private const string BASE = 'Nimbus\\Tests\\Fixtures\\ApiCompat\\Base';

    private string $root = '';

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/nimbus-api-compat-' . bin2hex(random_bytes(6));
        foreach (['bin', 'src', 'vendor'] as $directory) {
            self::assertTrue(mkdir($this->root . '/' . $directory, 0700, true));
        }
        self::assertTrue(copy(dirname(__DIR__) . '/bin/api-compat', $this->root . '/bin/api-compat'));
        $fixtures = glob(__DIR__ . '/Fixtures/ApiCompat/*.php');
        self::assertNotFalse($fixtures);
        self::assertNotSame([], $fixtures);
        foreach ($fixtures as $fixture) {
            self::assertTrue(copy($fixture, $this->root . '/src/' . basename($fixture)));
        }
        // The fixture classes load through this package's autoload-dev mapping.
        $autoload = '<?php return require ' . var_export(dirname(__DIR__) . '/vendor/autoload.php', true) . ";\n";
        self::assertNotFalse(file_put_contents($this->root . '/vendor/autoload.php', $autoload));
    }

    protected function tearDown(): void
    {
        if ($this->root === '' || !is_dir($this->root)) {
            return;
        }
        $files = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($this->root, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($files as $file) {
            if ($file instanceof \SplFileInfo) {
                $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
            }
        }
        rmdir($this->root);
    }

    public function testSnapshotSpellsTheDeclaringClassAsSelfAndResolvesParent(): void
    {
        $snapshot = $this->snapshot();

        self::assertSame([self::BASE, self::NODE, self::WIDGET], array_keys($snapshot['symbols']));
        self::assertSame([
            self::NODE . '::copy() return' => 'self',
            self::WIDGET . '::$next' => '?self',
            self::WIDGET . '::__toString() return' => 'string',
            self::WIDGET . '::copy() return' => 'self',
            self::WIDGET . '::fluent($other)' => '?self',
            self::WIDGET . '::fluent() return' => 'self',
            self::WIDGET . '::inherited($value)' => self::BASE,
            self::WIDGET . '::inherited() return' => self::BASE,
            self::WIDGET . '::intersection() return' => 'Stringable&self|null',
            self::WIDGET . '::late() return' => 'static',
            self::WIDGET . '::maybe() return' => '?self',
            self::WIDGET . '::named($widget)' => 'self',
            self::WIDGET . '::named() return' => 'self',
            self::WIDGET . '::union($value)' => 'int|self',
            self::WIDGET . '::union() return' => 'int|null|self',
        ], $this->types($snapshot));
    }

    /**
     * Spellings that bin/api-compat wrote before types were canonical. The
     * class name sorts before Stringable and self after it, so reading these
     * also proves that intersections and unions are sorted again.
     *
     * @return iterable<string, array{array<string, string>}>
     */
    public static function legacyBaselines(): iterable
    {
        yield 'written on PHP 8.4' => [[
            self::WIDGET . '::inherited($value)' => 'parent',
            self::WIDGET . '::inherited() return' => 'parent',
            self::WIDGET . '::intersection() return' => self::WIDGET . '&Stringable|null',
            self::WIDGET . '::named($widget)' => self::WIDGET,
            self::WIDGET . '::named() return' => self::WIDGET,
        ]];
        yield 'written on PHP 8.5 or 8.6' => [[
            self::NODE . '::copy() return' => self::NODE,
            self::WIDGET . '::$next' => '?' . self::WIDGET,
            self::WIDGET . '::copy() return' => self::WIDGET,
            self::WIDGET . '::intersection() return' => self::WIDGET . '&Stringable|null',
            self::WIDGET . '::maybe() return' => '?' . self::WIDGET,
            self::WIDGET . '::named($widget)' => self::WIDGET,
            self::WIDGET . '::named() return' => self::WIDGET,
            self::WIDGET . '::union($value)' => self::WIDGET . '|int',
            self::WIDGET . '::union() return' => self::WIDGET . '|int|null',
        ]];
    }

    /** @param array<string, string> $types */
    #[DataProvider('legacyBaselines')]
    public function testBaselineWrittenOnAnySupportedPhpVersionPasses(array $types): void
    {
        [$status, $output] = $this->check($this->withTypes($this->snapshot(), $types));

        self::assertSame(0, $status, $output);
        self::assertStringContainsString('Public API compatible: 3 symbols checked.', $output);
    }

    /** @return iterable<string, array{array<string, string>, string}> */
    public static function realTypeChanges(): iterable
    {
        yield 'return type' => [
            [self::WIDGET . '::maybe() return' => '?' . self::BASE],
            '[4] ' . self::WIDGET . '::maybe(): method return changed',
        ];
        yield 'parameter type' => [
            [self::WIDGET . '::fluent($other)' => 'self'],
            '[4] ' . self::WIDGET . '::fluent(): existing parameter signature changed',
        ];
        yield 'property type' => [
            [self::WIDGET . '::$next' => '?' . self::BASE],
            '[4] ' . self::WIDGET . '::next: public properties member changed',
        ];
        yield 'interface return type' => [
            [self::NODE . '::copy() return' => self::WIDGET],
            '[4] ' . self::NODE . '::copy(): method return changed',
        ];
    }

    /** @param array<string, string> $types */
    #[DataProvider('realTypeChanges')]
    public function testRealTypeChangeIsStillReported(array $types, string $expected): void
    {
        [$status, $output] = $this->check($this->withTypes($this->snapshot(), $types));

        self::assertSame(1, $status, $output);
        self::assertStringContainsString($expected, $output);
    }

    /** @return array{schema: int, symbols: array<string, array<string, mixed>>} */
    private function snapshot(): array
    {
        [$status, $output] = $this->runGate('update', $this->root . '/surface.json');
        self::assertSame(0, $status, $output);

        $snapshot = json_decode(
            (string) file_get_contents($this->root . '/surface.json'),
            true,
            64,
            JSON_THROW_ON_ERROR,
        );
        self::assertIsArray($snapshot);
        self::assertIsArray($snapshot['symbols'] ?? null);
        /** @var array{schema: int, symbols: array<string, array<string, mixed>>} $snapshot */
        return $snapshot;
    }

    /**
     * Every type of a snapshot, keyed "Class::method() return",
     * "Class::method($parameter)" or "Class::$property".
     *
     * @param array{schema: int, symbols: array<string, array<string, mixed>>} $snapshot
     * @return array<string, string>
     */
    private function types(array $snapshot): array
    {
        $types = [];
        foreach ($snapshot['symbols'] as $symbol => $definition) {
            foreach ($this->arrays($definition['properties'] ?? null) as $property => $member) {
                $type = $member['type'] ?? null;
                if (is_string($type)) {
                    $types[$symbol . '::$' . $property] = $type;
                }
            }
            foreach ($this->arrays($definition['methods'] ?? null) as $method => $member) {
                foreach ($this->arrays($member['parameters'] ?? null) as $parameter) {
                    $name = $parameter['name'] ?? null;
                    $type = $parameter['type'] ?? null;
                    if (is_string($name) && is_string($type)) {
                        $types[$symbol . '::' . $method . '($' . $name . ')'] = $type;
                    }
                }
                $return = $member['return'] ?? null;
                if (is_string($return)) {
                    $types[$symbol . '::' . $method . '() return'] = $return;
                }
            }
        }
        ksort($types, SORT_STRING);
        return $types;
    }

    /**
     * @param array{schema: int, symbols: array<string, array<string, mixed>>} $snapshot
     * @param array<string, string> $types keyed like types()
     * @return array{schema: int, symbols: array<string, array<string, mixed>>}
     */
    private function withTypes(array $snapshot, array $types): array
    {
        foreach ($types as $key => $type) {
            $matched = preg_match(
                '/^(.+?)::(?:\$(\w+)|(\w+)\((?:\$(\w+))?\)( return)?)$/',
                $key,
                $match,
                PREG_UNMATCHED_AS_NULL,
            );
            self::assertSame(1, $matched, $key);
            [, $class, $property, $method, $parameter, $return] = $match;
            $symbol = $snapshot['symbols'][$class] ?? null;
            self::assertIsArray($symbol, $key);
            if ($property !== null) {
                $properties = $this->arrays($symbol['properties'] ?? null);
                self::assertArrayHasKey($property, $properties, $key);
                $properties[$property]['type'] = $type;
                $symbol['properties'] = $properties;
            } else {
                self::assertIsString($method);
                $methods = $this->arrays($symbol['methods'] ?? null);
                self::assertArrayHasKey($method, $methods, $key);
                if ($return !== null) {
                    $methods[$method]['return'] = $type;
                } else {
                    $parameters = $this->arrays($methods[$method]['parameters'] ?? null);
                    $names = array_column($parameters, 'name');
                    $index = array_search($parameter, $names, true);
                    self::assertIsInt($index, $key);
                    $parameters[$index]['type'] = $type;
                    $methods[$method]['parameters'] = $parameters;
                }
                $symbol['methods'] = $methods;
            }
            $snapshot['symbols'][$class] = $symbol;
        }
        return $snapshot;
    }

    /** @return array<array<mixed>> */
    private function arrays(mixed $value): array
    {
        return is_array($value) ? array_filter($value, is_array(...)) : [];
    }

    /**
     * @param array{schema: int, symbols: array<string, array<string, mixed>>} $baseline
     * @return array{int, string}
     */
    private function check(array $baseline): array
    {
        $path = $this->root . '/baseline.json';
        $encoded = json_encode($baseline, JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR);
        self::assertNotFalse(file_put_contents($path, $encoded));
        return $this->runGate('check', $path);
    }

    /** @return array{int, string} */
    private function runGate(string $mode, string $baseline): array
    {
        $command = escapeshellarg(PHP_BINARY)
            . ' ' . escapeshellarg($this->root . '/bin/api-compat')
            . ' ' . escapeshellarg($mode)
            . ' ' . escapeshellarg($baseline)
            . ' 2>&1';
        $output = [];
        $status = 0;
        exec($command, $output, $status);
        return [$status, implode("\n", $output)];
    }
}
