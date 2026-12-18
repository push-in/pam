<?php

declare(strict_types=1);

namespace Pam\Cli\Init;

use Pam\Cli\Fail;
use Pam\Cli\Json;
use Pam\Cli\Paths;
use Pam\Cli\Process;
use Pam\Cli\Project;

/**
 * Writes the `pam init` presets (port of the init_* functions of
 * src/commands.rs). Static sources live under c/cli/templates.
 */
final class Scaffold
{
    /** Version written as `replace` for source-checkout PAM Native packages (PAMC_VERSION). */
    private const PAM_VERSION = '2.2.40';

    public static function raw(string $directory, bool $socket): void
    {
        $index = str_replace('__SOCKET_SETUP__', $socket ? self::template('raw/socket.php') : '', self::template('raw/index.php'));
        Paths::writeNew(Paths::join($directory, 'index.php'), $index);
        Paths::writeNew(Paths::join($directory, '.gitignore'), "/.pam/\n");
        Paths::writeNew(Paths::join($directory, '.env.example'), "PAM_PORT=3000\n");
    }

    public static function api(string $directory, bool $socket): void
    {
        $manifest = self::nimbusComposerManifest($socket, []);
        foreach (['app/Controllers', 'database/factories', 'database/migrations', 'database/seeders', 'tests'] as $path) {
            Paths::mkdir(Paths::join($directory, $path));
        }
        self::writeJsonNew(Paths::join($directory, 'composer.json'), $manifest);
        $index = str_replace('__SOCKET_SETUP__', $socket ? self::template('api/socket.php') : '', self::template('api/index.php'));
        Paths::writeNew(Paths::join($directory, 'index.php'), $index);
        Paths::mkdir(Paths::join($directory, 'bootstrap'));
        Paths::writeNew(Paths::join($directory, 'bootstrap/app.php'), self::template('api/bootstrap/app.php'));
        self::nimbusBin($directory);
        foreach (['routes.php', 'app/Controllers/PingController.php'] as $path) {
            Paths::writeNew(Paths::join($directory, $path), self::template('api/' . $path));
        }
        Paths::writeNew(Paths::join($directory, '.gitignore'), "/vendor/\n/.pam/\n/.env\n");
        Paths::writeNew(Paths::join($directory, '.env.example'), "PAM_PORT=3000\n");
        foreach (['phpunit.xml', 'tests/TestCase.php', 'tests/ApplicationTest.php'] as $path) {
            Paths::writeNew(Paths::join($directory, $path), self::template('api/' . $path));
        }
    }

    /** Sessions, CSRF, views, login, registration and password reset (src/web_starter.rs). */
    public static function web(string $directory): void
    {
        $manifest = self::nimbusComposerManifest(false, [
            'pushinbr/nimbus-view' => '^0.8',
            'symfony/mailer' => '^7.3',
            'symfony/translation' => '^7.3',
        ]);
        $manifest['description'] = 'A web application powered by Nimbus and the PAM runtime.';
        $manifest['scripts']['migrate'] = 'pam exec bin/migrate';
        $manifest['scripts']['views:check'] = 'pam views:check';
        self::writeJsonNew(Paths::join($directory, 'composer.json'), $manifest);
        $migration = 'database/migrations/' . self::migrationDate(time()) . '_0_0_default_create_users.php';
        $root = Paths::templates('web');
        foreach (self::files($root) as $relative) {
            $target = Paths::join($directory, $relative === 'database/migrations/create_users.php' ? $migration : $relative);
            Paths::mkdir(dirname($target));
            Paths::writeNew($target, Paths::read($root . '/' . $relative));
        }
        if (!@chmod(Paths::join($directory, 'bin/migrate'), 0755)) {
            throw new Fail('cannot make bin/migrate executable: ' . Paths::lastError());
        }
        self::nimbusBin($directory);
        Paths::mkdir(Paths::join($directory, 'storage'));
        $key = 'base64:' . base64_encode(random_bytes(32));
        Paths::writeNew(
            Paths::join($directory, '.env'),
            str_replace("APP_KEY=\n", "APP_KEY={$key}\n", Paths::read($root . '/.env.example')),
        );
    }

