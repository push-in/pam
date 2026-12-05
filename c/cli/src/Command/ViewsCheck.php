<?php

declare(strict_types=1);

namespace Pam\Cli\Command;

use Pam\Cli\Command;
use Pam\Cli\Io;
use Pam\Cli\Composer;
use Pam\Cli\Ship\Runtime;

/** `pam views:check [paths...]`: compiles every Nimbus view with the checker of pushinbr/nimbus-view (or pushinbr/nimbus 0.3 to 0.7). */
final class ViewsCheck implements Command
{
    public static function names(): array
    {
        return ['views:check'];
    }

    public function run(array $args, Io $io): int
    {
        if (in_array($args[0] ?? null, ['--help', '-h'], true)) {
            return Runtime::focusedHelp('views:check');
        }
        $project = Composer::discover('.') ?? throw Runtime::fail('no composer.json found from .');
        // Nimbus 0.8 moved the views to pushinbr/nimbus-view; 0.3 to 0.7 ship them in the core.
        $checker = null;
        foreach (['pushinbr/nimbus-view/bin/nimbus-views', 'pushinbr/nimbus/bin/nimbus-views'] as $relative) {
            if (is_file($project['vendor'] . '/' . $relative)) {
                $checker = $project['vendor'] . '/' . $relative;
                break;
            }
        }
        if ($checker === null) {
            throw Runtime::fail("{$project['vendor']}/pushinbr/nimbus-view/bin/nimbus-views is missing; views:check needs pushinbr/nimbus-view (Nimbus 0.8 or newer) installed with `pam composer require pushinbr/nimbus-view`");
        }
        if (!@chdir($project['root'])) {
            throw Runtime::fail("cannot enter Composer project {$project['root']}: " . Runtime::osError($project['root']));
        }
        return Runtime::passthru([Runtime::binary(), $checker, 'check', ...$args], $project['root']);
    }
}
