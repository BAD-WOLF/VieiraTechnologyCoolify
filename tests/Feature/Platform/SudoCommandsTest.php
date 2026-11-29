<?php

/*
 * On a server reached as another user than root, Coolify puts sudo before the commands the shell
 * of the server runs (bootstrap/helpers/sudo.php). What quotes hold is an argument, such as the
 * script a container runs: it never gets sudo, which a container does not have.
 */

use App\Models\Server;
use App\Services\Platform\ComposerDiagnosis;
use App\Services\Platform\GitCheckout;
use App\Services\Platform\RepositoryFiles;
use Illuminate\Support\Facades\File;
use Symfony\Component\Process\Process;

afterEach(function () {
    foreach ($GLOBALS['sudoCommandAreas'] ?? [] as $directory) {
        File::deleteDirectory($directory);
    }
    $GLOBALS['sudoCommandAreas'] = [];
});

function nonRootServer(): Server
{
    return (new Server)->forceFill(['user' => 'deploy']);
}

it('puts sudo where the shell of the server runs a command, as it always did', function (string $line, string $expected) {
    expect(parseCommandsByLineForSudo(collect([$line]), nonRootServer()))->toBe([$expected]);
})->with([
    'a command' => ['docker ps', 'sudo docker ps'],
    'a pipe' => ['docker exec c env | grep POSTGRES_', 'sudo docker exec c env | sudo grep POSTGRES_'],
    'and, or' => ['command -v docker && docker version || true', 'command -v docker && sudo docker version || sudo true'],
    'a substitution' => ['docker inspect $(docker ps -q)', 'sudo docker inspect $(sudo docker ps -q)'],
    'if' => ['if [ -f /x ]; then cat /x; fi', 'if sudo [ -f /x ]; then cat /x; fi'],
    'a text to a file' => ["echo 'YWJj' | base64 -d | tee /x > /dev/null", "echo 'YWJj' | sudo base64 -d | sudo tee /x > /dev/null"],
    'a directory of Coolify' => ['mkdir -p /data/coolify/applications/x', 'sudo mkdir -p /data/coolify/applications/x && sudo sudo chown -R deploy:deploy /data/coolify/applications/x && sudo sudo chmod -R o-rwx /data/coolify/applications/x'],
    'arithmetic' => ['echo $((1+2))', 'echo $(sudo (1+2))'],
]);

it('never puts sudo in what quotes hold', function (string $line, string $expected) {
    expect(parseCommandsByLineForSudo(collect([$line]), nonRootServer()))->toBe([$expected]);
})->with([
    'the script of a container' => [
        "docker exec 'c' bash -c 'set -o pipefail; base64 < /x | tr -d \"\\n\" && true || exit 1; echo \$(date)'",
        "sudo docker exec 'c' bash -c 'set -o pipefail; base64 < /x | tr -d \"\\n\" && true || exit 1; echo \$(date)'",
    ],
    'a text in double quotes' => ['echo "a && b || c | d" > /x', 'echo "a && b || c | d" > /x'],
    // The shell of the server runs a substitution, also inside double quotes.
    'a substitution in double quotes' => ['echo "$(docker ps -q || true)"', 'echo "$(sudo docker ps -q || sudo true)"'],
    'quotes in a substitution' => ["docker rm \$(docker ps -q --filter 'label=a && b') || true", "sudo docker rm \$(sudo docker ps -q --filter 'label=a && b') || sudo true"],
    'a subshell in a substitution' => ['x=$( (cd /x && ls) || true )', 'sudo x=$(sudo  (cd /x && sudo ls) || sudo true )'],
    'escaped operators' => ['echo a \\&\\& b \\| c', 'echo a \\&\\& b \\| c'],
    'an escaped quote' => ["echo it\\'s && docker ps", "echo it\\'s && sudo docker ps"],
    'what follows the script of a container' => ["docker exec 'c' bash -c 'a && b' && docker rm -f 'c'", "sudo docker exec 'c' bash -c 'a && b' && sudo docker rm -f 'c'"],
]);

it('puts sudo where the shell of the server runs a command of a deployment, and never in quotes', function (string $line, string $expected) {
    expect(parseLineForSudo($line, nonRootServer()))->toBe($expected);
})->with([
    'a command' => ['docker ps', 'sudo docker ps'],
    'and, or' => ['test -f /x && cat /x || true', 'sudo test -f /x && sudo  cat /x || sudo  true'],
    // Only where the substitution starts (the closing ` got a sudo of its own before).
    'backticks' => ['echo `date` > /x', 'sudo echo `sudo date` > /x'],
    'the script of a container' => ["docker run --rm 'img' bash -c 'a && b || c'", "sudo docker run --rm 'img' bash -c 'a && b || c'"],
]);