    /** PAM Desktop 2: only the Composer manifest; `pam desktop init` writes the rest. */
    public static function desktop(string $directory, ?string $applicationName): void
    {
        $slug = self::desktopSlug($directory, $applicationName);
        self::writeJsonNew(Paths::join($directory, 'composer.json'), [
            'name' => "app/{$slug}",
            'description' => 'A PAM Desktop application',
            'type' => 'project',
            'license' => 'proprietary',
            'require' => ['php' => '^8.5', 'pushinbr/pam-desktop' => '^2.1'],
            'autoload' => ['psr-4' => ['App\\' => 'src/']],
            'scripts' => [
                'dev' => ['Composer\\Config::disableProcessTimeout', 'pam-desktop dev'],
                'start' => 'pam-desktop run',
                'build' => 'pam-desktop build',
                'test' => '@php tests/HomeScreenTest.php',
            ],
            'config' => ['platform-check' => true, 'sort-packages' => true],
        ]);
    }

    /** `app/<slug>` from --name, else from the (resolved) directory name. */
    public static function desktopSlug(string $directory, ?string $applicationName): string
    {
        $slugify = static function (string $name): string {
            $slug = '';
            foreach (mb_str_split($name, 1, 'UTF-8') as $character) {
                if (strlen($character) === 1 && ctype_alnum($character)) {
                    $slug .= strtolower($character);
                } elseif (!str_ends_with($slug, '-')) {
                    $slug .= '-';
                }
            }
            return trim($slug, '-');
        };
        if ($applicationName !== null && ($slug = $slugify($applicationName)) !== '') {
            return $slug;
        }
        $resolved = realpath($directory);
        $name = Options::fileName($resolved === false ? $directory : $resolved);
        if ($name !== null && ($slug = $slugify($name)) !== '') {
            return $slug;
        }
        return 'desktop-app';
    }

