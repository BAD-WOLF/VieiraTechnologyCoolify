<?php

/*
 * Git repositories, servers (smart HTTP with credentials, a real sshd) and the checkout script
 * for the tests of resources/scripts/git-checkout.sh. Everything lives in a temporary directory
 * per test; the repositories are synthetic.
 */

use Illuminate\Support\Facades\File;
use Symfony\Component\Process\Process;

/**
 * A fresh area for one test: a HOME with a Git identity and the repositories root.
 *
 * @return array{dir: string, home: string, root: string}
 */
function gitArea(): array
{
    $dir = sys_get_temp_dir().'/git-checkout-'.bin2hex(random_bytes(6));
    $home = "$dir/home";
    $root = "$dir/repos";
    File::ensureDirectoryExists($home);
    File::ensureDirectoryExists($root);
    file_put_contents("$home/.gitconfig", implode("\n", [
        '[user]', "\tname = Tests", "\temail = tests@example.com",
        '[init]', "\tdefaultBranch = main",
        // Local submodules (file://) in the LFS tests; never in the deployments.
        '[protocol "file"]', "\tallow = always",
        '[advice]', "\tdetachedHead = false",
        '',
    ]));
    $GLOBALS['gitTestAreas'][] = $dir;

    return ['dir' => $dir, 'home' => $home, 'root' => $root];
}

/**
 * @param  array<int, string>  $command
 * @param  array<string, string>  $env
 */
function gitRun(array $area, string $cwd, array $command, array $env = []): string
{
    $process = new Process($command, $cwd, array_merge(['HOME' => $area['home'], 'GIT_TERMINAL_PROMPT' => '0', 'GIT_CONFIG_NOSYSTEM' => '1'], $env));
    $process->setTimeout(120);
    $process->run();
    if (! $process->isSuccessful()) {
        throw new RuntimeException(implode(' ', $command)." failed:\n".$process->getErrorOutput().$process->getOutput());
    }

    return trim($process->getOutput());
}

/**
 * A bare repository at <root>/<name> with one commit of the given files.
 *
 * @param  array<string, string>  $files
 * @param  array<string, string>  $config  for the bare repository (e.g. uploadpack.*)
 */
function gitRepo(array $area, string $name, array $files, array $config = []): string
{
    $bare = "{$area['root']}/$name";
    File::ensureDirectoryExists(dirname($bare));
    gitRun($area, $area['dir'], ['git', 'init', '--quiet', '--bare', $bare]);
    foreach ($config as $key => $value) {
        gitRun($area, $bare, ['git', 'config', $key, $value]);
    }
    gitCommit($area, $name, $files, 'first');

    return $bare;
}

function gitWorkTree(array $area, string $name): string
{
    $work = "{$area['dir']}/work/".str_replace('/', '_', $name);
    if (! is_dir("$work/.git")) {
        File::ensureDirectoryExists(dirname($work));
        gitRun($area, $area['dir'], ['git', 'clone', '--quiet', "{$area['root']}/$name", $work]);
    }

    return $work;
}

/**
 * Commits the files (path => content) on main and pushes; returns the commit.
 *
 * @param  array<string, string>  $files
 */
function gitCommit(array $area, string $name, array $files, string $message = 'change'): string
{
    $work = gitWorkTree($area, $name);
    foreach ($files as $path => $content) {
        File::ensureDirectoryExists(dirname("$work/$path"));
        file_put_contents("$work/$path", $content);
    }
    gitRun($area, $work, ['git', 'add', '-A']);
    gitRun($area, $work, ['git', 'commit', '--quiet', '--allow-empty', '-m', $message]);
    gitRun($area, $work, ['git', 'push', '--quiet', 'origin', 'HEAD:main']);

    return gitRun($area, $work, ['git', 'rev-parse', 'HEAD']);
}

/**
 * Adds a submodule declared with $declaredUrl (what .gitmodules says, any transport) at the
 * commit $commit of the local repository $submodule; returns the commit of the superproject.
 */
