<?php

declare(strict_types=1);

namespace Pam\Cli\Command;

use Pam\Cli\Command;
use Pam\Cli\Fail;
use Pam\Cli\Init\Scaffold;
use Pam\Cli\Io;
use Pam\Cli\Paths;
use Pam\Cli\Project;

/**
 * `make:*` generators (port of main.rs make: routing and src/api_generator.rs).
 * Application passes [make:<kind>, args...].
 */
final class Make implements Command
{
    public static function names(): array
    {
        return ['make:*'];
    }

    public function run(array $args, Io $io): int
    {
        $command = (string) array_shift($args);
        $project = Project::current();
        if ($project === null) {
            throw new Fail('generator commands must run inside a PAM project');
        }
        if ($project->kind === Project::NATIVE) {
            throw new Fail('PAM Native generators require `pam composer require pushinbr/pam-native`');
        }
        if ($project->kind === Project::API) {
            return $this->generate($command, $project->root, $args, $io);
        }
        $registered = $project->findCommand($command);
        if ($registered !== null) {
            return $registered->run($project, $args, $io);
        }
        throw new Fail("{$project->label()} does not provide {$command}; register a namespaced make:* command in pam.json to extend it");
    }

    /** @param list<string> $args */
    private function generate(string $command, string $root, array $args, Io $io): int
    {
        if ($command === 'make:view') {
            $name = self::viewName($args);
            $path = Paths::join($root, 'resources/views/' . str_replace('.', '/', $name) . '.nim.php');
            $layout = is_file(Paths::join($root, 'resources/views/components/layout.nim.php'));
            self::writeNew($path, self::view($name, $layout));
            $io->line("Created {$path}");
            return 0;
        }
        $migrationFile = null;
        if ($command === 'make:migration') {
            [$name, $migrationFile] = self::migrationName($args);
        } else {
            $name = self::className($args);
        }
        $prelude = static fn (string $namespace): string => "<?php\n\ndeclare(strict_types=1);\n\nnamespace App\\{$namespace};\n\n";
        $snake = self::snakeCase($name);
        [$directory, $file, $source] = match ($command) {
            'make:model' => ['app/Models', "{$name}.php", self::model($name, $snake, $prelude('Models'))],
            'make:controller' => ['app/Controllers', "{$name}.php", $prelude('Controllers') . "use Pam\\Http\\Request;\nuse Pam\\Http\\Response;\n\nfinal readonly class {$name}\n{\n    public function index(Request \$request, Response \$response): Response\n    {\n        return \$response->json(['data' => []]);\n    }\n}\n"],
            'make:request' => ['app/Requests', "{$name}.php", $prelude('Requests') . "use Nimbus\\Validation\\Attributes\\Max;\nuse Nimbus\\Validation\\Input;\n\nfinal class {$name} extends Input\n{\n    #[Max(255)]\n    public string \$name;\n}\n"],
            'make:resource' => ['app/Resources', "{$name}.php", $prelude('Resources') . "use Nimbus\\Http\\JsonResource;\nuse Pam\\Http\\Request;\n\nfinal readonly class {$name} extends JsonResource\n{\n    public function toArray(Request \$request): array\n    {\n        return [];\n    }\n}\n"],
            'make:service' => ['app/Services', "{$name}.php", $prelude('Services') . "final readonly class {$name}\n{\n}\n"],
            'make:repository' => ['app/Repositories', "{$name}.php", $prelude('Repositories') . "final readonly class {$name}\n{\n}\n"],
            'make:factory' => ['database/factories', "{$name}.php", self::factory($name)],
            'make:seeder' => ['database/seeders', "{$name}.php", "<?php\n\ndeclare(strict_types=1);\n\nnamespace Database\\Seeders;\n\nuse Nimbus\\Database\\Seeder;\n\nfinal class {$name} extends Seeder\n{\n    public function run(): void\n    {\n    }\n}\n"],
            'make:job' => ['app/Jobs', "{$name}.php", $prelude('Jobs') . "use Nimbus\\Jobs\\SerializableJob;\n\nfinal readonly class {$name} implements SerializableJob\n{\n    public function __construct(public int \$id)\n    {\n    }\n\n    public static function jobName(): string\n    {\n        return '{$snake}';\n    }\n\n    public function toJobPayload(): array\n    {\n        return ['id' => \$this->id];\n    }\n\n    public static function fromJobPayload(array \$payload): self\n    {\n        return new self((int) \$payload['id']);\n    }\n\n    public function handle(): void\n    {\n    }\n}\n"],
            'make:test' => ['tests', "{$name}.php", "<?php\n\ndeclare(strict_types=1);\n\nnamespace Tests;\n\nfinal class {$name} extends TestCase\n{\n    public function test_example(): void\n    {\n        \$this->getJson('/api/ping')->assertOk();\n    }\n}\n"],
            'make:admin' => self::admin($name, $prelude('Admin')),
            'make:migration' => self::migration($name, $migrationFile ?? self::snakeCase($name), time()),
            default => throw new Fail("unsupported PAM API generator {$command}"),
        };
        $path = Paths::join(Paths::join($root, $directory), $file);
        self::writeNew($path, $source);
        $io->line("Created {$path}");
        return 0;
    }