    /** PAM Native (core primitives, or the official UI 2 line). */
    public static function mobile(string $directory, bool $officialUi, Options $options): void
    {
        $nativeRepository = self::localNativeRepository();
        $nativePackage = $nativeRepository['package'] ?? 'pushinbr/pam-native';
        $require = ['php' => '^8.5'];
        $require[$nativePackage] = $officialUi ? '^1.53.9' : '^1.0';
        if ($officialUi) {
            $require['pushinbr/pam-native-ui'] = '^2.2';
        }
        $manifest = [
            'name' => $officialUi ? 'app/pam-native-ui-project' : 'app/pam-native-project',
            'description' => $officialUi
                ? 'A native Android application powered by PHP and PAM Native UI.'
                : 'A native Android application powered by persistent PHP.',
            'type' => 'project',
            'license' => 'proprietary',
            'require' => $require,
            'require-dev' => ['phpunit/phpunit' => '^12.5'],
            'autoload' => ['psr-4' => ['App\\' => 'src/']],
            'config' => ['platform' => ['php' => '8.5.0'], 'platform-check' => true, 'sort-packages' => true],
            'scripts' => [
                'native:doctor' => 'pam doctor .',
                'native:dev' => 'pam dev .',
                'native:build' => 'pam build . --release',
                'native:benchmark' => 'pam benchmark .',
                'native:profile' => 'pam profile .',
                'test' => 'pam test . --phpunit -c phpunit.xml',
            ],
        ];
        if ($officialUi && $nativePackage !== 'pushinbr/pam-native') {
            $manifest['replace'] = ['pushinbr/pam-native' => self::PAM_VERSION];
        }
        $repositories = [];
        if ($nativeRepository !== null) {
            $repositories[] = $nativeRepository['definition'];
        }
        if ($officialUi && ($ui = self::localMobileUiRepository()) !== null) {
            $repositories[] = $ui;
        }
        if ($repositories !== []) {
            $manifest['repositories'] = $repositories;
        }
        self::writeJsonNew(Paths::join($directory, 'composer.json'), $manifest);

        $native = [
            '$schema' => 'vendor/pushinbr/pam-native/packages/native/resources/pam-native.schema.json',
            'version' => 1,
            'applicationId' => $options->applicationId ?? 'app.pam.hello',
            'name' => $options->applicationName ?? 'PAM App',
            'entry' => 'index.php',
            'runtime' => ['php' => '8.5', 'channel' => 'stable'],
            'versionCode' => 1,
            'versionName' => '0.1.0',
            'android' => ['minSdk' => 26, 'targetSdk' => 36, 'permissions' => [], 'deepLinks' => []],
            'ios' => ['minimumVersion' => '15.0'],
            'modules' => [],
            'views' => [],
        ];
        if ($officialUi) {
            $native['appearance'] = [
                'defaultMode' => 'system',
                'light' => ['background' => '#FDFDFC'],
                'dark' => ['background' => '#0A0A0A'],
            ];
        }
        if (in_array(Options::ANDROID_TV, $options->platforms, true)) {
            $native['targets'] = array_map(Options::platformTarget(...), $options->platforms);
        }
        self::writeJsonNew(Paths::join($directory, 'pam-native.json'), $native);
        Paths::writeNew(Paths::join($directory, 'index.php'), self::template($officialUi ? 'native/index-ui.php' : 'native/index-core.php'));
        Paths::mkdir(Paths::join($directory, 'src'));
        if ($officialUi) {
            $starter = 'native/starters/' . Options::STARTERS[$options->starter ?? 1] . '/';
            $hello = str_replace(
                ['__STATE__', '__METHODS__', '__CONTENT__'],
                [self::template($starter . 'state.txt'), self::template($starter . 'methods.txt'), self::template($starter . 'content.txt')],
                self::template('native/Hello.pam'),
            );
            $hello = str_replace('__APP_NAME__', $options->applicationName ?? 'PAM App', $hello);
            Paths::writeNew(Paths::join($directory, 'src/Hello.pam'), $hello);
        } else {
            Paths::writeNew(Paths::join($directory, 'src/Hello.php'), self::template('native/Hello.php'));
        }
        Paths::mkdir(Paths::join($directory, 'tests'));
        Paths::writeNew(Paths::join($directory, 'phpunit.xml'), self::template('native/phpunit.xml'));
        Paths::writeNew(Paths::join($directory, 'tests/ApplicationTest.php'), self::template('native/tests/ApplicationTest.php'));
        Paths::writeNew(Paths::join($directory, 'tests/HelloTest.php'), self::template('native/tests/HelloTest.php'));
        Paths::writeNew(Paths::join($directory, '.gitignore'), "/vendor/\n/.pam/\n/.pam-native/\n");
        Paths::mkdir(Paths::join($directory, '.vscode'));
        Paths::writeNew(Paths::join($directory, '.vscode/settings.json'), self::template('native/vscode-settings.json'));
    }

