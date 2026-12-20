<?php

declare(strict_types=1);

namespace Pam\Cli\Command;

use Pam\Cli\Command;
use Pam\Cli\Fail;
use Pam\Cli\Init\Options;
use Pam\Cli\Init\Scaffold;
use Pam\Cli\Io;
use Pam\Cli\Paths;
use Pam\Cli\Process;
use Pam\Cli\Text;

/** `pam init` / `pam new`: scaffold a project from a preset (port of commands.rs init). */
final class Init implements Command
{
    public static function names(): array
    {
        return ['init', 'new'];
    }

    public function run(array $args, Io $io): int
    {
        $options = new Options();
        $positional = false;
        for ($index = 0, $count = count($args); $index < $count; $index++) {
            $argument = $args[$index];
            $value = static function (string $message) use ($args, &$index): string {
                $index++;
                if (!array_key_exists($index, $args)) {
                    throw new Fail($message);
                }
                return $args[$index];
            };
            switch ($argument) {
                case '--help':
                case '-h':
                    return Process::printHelp('init') ? 0 : Process::run([Paths::binary(), 'help', 'init']);
                case '--template':
                    $options->template = Options::parseTemplate($value('--template requires raw, api, web, laravel, desktop, native, native-ui, or product'));
                    break;
                case '--socket':
                    $options->socket = true;
                    break;
                case '--no-install':
                    $options->install = false;
                    break;
                case '--no-interaction':
                    $options->interaction = false;
                    break;
                case '--application-id':
                    $options->applicationId = $value('--application-id requires a value');
                    break;
                case '--name':
                    $options->applicationName = $value('--name requires a value');
                    break;
                case '--starter':
                    $options->starter = Options::parseStarter($value('--starter requires a preset'));
                    break;
                case '--platform':
                    $options->platforms = Options::parsePlatforms($value('--platform requires android, ios, android-tv, or all'));
                    break;
                default:
                    if (str_starts_with($argument, '-')) {
                        throw new Fail("unknown init option: {$argument}");
                    }
                    if ($positional) {
                        throw new Fail('init accepts at most one project directory');
                    }
                    $options->directory = $argument;
                    $positional = true;
            }
        }
        return $this->init($options, $io);
    }

    private function init(Options $options, Io $io): int
    {
        $interactive = $options->interaction && $io->stdinInteractive();
        if ($options->template === null) {
            [$options->template, $options->socket] = $interactive
                ? $this->chooseTemplate($io)
                : [Options::API, $options->socket];
        }
        $template = $options->template;
        // Only the official UI builds a starter (the product's native app is one); anywhere
        // else the choice would be dropped without a word.
        if ($options->starter !== null && !Options::usesStarter($template)) {
            throw new Fail('--starter applies to --template native-ui or product');
        }
        if (in_array($template, [Options::MOBILE, Options::MOBILE_UI, Options::PRODUCT], true)) {
            $this->configureMobile($options, $interactive, $io);
        }
        if (in_array($template, [Options::DESKTOP, Options::MOBILE, Options::MOBILE_UI, Options::PRODUCT], true) && $options->socket) {
            throw new Fail('the desktop and mobile presets do not use --socket; they expose their own native event systems');
        }
        if ($template === Options::WEB && $options->socket) {
            throw new Fail('the web preset does not use --socket; add pushinbr/pam-socket to it with Composer');
        }
        $directory = $options->directory;
        if ($template === Options::LARAVEL) {
            if (file_exists($directory) && !self::isEmpty($directory)) {
                throw new Fail("{$directory} is not empty");
            }
            Scaffold::laravel($directory, $options);
            $this->printSuccess($io, $options);
            return 0;
        }
        if (file_exists($directory) && !self::onlyVersionControl($directory)) {
            throw new Fail("{$directory} is not empty");
        }
        $created = !file_exists($directory);
        Paths::mkdir($directory);
        try {
            $this->scaffold($options, $io);
        } catch (Fail $error) {
            // A half-written project would make the retry fail with "not empty".
            if ($created) {
                try {
                    Paths::remove($directory);
                } catch (Fail) {
                    throw $error;
                }
                throw new Fail("{$error->getMessage()}; the partial project {$directory} was removed, so the same command can be run again", $error->kind);
            }
            throw $error;
        }
        $this->printSuccess($io, $options);
        return 0;
    }