    /** @param list<string> $args */
    private static function className(array $args): string
    {
        if ($args === []) {
            throw new Fail('generator commands require a PascalCase name');
        }
        if (count($args) > 1) {
            throw new Fail('PAM API generators accept exactly one name');
        }
        $name = $args[0];
        if (strlen($name) > 80 || preg_match('/^[A-Z][A-Za-z0-9]*$/', $name) !== 1) {
            throw new Fail('generator names must start uppercase and contain only ASCII letters or digits');
        }
        return $name;
    }

    /**
     * `CreateUsersTable`, or `create_users_table` as Laravel's make:migration takes it.
     * Returns the class name and the snake case of the file name: a snake_case name is
     * kept as typed (`add_2fa_to_users`), which the round trip through the class name
     * would not (`add2fa_to_users`).
     *
     * @param list<string> $args
     * @return array{string, string}
     */
    private static function migrationName(array $args): array
    {
        if (count($args) === 1 && strlen($args[0]) <= 80 && preg_match('/^[a-z][a-z0-9]*(?:_[a-z0-9]+)*$/', $args[0]) === 1) {
            return [str_replace('_', '', ucwords($args[0], '_')), $args[0]];
        }
        try {
            $name = self::className($args);
            return [$name, self::snakeCase($name)];
        } catch (Fail) {
            throw new Fail('migration names are PascalCase or snake_case ASCII letters and digits, such as CreateUsersTable or create_users_table');
        }
    }

    /** @param list<string> $args `products.index` or `products/index` */
    private static function viewName(array $args): string
    {
        if ($args === []) {
            throw new Fail('make:view requires a view name such as products.index');
        }
        if (count($args) > 1) {
            throw new Fail('make:view accepts exactly one name');
        }
        $name = str_replace('/', '.', $args[0]);
        $valid = strlen($name) <= 120;
        foreach (explode('.', $name) as $segment) {
            $valid = $valid && preg_match('/^[a-z][a-z0-9_-]*$/', $segment) === 1;
        }
        if (!$valid) {
            throw new Fail('view names are lowercase segments separated by dots, such as products.index');
        }
        return $name;
    }

    private static function view(string $name, bool $layout): string
    {
        $segments = explode('.', $name);
        $title = ucfirst(str_replace(['-', '_'], ' ', end($segments)));
        if ($layout) {
            return "<x-layout title=\"{$title}\">\n    <section class=\"card wide\">\n        <h1>{$title}</h1>\n    </section>\n</x-layout>\n";
        }
        return "<!DOCTYPE html>\n<html>\n<head>\n    <meta charset=\"utf-8\">\n    <title>{$title}</title>\n</head>\n<body>\n    <h1>{$title}</h1>\n</body>\n</html>\n";
    }