    /** Server + Native + Desktop sharing packages/contracts. */
    public static function product(string $directory, Options $options): void
    {
        $new = Paths::templates('product/new');
        $files = self::files($new);
        $contracts = array_values(array_filter($files, static fn (string $path): bool => str_starts_with($path, 'packages/contracts/')));
        foreach ($contracts as $relative) {
            self::copyNew($new, $relative, $directory);
        }
        Paths::mkdir(Paths::join($directory, 'apps'));
        $server = Paths::join($directory, 'apps/server');
        $native = Paths::join($directory, 'apps/native');
        $desktop = Paths::join($directory, 'apps/desktop');
        foreach ([$server, $native, $desktop] as $application) {
            Paths::mkdir($application);
        }
        self::api($server, false);
        self::mobile($native, true, $options);
        foreach (['src/Navigation', 'src/Services', 'src/Screens/Home', 'tests'] as $folder) {
            Paths::mkdir(Paths::join($desktop, $folder));
        }
        self::desktop($desktop, null);
        foreach ($files as $relative) {
            if (str_starts_with($relative, 'apps/desktop/')) {
                self::copyNew($new, $relative, $directory);
            }
        }
        foreach ([$server, $native, $desktop] as $application) {
            self::addProductContract(Paths::join($application, 'composer.json'));
        }
        self::writeProjectManifest($server, Options::API, $options);
        self::writeProjectManifest($native, Options::MOBILE_UI, $options);
        self::writeProjectManifest($desktop, Options::DESKTOP, $options);
        self::agentGuide($server, Options::API);
        self::agentGuide($native, Options::MOBILE_UI);
        self::agentGuide($desktop, Options::DESKTOP);
        $replace = Paths::templates('product/replace');
        foreach (self::files($replace) as $relative) {
            self::replaceGenerated(Paths::join($directory, $relative), Paths::read($replace . '/' . $relative));
        }
        foreach ($files as $relative) {
            if (!str_starts_with($relative, 'packages/contracts/') && !str_starts_with($relative, 'apps/desktop/')) {
                self::copyNew($new, $relative, $directory);
            }
        }
        self::useProductThemeTokens($native, $desktop);
    }

    /**
     * AGENTS.md (agents.md) with the commands, the layout and the runtime rules of
     * the template, for code agents, and a CLAUDE.md that imports it.
     *
     * The Laravel skeleton ships its own AGENTS.md and CLAUDE.md (Laravel Boost's
     * setup, which installs PHP and runs `php` and `composer`). They are kept,
     * after the PAM guide and a line that maps those commands to `pam`.
     */
    public static function agentGuide(string $directory, string $template): void
    {
        $guide = self::agentGuideText($template);
        foreach (['AGENTS.md' => $guide, 'CLAUDE.md' => self::template('agents/CLAUDE.md')] as $name => $contents) {
            $path = Paths::join($directory, $name);
            if ($template === Options::LARAVEL && (file_exists($path) || is_link($path))) {
                if (is_file($path) && !is_link($path)) {
                    Paths::write($path, $guide . "\n" . self::template('agents/laravel-skeleton.md') . "\n" . Paths::read($path));
                }
                continue;
            }
            Paths::writeNew($path, $contents);
        }
    }

    /** The AGENTS.md of a template: its own part, then the runtime rules every template shares. */
    public static function agentGuideText(string $template): string
    {
        return str_replace('__RUNTIME__', rtrim(self::template('agents/_runtime.md')), self::template("agents/{$template}.md"));
    }

    /** `pam.json` of a new project. */
    public static function writeProjectManifest(string $directory, string $template, Options $options): void
    {
        $kind = match ($template) {
            Options::API, Options::WEB => Project::API,
            Options::MOBILE, Options::MOBILE_UI => Project::NATIVE,
            Options::LARAVEL => Project::LARAVEL,
            Options::DESKTOP => Project::DESKTOP,
            Options::RAW => Project::RAW,
            default => Project::PRODUCT,
        };
        $manifest = [
            '$schema' => 'https://pamphp.com/schemas/pam.schema.json',
            'schema' => 1,
            'type' => $kind,
            'name' => Options::fileName($directory) ?? 'pam-project',
            'version' => '0.1.0',
        ];
        if ($template === Options::MOBILE || $template === Options::MOBILE_UI) {
            $manifest['native'] = ['applicationId' => $options->applicationId];
            if ($template === Options::MOBILE_UI) {
                $manifest['native']['starter'] = $options->starter ?? 1;
            }
            $manifest['native']['platforms'] = $options->platforms;
        }
        if ($template === Options::PRODUCT) {
            $manifest['workspace'] = [
                'surfaceCodes' => [1, 2, 3],
                'contractPath' => 'packages/contracts',
                'designTokenPath' => 'packages/contracts/design-tokens.json',
            ];
        }
        self::writeJsonNew(Paths::join($directory, 'pam.json'), $manifest);
    }

