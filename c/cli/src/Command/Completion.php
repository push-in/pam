<?php

declare(strict_types=1);

namespace Pam\Cli\Command;

use Pam\Cli\Catalog;
use Pam\Cli\Command;
use Pam\Cli\Fail;
use Pam\Cli\Io;

/** `pam completion <shell>` (port of catalog::completion). */
final class Completion implements Command
{
    public static function names(): array
    {
        return ['completion'];
    }

    public function run(array $args, Io $io): int
    {
        if ($args === []) {
            throw new Fail('completion requires bash, zsh, fish, or powershell');
        }
        if (count($args) > 1) {
            throw new Fail('completion accepts one shell');
        }
        $io->out(self::script($args[0]));
        return 0;
    }

    public static function script(string $shell): string
    {
        $joined = implode(' ', Catalog::names());
        return match ($shell) {
            'bash' => "_pam() { local commands='{$joined}'; local project_commands; project_commands=\$(pam commands --names 2>/dev/null); COMPREPLY=(\$(compgen -W \"\$commands \$project_commands\" -- \"\${COMP_WORDS[1]}\")); }\ncomplete -F _pam pam\n",
            'zsh' => "#compdef pam\nlocal -a pam_commands\npam_commands=({$joined} \${(f)\"\$(pam commands --names 2>/dev/null)\"})\n_arguments '1:command:(\$pam_commands)' '*::argument:->args'\n",
            'fish' => "complete -c pam -n '__fish_use_subcommand' -a '{$joined}'\ncomplete -c pam -n '__fish_use_subcommand' -a '(pam commands --names 2>/dev/null)'\n",
            'powershell', 'pwsh' => "Register-ArgumentCompleter -Native -CommandName pam -ScriptBlock { param(\$wordToComplete) \$commands = @('{$joined}'.Split(' ')) + @(pam commands --names 2>\$null); \$commands | Where-Object { \$_ -like \"\$wordToComplete*\" } }\n",
            default => throw new Fail('completion requires bash, zsh, fish, or powershell'),
        };
    }
}