    /**
     * The entity maps the created_at and updated_at columns that make:migration
     * writes, and the constructor fills them, so make:model, make:migration and
     * make:factory work together without editing (Arcano does not set them).
     */
    private static function model(string $name, string $snake, string $prelude): string
    {
        return $prelude . "use Arcano\\Annotated\\Annotation\\Column;\nuse Arcano\\Annotated\\Annotation\\Entity;\n\n#[Entity(role: '{$snake}', table: '{$snake}s')]\nclass {$name}\n{\n    #[Column(type: 'primary')]\n    public ?int \$id = null;\n\n    #[Column(type: 'datetime', name: 'created_at')]\n    public \\DateTimeImmutable \$createdAt;\n\n    /** Arcano does not change it on update: set it when you change the entity. */\n    #[Column(type: 'datetime', name: 'updated_at')]\n    public \\DateTimeImmutable \$updatedAt;\n\n    public function __construct()\n    {\n        \$this->createdAt = \$this->updatedAt = new \\DateTimeImmutable();\n    }\n}\n";
    }

    private static function factory(string $name): string
    {
        $model = preg_replace('/(?:Factory)+$/', '', $name);
        $model = $model === '' ? $name : $model;
        return "<?php\n\ndeclare(strict_types=1);\n\nnamespace Database\\Factories;\n\nuse App\\Models\\{$model};\nuse Nimbus\\Database\\Factory;\n\n/** @extends Factory<{$model}> */\nfinal class {$name} extends Factory\n{\n    protected string \$model = {$model}::class;\n\n    public function definition(): array\n    {\n        return [];\n    }\n}\n";
    }

    /** `Product` and `ProductAdmin` both describe the admin resource of App\Models\Product. */
    private static function admin(string $name, string $prelude): array
    {
        $model = str_ends_with($name, 'Admin') && $name !== 'Admin' ? substr($name, 0, -5) : $name;
        return ['app/Admin', "{$model}Admin.php", $prelude . "use App\\Models\\{$model};\nuse Nimbus\\Admin\\AdminResource;\n\n/** Register in routes.php: Admin::panel(\$app, '/admin')->resource({$model}Admin::class); */\nfinal class {$model}Admin extends AdminResource\n{\n    protected string \$entity = {$model}::class;\n\n    public function fields(array \$fields): array\n    {\n        return \$fields;\n    }\n}\n"];
    }

    private static function migration(string $name, string $snake, int $timestamp): array
    {
        $table = (string) preg_replace(['/^(?:create_)+/', '/(?:_table)+$/'], '', $snake);
        $file = Scaffold::migrationDate($timestamp) . '_0_0_default_' . $snake . '.php';
        $source = "<?php\n\ndeclare(strict_types=1);\n\nnamespace Migration;\n\nuse Arcano\\Migrations\\Migration;\n\nclass {$name}{$timestamp} extends Migration\n{\n    protected const DATABASE = 'default';\n\n    public function up(): void\n    {\n        \$this->table('{$table}')\n            ->addColumn('id', 'primary')\n            ->addColumn('created_at', 'datetime')\n            ->addColumn('updated_at', 'datetime')\n            ->setPrimaryKeys(['id'])\n            ->create();\n    }\n\n    public function down(): void\n    {\n        \$this->table('{$table}')->drop();\n    }\n}\n";
        return ['database/migrations', $file, $source];
    }

    private static function snakeCase(string $value): string
    {
        return strtolower((string) preg_replace('/(?<!^)([A-Z])/', '_$1', $value));
    }

    private static function writeNew(string $path, string $contents): void
    {
        Paths::mkdir(dirname($path));
        $file = @fopen($path, 'xb');
        if ($file === false) {
            throw new Fail("cannot create {$path} without overwriting: " . Paths::lastError());
        }
        $written = fwrite($file, $contents);
        fclose($file);
        if ($written !== strlen($contents)) {
            throw new Fail("cannot write {$path}: " . Paths::lastError());
        }
    }
}