    /** `composer create-project laravel/laravel` plus the PAM entry point. */
    public static function laravel(string $directory, Options $options): void
    {
        $arguments = ['create-project', 'laravel/laravel', $directory, '^13.0', '--prefer-dist', '--no-interaction', '--no-progress'];
        if (!$options->install) {
            array_push($arguments, '--no-install', '--no-scripts');
        }
        fwrite(STDERR, "Creating a Laravel application for Pam...\n");
        $status = Process::run([Paths::binary(), 'composer', ...$arguments]);
        if ($status !== 0) {
            throw new Fail("Composer could not create the Laravel project (status {$status}); partial files were left in {$directory} for inspection");
        }
        $env = Paths::join($directory, '.env');
        $example = Paths::join($directory, '.env.example');
        if (!is_file($env) && is_file($example) && !@copy($example, $env)) {
            throw new Fail('cannot create Laravel .env: ' . Paths::lastError());
        }
        $entry = str_replace('__SOCKET_SETUP__', $options->socket ? self::template('laravel/socket.php') : '', self::template('laravel/pam.php'));
        Paths::writeNew(Paths::join($directory, 'pam.php'), $entry);
        if (@file_put_contents(Paths::join($directory, 'routes/api.php'), self::template('laravel/routes-api.php')) === false) {
            throw new Fail('cannot configure Laravel routes: ' . Paths::lastError());
        }
        $bootstrap = Paths::join($directory, 'bootstrap/app.php');
        $contents = Paths::read($bootstrap);
        if (!str_contains($contents, "api: __DIR__.'/../routes/api.php'")) {
            $needle = "        web: __DIR__.'/../routes/web.php',\n";
            $position = strpos($contents, $needle);
            if ($position === false) {
                throw new Fail('Laravel bootstrap/app.php has an unsupported routing layout');
            }
            $configured = substr_replace($contents, $needle . "        api: __DIR__.'/../routes/api.php',\n", $position, strlen($needle));
            Paths::write($bootstrap, $configured);
        }
        $composer = Paths::join($directory, 'composer.json');
        $manifest = Json::decode(Paths::read($composer), $composer);
        if (!is_array($manifest) || !isset($manifest['scripts']) || !is_array($manifest['scripts']) || array_is_list($manifest['scripts'])) {
            throw new Fail('Laravel composer.json has no scripts object');
        }
        $manifest['scripts']['pam:dev'] = 'pam dev pam.php';
        $manifest['scripts']['pam:start'] = 'pam start pam.php';
        // Keep Laravel's key order and Composer's layout: the lock's content-hash
        // depends on the order of `require`, so sorting would make the lock stale.
        Paths::write($composer, json_encode($manifest, Json::FLAGS | JSON_PRETTY_PRINT) . "\n");
        self::writeProjectManifest($directory, Options::LARAVEL, $options);
        self::agentGuide($directory, Options::LARAVEL);
    }

    /** Runs `pam composer <arguments>` inside $directory. */
    public static function composer(string $directory, array $arguments): void
    {
        $status = Process::run([Paths::binary(), 'composer', ...$arguments], $directory);
        if ($status !== 0) {
            throw new Fail("Composer exited with status {$status}");
        }
    }

    /**
     * `pam exec bin/migrate` in a new web project, so that its first sign-up
     * finds the users table (the Laravel template migrates in its own
     * post-create-project-cmd).
     */
    public static function migrate(string $directory): void
    {
        $status = Process::run([Paths::binary(), 'exec', 'bin/migrate'], $directory);
        if ($status !== 0) {
            throw new Fail("`pam exec bin/migrate` exited with status {$status}");
        }
    }