function gitSubmodule(array $area, string $superproject, string $path, string $submodule, string $declaredUrl, ?string $commit = null): string
{
    $work = gitWorkTree($area, $superproject);
    gitRun($area, $work, ['git', 'submodule', 'add', '--quiet', "file://{$area['root']}/$submodule", $path]);
    if ($commit) {
        gitRun($area, "$work/$path", ['git', 'fetch', '--quiet', 'origin']);
        gitRun($area, "$work/$path", ['git', 'checkout', '--quiet', $commit]);
        gitRun($area, $work, ['git', 'add', $path]);
    }
    gitRun($area, $work, ['git', 'config', '--file', '.gitmodules', "submodule.$path.url", $declaredUrl]);
    gitRun($area, $work, ['git', 'add', '.gitmodules']);
    gitRun($area, $work, ['git', 'commit', '--quiet', '-m', "submodule $path"]);
    gitRun($area, $work, ['git', 'push', '--quiet', 'origin', 'HEAD:main']);

    return gitRun($area, $work, ['git', 'rev-parse', 'HEAD']);
}

function gitFreePort(): int
{
    $socket = stream_socket_server('tcp://127.0.0.1:0', $errno, $error);
    $port = (int) substr((string) stream_socket_get_name($socket, false), strrpos((string) stream_socket_get_name($socket, false), ':') + 1);
    fclose($socket);

    return $port;
}

/**
 * Smart HTTP server for the repositories root; returns its base URL (http://127.0.0.1:port/).
 *
 * @param  array<string, array<string, mixed>>  $rules  see tests/Fixtures/git/http_server.py
 */
function gitHttpServer(array $area, array $rules = []): string
{
    $portFile = "{$area['dir']}/http.port";
    $rulesFile = "{$area['dir']}/http.rules.json";
    file_put_contents($rulesFile, json_encode((object) $rules));
    $process = new Process(['python3', base_path('tests/Fixtures/git/http_server.py'), $area['root'], $portFile, $rulesFile], null, ['HOME' => $area['home']]);
    $process->setTimeout(null);
    $process->start();
    $GLOBALS['gitTestProcesses'][] = $process;
    for ($i = 0; $i < 100 && ! is_file($portFile); $i++) {
        usleep(50_000);
    }
    if (! is_file($portFile)) {
        throw new RuntimeException('The Git HTTP server did not start: '.$process->getErrorOutput());
    }

    return 'http://127.0.0.1:'.trim((string) file_get_contents($portFile)).'/';
}

/**
 * A real sshd serving the repositories by absolute path. Returns its port, the known_hosts line
 * of its host key, an authorized client key and a key it does not know.
 *
 * @return array{port: int, user: string, host_key: string, key: string, unknown_key: string}
 */
function gitSshServer(array $area, array $extraConfig = []): array
{
    $dir = "{$area['dir']}/sshd";
    File::ensureDirectoryExists($dir);
    chmod($dir, 0700);
    foreach (['host', 'client', 'stranger'] as $name) {
        gitRun($area, $dir, ['ssh-keygen', '-q', '-t', 'ed25519', '-N', '', '-C', $name, '-f', "$dir/$name"]);
    }
    copy("$dir/client.pub", "$dir/authorized_keys");
    $port = gitFreePort();
    $user = trim((string) shell_exec('id -un'));
    file_put_contents("$dir/sshd_config", implode("\n", [
        "Port $port", 'ListenAddress 127.0.0.1', "HostKey $dir/host", "PidFile $dir/sshd.pid",
        "AuthorizedKeysFile $dir/authorized_keys", 'PasswordAuthentication no', 'KbdInteractiveAuthentication no',
        'PubkeyAuthentication yes', 'UsePAM no', 'StrictModes no', 'PermitRootLogin prohibit-password', "AllowUsers $user", ...$extraConfig, '',
    ]));
    // As root, sshd needs its privilege separation directory (a non-root sshd does not use it).
    if (function_exists('posix_getuid') && posix_getuid() === 0 && ! is_dir('/run/sshd')) {
        mkdir('/run/sshd', 0755, true);
    }
    $process = new Process(['/usr/sbin/sshd', '-D', '-e', '-f', "$dir/sshd_config"]);
    $process->setTimeout(null);
    $process->start();
    $GLOBALS['gitTestProcesses'][] = $process;
    for ($i = 0; $i < 100; $i++) {
        $socket = @fsockopen('127.0.0.1', $port, $errno, $error, 0.1);
        if ($socket) {
            fclose($socket);
            break;
        }
        usleep(50_000);
    }
    [$type, $key] = explode(' ', trim((string) file_get_contents("$dir/host.pub")));

    return ['port' => $port, 'user' => $user, 'host_key' => "[127.0.0.1]:$port $type $key", 'key' => "$dir/client", 'unknown_key' => "$dir/stranger"];
}

