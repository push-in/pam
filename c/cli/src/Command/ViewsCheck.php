<?php

declare(strict_types=1);

namespace Pam\Cli\Command;

use Pam\Cli\Command;
use Pam\Cli\Io;
use Pam\Cli\Ship\Composer;
use Pam\Cli\Ship\Runtime;

/** `pam views:check [paths...]`: compiles every Nimbus view with pushinbr/nimbus's checker. */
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
        $checker = $project['vendor'] . '/pushinbr/nimbus/bin/nimbus-views';
        if (!is_file($checker)) {
            throw Runtime::fail("{$checker} is missing; views:check needs pushinbr/nimbus 0.3 or newer installed with `pam composer install`");
        }
        if (!@chdir($project['root'])) {
            throw Runtime::fail("cannot enter Composer project {$project['root']}: " . Runtime::osError($project['root']));
        }
        return Runtime::passthru([Runtime::executable(), $checker, 'check', ...$args], $project['root']);
    }
}