    /**
     * `pam format src` in a new PAM Native app once its packages are
     * installed. The starter's `src/Hello.pam` is assembled from template
     * parts and the application name, so whether a tag fits on one line
     * depends on that name, and `pam lint` checks the layout. Returns the
     * formatter's exit status, or null when the app has no PAM Native
     * formatter or no `src/`.
     */
    public static function formatNativeSources(string $directory): ?int
    {
        if (!is_file(Paths::join($directory, 'vendor/bin/pam-native-format')) || !is_dir(Paths::join($directory, 'src'))) {
            return null;
        }
        return Process::run([Paths::binary(), 'format', 'src'], $directory, null, 'cannot run `pam format`');
    }

    /** Instrument Sans files shipped by PAM Native UI (existing files are kept). */
    public static function copyNativeUiFonts(string $directory): void
    {
        $source = Paths::join($directory, 'vendor/pushinbr/pam-native-ui/resources/fonts');
        $entries = is_dir($source) ? @scandir($source) : false;
        if ($entries === false) {
            return;
        }
        $target = Paths::join($directory, 'assets/fonts');
        Paths::mkdir($target);
        foreach ($entries as $entry) {
            if ($entry === '.' || $entry === '..' || strtolower((string) pathinfo($entry, PATHINFO_EXTENSION)) !== 'ttf') {
                continue;
            }
            $from = $source . '/' . $entry;
            $to = $target . '/' . $entry;
            if (!file_exists($to) && !@copy($from, $to)) {
                throw new Fail("cannot copy {$from} to {$to}: " . Paths::lastError());
            }
        }
    }

    /** `pam desktop init` of the installed PAM Desktop package. */
    public static function desktopInit(string $directory, Options $options): void
    {
        $arguments = [Paths::binary(), 'desktop', 'init'];
        if ($options->applicationName !== null) {
            array_push($arguments, '--name', $options->applicationName);
        }
        if ($options->applicationId !== null) {
            array_push($arguments, '--id', $options->applicationId);
        }
        $status = Process::run($arguments, $directory, null, 'cannot run `pam desktop init`');
        if ($status !== 0) {
            throw new Fail("`pam desktop init` failed with exit status: {$status}; on Linux the PAM Desktop host needs GTK 4 (Debian and Ubuntu: `sudo apt install libgtk-4-1`)");
        }
    }

    /** `YYYYMMDD.HHMMSS` in UTC, the prefix Arcano migrations are ordered by. */
    public static function migrationDate(int $timestamp): string
    {
        return gmdate('Ymd.His', $timestamp);
    }

    /** The Composer manifest shared by the Nimbus starters (`api` and `web`). */
    private static function nimbusComposerManifest(bool $socket, array $extra): array
    {
        $require = ['php' => '^8.5', 'pushinbr/arcano' => '^0.2.9', 'pushinbr/nimbus' => '^0.8'];
        if ($socket) {
            $require['pushinbr/pam-socket'] = '^1.1';
        }
        $manifest = [
            'name' => 'app/pam-project',
            'description' => 'A PHP application powered by the PAM runtime.',
            'type' => 'project',
            'license' => 'proprietary',
            'require' => $require,
            'require-dev' => [
                'fakerphp/faker' => '^1.24',
                'laravel/pint' => '^1.30',
                'phpunit/phpunit' => '^12.5',
                'psy/psysh' => '^0.12',
            ],
            'autoload' => ['psr-4' => [
                'App\\' => 'app/',
                'Database\\Factories\\' => 'database/factories/',
                'Database\\Seeders\\' => 'database/seeders/',
            ]],
            'autoload-dev' => ['psr-4' => ['Tests\\' => 'tests/']],
            'config' => ['platform' => ['php' => '8.5.0'], 'platform-check' => true, 'sort-packages' => true],
            'scripts' => [
                'dev' => 'pam dev index.php',
                'start' => 'pam start index.php',
                'test' => 'pam test . --phpunit -c phpunit.xml',
            ],
        ];
        foreach ($extra as $package => $constraint) {
            $manifest['require'][$package] = $constraint;
        }
        $repository = self::localPackagesRepository();
        if ($repository !== null) {
            $manifest['repositories'] = [$repository];
        }
        return $manifest;
    }