    private function scaffold(Options $options, Io $io): void
    {
        $directory = $options->directory;
        match ($options->template) {
            Options::RAW => Scaffold::raw($directory, $options->socket),
            Options::DESKTOP => Scaffold::desktop($directory, $options->applicationName),
            Options::PRODUCT => Scaffold::product($directory, $options),
            Options::MOBILE, Options::MOBILE_UI => Scaffold::mobile($directory, $options->template === Options::MOBILE_UI, $options),
            Options::WEB => Scaffold::web($directory),
            default => Scaffold::api($directory, $options->socket),
        };
        Scaffold::writeProjectManifest($directory, $options->template, $options);
        Scaffold::agentGuide($directory, $options->template);
        if (!$options->install) {
            return;
        }
        if ($options->template === Options::PRODUCT) {
            foreach (['apps/server', 'apps/native', 'apps/desktop'] as $application) {
                Scaffold::composer(Paths::join($directory, $application), ['install', '--no-interaction']);
            }
        } elseif (is_file(Paths::join($directory, 'composer.json'))) {
            Scaffold::composer($directory, ['install', '--no-interaction']);
        }
        if ($options->template === Options::WEB) {
            Scaffold::migrate($directory);
        }
        if ($options->template === Options::MOBILE_UI) {
            Scaffold::copyNativeUiFonts($directory);
        }
        if (in_array($options->template, [Options::MOBILE, Options::MOBILE_UI, Options::PRODUCT], true)) {
            $native = $options->template === Options::PRODUCT ? Paths::join($directory, 'apps/native') : $directory;
            $status = Scaffold::formatNativeSources($native);
            // The project is complete without it: only `pam lint` would report
            // the layout, so a formatter failure must not remove the project.
            if ($status !== null && $status !== 0) {
                $io->errLine($io->warning("pam init: `pam format src` exited with status {$status} in {$native}; run it there before `pam lint`", true));
            }
        }
        if ($options->template === Options::DESKTOP) {
            Scaffold::desktopInit($directory, $options);
        }
    }

    /** @return array{0: string, 1: bool} */
    private function chooseTemplate(Io $io): array
    {
        $io->line($io->brand('PAM / NEW PROJECT'));
        $io->line($io->rule());
        $io->line($io->muted("Select the runtime profile that matches what you are shipping.\n"));
        $presets = [
            ['01', 'Raw runtime', 'Minimal PHP + Embed SAPI'],
            ['02', 'API', 'HTTP application starter · recommended'],
            ['03', 'HTTP + Socket', 'HTTP and realtime events'],
            ['04', 'Laravel', 'Laravel optimized for Pam'],
            ['05', 'Laravel + Socket', 'Laravel with realtime events'],
            ['06', 'Desktop', 'PAM Desktop 2, native widgets + PHP'],
            ['07', 'Native · Core', 'Pure PAM Native primitives'],
            ['08', 'Native · Official UI', 'PAM Native UI design system · recommended for apps'],
            ['09', 'Product workspace', 'Server + Native + Desktop + shared PHP contracts'],
            ['10', 'Web', 'Server-rendered pages with login, sessions and CSRF'],
        ];
        foreach ($presets as [$code, $title, $summary]) {
            $io->line(sprintf('  %s  %s %s', $io->accent($code), $io->heading(self::pad($title, 25)), $io->muted($summary)));
        }
        $answer = trim($io->ask("\n" . $io->command('Choose a preset [02] ›') . ' ') ?? '');
        return match ($answer) {
            '', '2' => [Options::API, false],
            '1' => [Options::RAW, false],
            '3' => [Options::API, true],
            '4' => [Options::LARAVEL, false],
            '5' => [Options::LARAVEL, true],
            '6' => [Options::DESKTOP, false],
            '7' => [Options::MOBILE, false],
            '8' => [Options::MOBILE_UI, false],
            '9' => [Options::PRODUCT, false],
            '10' => [Options::WEB, false],
            default => throw new Fail('invalid init preset ' . Text::debug($answer)),
        };
    }