/**
 * A server reached as another user: its sudo runs the command (and notes it), and its docker runs
 * the script of "docker exec" where a container would, without sudo, and "docker run -v
 * <directory>:/repo --entrypoint rm" with /repo as that directory.
 *
 * @return array{area: string, run: Closure(list<string>): Process}
 */
function nonRootHost(): array
{
    $area = sys_get_temp_dir().'/sudo-commands-'.bin2hex(random_bytes(6));
    $GLOBALS['sudoCommandAreas'][] = $area;
    foreach (['bin', 'container-bin'] as $directory) {
        File::ensureDirectoryExists("$area/$directory");
    }
    $scripts = [
        'bin/sudo' => "#!/usr/bin/env bash\nprintf '%s\\n' \"\$1\" >>\"\$(dirname \"\$0\")/../sudo.log\"\nexec \"\$@\"\n",
        'container-bin/sudo' => "#!/bin/sh\necho 'sudo: not found (in the container)' >&2\nexit 127\n",
        'bin/docker' => <<<'SH'
            #!/usr/bin/env bash
            here=$(cd "$(dirname "$0")/.." && pwd)
            case "$1" in
            exec)
                shift 2
                exec env -i PATH="$here/container-bin:/usr/local/bin:/usr/bin:/bin" "$@"
                ;;
            run)
                [ "$2 $3 $4 $5" = '--rm --network none -v' ] && [ "$7 $8" = '--entrypoint rm' ] || exit 2
                source=${6%:/repo}
                shift 9
                args=()
                for argument in "$@"; do args+=("${argument/#\/repo\//$source/}"); done
                exec rm "${args[@]}"
                ;;
            esac
            exit 2
            SH,
    ];
    foreach ($scripts as $path => $content) {
        file_put_contents("$area/$path", $content);
        chmod("$area/$path", 0755);
    }

    return ['area' => $area, 'run' => function (array $commands) use ($area): Process {
        // As instant_remote_process sends them: one script read by bash -se on the server.
        $process = new Process(['bash', '-se'], null, ['PATH' => "$area/bin:".getenv('PATH')], implode("\n", parseCommandsByLineForSudo(collect($commands), nonRootServer())));
        $process->run();

        return $process;
    }];
}

it('runs the commands of the platform on a server reached as another user than root', function () {
    ['area' => $area, 'run' => $run] = nonRootHost();
    File::ensureDirectoryExists("$area/checkout/src");
    file_put_contents("$area/checkout/composer.json", '{"require": {"php": ">=8.1"}}');

    // A file of the checkout, read from the container (base64 < file | tr).
    $read = $run([GitCheckout::readCommand('helper', "$area/checkout/composer.json")]);
    // Which paths are in the checkout (cd || exit; [ -e ] || [ -L ]).
    $present = $run([RepositoryFiles::presentCommand('helper', "$area/checkout", ['composer.json', 'src', 'missing'])]);
    // What a container runs: PHP, its extensions, Composer.
    $check = $run(['docker exec '.escapeshellarg('php-1').' sh -c '.escapeshellarg(ComposerDiagnosis::containerCheckScript()).' sh '.escapeshellarg("$area/checkout/vendor/autoload.php")]);

    expect($read->getExitCode())->toBe(0, $read->getErrorOutput())
        ->and(base64_decode(trim($read->getOutput())))->toBe('{"require": {"php": ">=8.1"}}')
        ->and($present->getExitCode())->toBe(0, $present->getErrorOutput())
        ->and(explode("\n", trim($present->getOutput())))->toBe(['composer.json', 'src'])
        ->and($check->getExitCode())->toBe(0, $check->getErrorOutput())
        ->and(ComposerDiagnosis::parseContainerCheck($check->getOutput())['runs_php'])->toBeTrue()
        // sudo ran the docker CLI on the server, and nothing in the containers.
        ->and(array_unique(file("$area/sudo.log", FILE_IGNORE_NEW_LINES)))->toBe(['docker']);
});

it('removes what a preview left on a server reached as another user than root', function () {
    ['area' => $area, 'run' => $run] = nonRootHost();
    $directory = "$area/applications/app";
    foreach (["$directory-pr-7/.env", "$directory/public-pr-7/index.php", "$directory/public/index.php"] as $file) {
        File::ensureDirectoryExists(dirname($file));
        file_put_contents($file, 'x');
    }

    $process = $run(RepositoryFiles::removeCommands($directory, ['directory' => "$directory-pr-7", 'paths' => ['public-pr-7']], 'helper:1'));

    expect($process->getExitCode())->toBe(0, $process->getErrorOutput())
        ->and(file_exists("$directory-pr-7"))->toBeFalse()
        ->and(file_exists("$directory/public-pr-7"))->toBeFalse()
        ->and(file_exists("$directory/public/index.php"))->toBeTrue()
        ->and(file("$area/sudo.log", FILE_IGNORE_NEW_LINES))->toBe(['rm', 'test', 'docker']);
});