    /** The source checkout's packages/* path repository (none in an installed layout). */
    private static function localPackagesRepository(): ?array
    {
        if (getenv('PAM_NO_LOCAL_PACKAGES') !== false) {
            return null;
        }
        $root = dirname(Paths::cliRoot(), 2);
        if (!is_file($root . '/packages/nimbus/composer.json')) {
            return null;
        }
        $versions = [];
        $packages = [
            'pushinbr/pam-contracts' => 'contracts',
            'pushinbr/nimbus' => 'nimbus',
            'pushinbr/pam-http-psr' => 'http-psr',
            'pushinbr/pam-socket' => 'socket',
            'pushinbr/pam-http-testing' => 'http-testing',
        ];
        // Nimbus 0.8: the optional integrations are packages of their own.
        foreach ([
            'admin', 'broadcasting', 'notifications-push', 'notifications-webhook', 'openapi', 'otel',
            'profiler', 'redis', 'sentry', 'socialite', 'tenancy', 'view', 'permission', '2fa', 'audit', 'full',
        ] as $integration) {
            $packages["pushinbr/nimbus-{$integration}"] = "nimbus-{$integration}";
        }
        foreach ($packages as $name => $folder) {
            $changelog = @file_get_contents("{$root}/packages/{$folder}/CHANGELOG.md");
            if ($changelog !== false && preg_match('/^## \[?v?(\d+\.\d+\.\d+)/m', $changelog, $match) === 1) {
                $versions[$name] = $match[1];
            }
        }
        return [
            'type' => 'path',
            'url' => $root . '/packages/*',
            'options' => ['symlink' => false, 'versions' => $versions === [] ? new \stdClass() : $versions],
        ];
    }

    /** @return array{package: string, definition: array}|null from PAM_NATIVE_PACKAGE_PATH */
    private static function localNativeRepository(): ?array
    {
        $path = getenv('PAM_NATIVE_PACKAGE_PATH');
        if (!is_string($path) || !is_file(Paths::join($path, 'composer.json'))) {
            return null;
        }
        $path = realpath($path) ?: $path;
        $manifest = json_decode((string) @file_get_contents($path . '/composer.json'), true);
        $package = is_array($manifest) && is_string($manifest['name'] ?? null) ? $manifest['name'] : null;
        $version = self::nativePackageVersion($path);
        if ($package === null || $version === null) {
            return null;
        }
        return [
            'package' => $package,
            'definition' => ['type' => 'path', 'url' => $path, 'options' => ['symlink' => false, 'versions' => [$package => $version]]],
        ];
    }

    private static function localMobileUiRepository(): ?array
    {
        $path = getenv('PAM_MOBILE_UI_PACKAGE_PATH');
        if (!is_string($path) || !is_file(Paths::join($path, 'composer.json'))) {
            return null;
        }
        return [
            'type' => 'path',
            'url' => realpath($path) ?: $path,
            'options' => ['symlink' => false, 'versions' => ['pushinbr/pam-native-ui' => '2.2.0']],
        ];
    }

    /**
     * Version of a local pam-native checkout: Protocol::SDK_VERSION of the
     * repository root or of packages/native, then the Cargo.toml workspace
     * version of releases that still carry the Rust crates.
     */
    private static function nativePackageVersion(string $path): ?string
    {
        return self::sdkVersion($path . '/packages/native/src/Protocol.php')
            ?? self::sdkVersion($path . '/src/Protocol.php')
            ?? self::cargoVersion($path . '/Cargo.toml')
            ?? self::cargoVersion(dirname($path, 2) . '/Cargo.toml');
    }

    private static function sdkVersion(string $path): ?string
    {
        $contents = @file_get_contents($path);
        if ($contents === false) {
            return null;
        }
        if (preg_match("/^\\s*public const (?:string )?SDK_VERSION = '(\\d+)\\.(\\d+)\\.(\\d+)';\\s*$/m", $contents, $match) === 1) {
            return "{$match[1]}.{$match[2]}.{$match[3]}";
        }
        return null;
    }