    private function configureMobile(Options $options, bool $interactive, Io $io): void
    {
        $defaultName = str_replace(['-', '_'], ' ', Options::fileName($options->directory) ?? 'PAM App');
        if ($options->applicationName === null) {
            $options->applicationName = $interactive ? self::prompt($io, 'Application name', $defaultName) : $defaultName;
        }
        if ($options->applicationId === null) {
            $slug = '';
            foreach (mb_str_split(strtolower($defaultName), 1, 'UTF-8') as $character) {
                $slug .= strlen($character) === 1 && ctype_alnum($character) ? $character : '_';
            }
            $slug = trim($slug, '_');
            if (preg_match('/^[a-z]/', $slug) !== 1) {
                $slug = "project_{$slug}";
            }
            $defaultId = "app.pam.{$slug}";
            $options->applicationId = $interactive ? self::prompt($io, 'Application ID', $defaultId) : $defaultId;
        }
        if (!Options::validApplicationId($options->applicationId)) {
            throw new Fail('application ID must contain at least two dot-separated lowercase identifier segments');
        }
        if ($options->starter === null && Options::usesStarter($options->template)) {
            if ($interactive) {
                $choice = self::prompt($io, 'Starter: 1 Blank, 2 Tabs, 3 Auth, 4 E-commerce, 5 Chat, 6 Showcase', '1');
                if (!in_array($choice, ['1', '2', '3', '4', '5', '6'], true)) {
                    throw new Fail('invalid mobile starter choice ' . Text::debug($choice));
                }
                $options->starter = (int) $choice;
            } else {
                $options->starter = 1;
            }
        }
        if ($options->platforms === []) {
            $options->platforms = $interactive
                ? Options::parsePlatforms(self::prompt($io, 'Platforms: android, ios, android-tv (comma separated), or all', 'all'))
                : [Options::ANDROID, Options::IOS];
        }
    }

    private static function prompt(Io $io, string $label, string $default): string
    {
        $value = trim($io->ask("{$label} [{$default}] › ") ?? '');
        return $value === '' ? $default : $value;
    }

    private function printSuccess(Io $io, Options $options): void
    {
        $template = $options->template;
        $preset = match ($template) {
            Options::RAW => $options->socket ? 'raw + Socket' : 'raw',
            Options::API => $options->socket ? 'API + Socket' : 'API',
            Options::WEB => 'Web · login',
            Options::LARAVEL => $options->socket ? 'Laravel + Socket' : 'Laravel',
            Options::DESKTOP => 'Desktop',
            Options::MOBILE => 'Mobile · Core',
            Options::MOBILE_UI => 'Mobile · Official UI',
            default => 'Product · Server + Native + Desktop',
        };
        $directory = $options->directory;
        // Without --no-install every step below already ran; with it, "Next"
        // lists the ones left, in order, so that it can be pasted as is.
        $install = $options->install ? '' : 'pam composer install && ';
        $native = $template === Options::MOBILE || $template === Options::MOBILE_UI;
        $next = match (true) {
            $template === Options::PRODUCT => "cd {$directory} && read README.md",
            $template === Options::DESKTOP && $options->install => "cd {$directory} && pam desktop dev",
            $template === Options::DESKTOP => "cd {$directory} && pam composer install && pam desktop init && pam desktop dev",
            // `pam format src` lays out src/Hello.pam for the application name.
            $native && $options->install => "cd {$directory} && pam dev .",
            $native => "cd {$directory} && pam composer install && pam format src && pam dev .",
            $template === Options::LARAVEL && $options->install => "cd {$directory} && pam dev pam.php",
            // create-project ran with --no-scripts: no APP_KEY, no SQLite database, no migrations.
            $template === Options::LARAVEL => "cd {$directory} && pam composer install && pam composer run-script post-create-project-cmd && pam dev pam.php",
            $template === Options::WEB && $options->install => "cd {$directory} && pam dev index.php",
            $template === Options::WEB => "cd {$directory} && pam composer install && pam exec bin/migrate && pam dev index.php",
            $template === Options::RAW => "cd {$directory} && pam dev index.php",
            default => "cd {$directory} && {$install}pam dev index.php",
        };
        $io->line();
        $io->line($io->success('● PROJECT ONLINE'));
        $io->line($io->rule());
        $io->line('  ' . $io->muted(self::pad('Preset', 12)) . ' ' . $io->heading($preset));
        $io->line('  ' . $io->muted(self::pad('Directory', 12)) . ' ' . $directory);
        $io->line('  ' . $io->muted(self::pad('Next', 12)) . ' ' . $io->command($next));
    }

    /** Rust `{:<N}` (pads by characters, not bytes). */
    private static function pad(string $value, int $width): string
    {
        return $value . str_repeat(' ', max(0, $width - mb_strlen($value, 'UTF-8')));
    }

    private static function isEmpty(string $directory): bool
    {
        $entries = @scandir($directory);
        if ($entries === false) {
            throw new Fail(Paths::lastError());
        }
        return count($entries) <= 2;
    }

    /** Empty, or holding only `.git` (a new repository, or the file of a worktree). */
    private static function onlyVersionControl(string $directory): bool
    {
        $entries = @scandir($directory);
        if ($entries === false) {
            throw new Fail(Paths::lastError());
        }
        return array_diff($entries, ['.', '..', '.git']) === [];
    }
}