/**
 * Runs the checkout script into $destination; returns [exit code, stdout, stderr].
 *
 * @param  array<string, string>  $env  GC_* settings
 * @return array{0: int, 1: string, 2: string}
 */
function gitCheckout(array $area, string $destination, array $env, bool $wait = true): array|Process
{
    $env = array_merge([
        'HOME' => $area['home'],
        'GIT_CONFIG_NOSYSTEM' => '1',
        'GC_KNOWN_HOSTS' => "{$area['dir']}/trusted_known_hosts",
        'GC_PINNED_HOSTS' => "{$area['dir']}/pinned_known_hosts",
        'GC_RETRY_DELAY' => '0',
    ], $env);
    if (! is_file($env['GC_PINNED_HOSTS'])) {
        touch($env['GC_PINNED_HOSTS']);
    }
    $process = new Process(['bash', base_path('resources/scripts/git-checkout.sh'), $destination], $area['dir'], $env);
    $process->setTimeout(300);
    if (! $wait) {
        $process->start();

        return $process;
    }
    $process->run();

    return [$process->getExitCode(), $process->getOutput(), $process->getErrorOutput()];
}

/**
 * Runs the checkout script in --resolve mode.
 *
 * @param  array<string, string>  $env
 * @return array{0: int, 1: string, 2: string}
 */
function gitResolve(array $area, string $reference, array $env): array
{
    $process = new Process(['bash', base_path('resources/scripts/git-checkout.sh'), '--resolve'], null, [
        'GC_RESOLVE' => $reference,
        'HOME' => $area['home'], 'GIT_CONFIG_NOSYSTEM' => '1', 'TMPDIR' => $area['dir'],
        'GC_KNOWN_HOSTS' => "{$area['dir']}/trusted_known_hosts", 'GC_PINNED_HOSTS' => "{$area['dir']}/pinned_known_hosts",
        'GC_RETRY_DELAY' => '0', ...$env,
    ]);
    $process->setTimeout(120)->run();

    return [$process->getExitCode(), $process->getOutput(), $process->getErrorOutput()];
}

/**
 * Stops the servers and removes the areas of the test.
 */
function gitCleanUp(): void
{
    foreach ($GLOBALS['gitTestProcesses'] ?? [] as $process) {
        $process->stop(1);
    }
    foreach ($GLOBALS['gitTestAreas'] ?? [] as $dir) {
        File::deleteDirectory($dir);
    }
    $GLOBALS['gitTestProcesses'] = [];
    $GLOBALS['gitTestAreas'] = [];
}

function gitRequire(string ...$binaries): void
{
    foreach ($binaries as $binary) {
        if (! is_executable($binary) && trim((string) shell_exec('command -v '.escapeshellarg($binary).' 2>/dev/null')) === '') {
            test()->markTestSkipped("$binary is not installed.");
        }
    }
}