    private static function cargoVersion(string $path): ?string
    {
        $contents = @file_get_contents($path);
        if ($contents === false) {
            return null;
        }
        foreach (explode("\n", $contents) as $line) {
            if (preg_match('/^version = "(\d+)\.(\d+)\.(\d+)"$/', trim($line), $match) === 1) {
                return "{$match[1]}.{$match[2]}.{$match[3]}";
            }
        }
        return null;
    }

    private static function nimbusBin(string $directory): void
    {
        Paths::mkdir(Paths::join($directory, 'bin'));
        $path = Paths::join($directory, 'bin/nimbus');
        Paths::writeNew($path, self::template('api/bin/nimbus'));
        if (!@chmod($path, 0755)) {
            throw new Fail('cannot make bin/nimbus executable: ' . Paths::lastError());
        }
    }

    private static function addProductContract(string $path): void
    {
        $manifest = Json::decode(Paths::read($path), 'generated Composer manifest');
        $manifest['require']['app/product-contracts'] = '^1.0';
        $manifest['repositories'] ??= [];
        $manifest['repositories'][] = ['type' => 'path', 'url' => '../../packages/contracts', 'options' => ['symlink' => false]];
        self::replaceGenerated($path, Json::pretty(Json::sorted($manifest)) . "\n");
    }

    /** Native and Desktop take their colors from the contract's design tokens (`composer theme` regenerates them). */
    private static function useProductThemeTokens(string $native, string $desktop): void
    {
        $path = Paths::join($native, 'pam-native.json');
        $document = Json::decode(Paths::read($path), $path);
        $document['theme'] = ['tokens' => 'src/theme.css'];
        Paths::write($path, Json::pretty(Json::sorted($document)) . "\n");
        foreach ([$native => '', $desktop => ' --desktop'] as $application => $flag) {
            $path = Paths::join($application, 'composer.json');
            $document = Json::decode(Paths::read($path), $path);
            $document['scripts']['theme'] = "@php ../../packages/contracts/bin/theme-css.php{$flag} > src/theme.css";
            Paths::write($path, Json::pretty(Json::sorted($document)) . "\n");
        }
    }

    private static function replaceGenerated(string $path, string $contents): void
    {
        if (!file_exists($path) && !is_link($path)) {
            throw new Fail("cannot inspect generated file {$path}: No such file or directory (os error 2)");
        }
        if (is_link($path) || !is_file($path)) {
            throw new Fail("refusing to replace non-regular generated file {$path}");
        }
        if (@file_put_contents($path, $contents) === false) {
            throw new Fail("cannot replace generated file {$path}: " . Paths::lastError());
        }
    }

    private static function copyNew(string $root, string $relative, string $directory): void
    {
        $target = Paths::join($directory, $relative);
        Paths::mkdir(dirname($target));
        Paths::writeNew($target, Paths::read($root . '/' . $relative));
    }

    private static function writeJsonNew(string $path, array $document): void
    {
        Paths::writeNew($path, Json::pretty(Json::sorted($document)) . "\n");
    }

    private static function template(string $relative): string
    {
        return Paths::read(Paths::templates($relative));
    }

    /** @return list<string> regular files under $root, relative, sorted */
    private static function files(string $root, string $prefix = ''): array
    {
        $files = [];
        $entries = @scandir($root . ($prefix === '' ? '' : '/' . $prefix));
        if ($entries === false) {
            throw new Fail("cannot read {$root}: " . Paths::lastError());
        }
        foreach ($entries as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $relative = $prefix === '' ? $entry : $prefix . '/' . $entry;
            if (is_dir($root . '/' . $relative)) {
                array_push($files, ...self::files($root, $relative));
            } else {
                $files[] = $relative;
            }
        }
        return $files;
    }
}
