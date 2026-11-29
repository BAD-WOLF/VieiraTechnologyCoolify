<?php

use App\Models\Server;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

function shouldChangeOwnership(string $path): bool
{
    $path = trim($path);

    $systemPaths = ['/var', '/etc', '/usr', '/opt', '/sys', '/proc', '/dev', '/bin', '/sbin', '/lib', '/lib64', '/boot', '/root', '/home', '/media', '/mnt', '/srv', '/run'];

    foreach ($systemPaths as $systemPath) {
        if ($path === $systemPath || Str::startsWith($path, $systemPath.'/')) {
            return false;
        }
    }

    $isCoolifyPath = Str::startsWith($path, '/data/coolify') || Str::startsWith($path, '/tmp/coolify');

    return $isCoolifyPath;
}
function parseCommandsByLineForSudo(Collection $commands, Server $server): array
{
    $commands = $commands->map(function ($line) {
        if (
            ! str(trim($line))->startsWith([
                'cd',
                'command',
                'echo',
                'true',
                'if',
                'fi',
            ])
        ) {
            return "sudo $line";
        }

        if (str(trim($line))->startsWith('if')) {
            return str_replace('if', 'if sudo', $line);
        }

        return $line;
    });

    $commands = $commands->map(function ($line) use ($server) {
        if (Str::startsWith($line, 'sudo mkdir -p')) {
            $path = trim(Str::after($line, 'sudo mkdir -p'));
            if (shouldChangeOwnership($path)) {
                return "$line && sudo chown -R $server->user:$server->user $path && sudo chmod -R o-rwx $path";
            }

            return $line;
        }

        return $line;
    });

    $commands = $commands->map(fn ($line) => sudoAfterShellOperators($line, ['$(' => '$(sudo ', '||' => '|| sudo', '&&' => '&& sudo', ' | ' => ' | sudo ']));

    return $commands->toArray();
}

/**
 * Writes the replacement of each operator of $line that the shell of the server runs: outside
 * quotes, and a command substitution ($( or `) also inside double quotes, as the shell does.
 * What quotes hold is an argument, such as the script a container runs (docker exec c bash -c
 * '...'): sudo there would run in the container, which has none.
 *
 * @param  array<string, string>  $replacements  operator => replacement, tried in this order
 */
function sudoAfterShellOperators(string $line, array $replacements): string
{
    $result = '';
    // Where the scan is: a command ('' at the top, '$(' or '(' inside one, '`'), or a quote.
    $stack = [''];
    $length = strlen($line);
    for ($i = 0; $i < $length; $i++) {
        $char = $line[$i];
        $context = end($stack);
        if ($context === "'") {
            if ($char === "'") {
                array_pop($stack);
            }
            $result .= $char;

            continue;
        }
        if ($char === '\\' && $i + 1 < $length) {
            $result .= $char.$line[$i + 1];
            $i++;

            continue;
        }
        if (($context === '"' && $char === '"') || ($context === '`' && $char === '`') || (in_array($context, ['$(', '('], true) && $char === ')')) {
            array_pop($stack);
            $result .= $char;

            continue;
        }
        if (substr($line, $i, 2) === '$(' || $char === '`') {
            $operator = $char === '`' ? '`' : '$(';
            $stack[] = $operator;
            $result .= $replacements[$operator] ?? $operator;
            $i += strlen($operator) - 1;

            continue;
        }
        if ($context === '"') {
            $result .= $char;

            continue;
        }
        if ($char === "'" || $char === '"' || $char === '(') {
            $stack[] = $char;
            $result .= $char;

            continue;
        }
        foreach ($replacements as $operator => $replacement) {
            if ($operator !== '$(' && $operator !== '`' && substr($line, $i, strlen($operator)) === $operator) {
                $result .= $replacement;
                $i += strlen($operator) - 1;

                continue 2;
            }
        }
        $result .= $char;
    }

    return $result;
}
function parseLineForSudo(string $command, Server $server): string
{
    if (! str($command)->startSwith('cd') && ! str($command)->startSwith('command')) {
        $command = "sudo $command";
    }
    if (Str::startsWith($command, 'sudo mkdir -p')) {
        $path = trim(Str::after($command, 'sudo mkdir -p'));
        if (shouldChangeOwnership($path)) {
            $command = "$command && sudo chown -R $server->user:$server->user $path && sudo chmod -R o-rwx $path";
        }
    }

    return sudoAfterShellOperators($command, ['$(' => '$(sudo ', '`' => '`sudo ', '||' => '|| sudo ', '&&' => '&& sudo ']);
}
