<?php

/*
 * resources/scripts/git-checkout.sh against synthetic repositories served over smart HTTP (with
 * credentials, failures and delays) and over a real sshd: commits, submodules of every kind,
 * host keys, credentials, Git LFS, retries, staging, concurrency and interruptions.
 */

use Illuminate\Support\Facades\File;

require_once __DIR__.'/Support/git.php';

beforeEach(fn () => gitRequire('git', 'python3'));
afterEach(fn () => gitCleanUp());

function checkoutFiles(string $dir): array
{
    return collect(File::allFiles($dir, true))
        ->map(fn ($file) => str_replace('\\', '/', $file->getRelativePathname()))
        ->reject(fn ($path) => str_starts_with($path, '.git/'))
        ->sort()->values()->all();
}

function leftovers(string $parent): array
{
    return array_values(array_filter(scandir($parent), fn ($name) => str_starts_with($name, '.checkout.')));
}

it('checks out the commit of the deployment, not the tip of the branch', function () {
    $area = gitArea();
    gitRepo($area, 'owner/app.git', ['index.html' => 'v1'], ['uploadpack.allowReachableSHA1InWant' => 'true']);
    $first = gitRun($area, "{$area['root']}/owner/app.git", ['git', 'rev-parse', 'main']);
    gitCommit($area, 'owner/app.git', ['index.html' => 'v2']);
    $base = gitHttpServer($area);
    $dest = "{$area['dir']}/artifacts/deploy";

    [$exit, $out, $err] = gitCheckout($area, $dest, ['GC_URL' => "{$base}owner/app.git", 'GC_BRANCH' => 'main', 'GC_COMMIT' => $first, 'GC_DEPTH' => '1']);

    expect($exit)->toBe(0, $err)
        ->and(file_get_contents("$dest/index.html"))->toBe('v1')
        ->and(gitRun($area, $dest, ['git', 'rev-parse', 'HEAD']))->toBe($first)
        ->and($out)->toContain("Commit $first")
        ->and(leftovers("{$area['dir']}/artifacts"))->toBe([]);
});

it('fails when the repository does not have the commit, leaving nothing behind', function () {
    $area = gitArea();
    gitRepo($area, 'owner/app.git', ['index.html' => 'v1']);
    $base = gitHttpServer($area);
    $dest = "{$area['dir']}/artifacts/deploy";

    [$exit, , $err] = gitCheckout($area, $dest, ['GC_URL' => "{$base}owner/app.git", 'GC_BRANCH' => 'main', 'GC_COMMIT' => str_repeat('ab', 20), 'GC_DEPTH' => '1']);

    expect($exit)->toBe(1)
        ->and($err)->toContain('Could not check out the repository: Commit '.str_repeat('ab', 20))
        ->and($err)->toContain('not available there')
        ->and(file_exists($dest))->toBeFalse()
        ->and(leftovers("{$area['dir']}/artifacts"))->toBe([]);
});

it('reports a branch that does not exist', function () {
    $area = gitArea();
    gitRepo($area, 'owner/app.git', ['index.html' => 'v1']);
    $base = gitHttpServer($area);

    [$exit, , $err] = gitCheckout($area, "{$area['dir']}/artifacts/deploy", ['GC_URL' => "{$base}owner/app.git", 'GC_BRANCH' => 'nada']);

    expect($exit)->toBe(1)->and($err)->toContain('branch nada')->and($err)->toContain('does not exist there');
});

it('checks out SSH submodules over HTTPS when the source has no key, without touching .gitmodules', function () {
    $area = gitArea();
    gitRepo($area, 'owner/lib.git', ['lib.txt' => 'lib']);
    gitRepo($area, 'other/tools.git', ['tools.txt' => 'tools']);
    gitRepo($area, 'owner/app.git', ['index.html' => 'app']);
    gitSubmodule($area, 'owner/app.git', 'vendor/lib', 'owner/lib.git', 'git@127.0.0.1:owner/lib.git');
    // Another host, and the ssh:// form with a port.
    gitSubmodule($area, 'owner/app.git', 'tools', 'other/tools.git', 'ssh://git@localhost:2222/other/tools.git');
    $gitmodules = gitRun($area, gitWorkTree($area, 'owner/app.git'), ['git', 'show', 'HEAD:.gitmodules']);
    $base = gitHttpServer($area);
    $port = parse_url($base, PHP_URL_PORT);
    $dest = "{$area['dir']}/artifacts/deploy";

    [$exit, $out, $err] = gitCheckout($area, $dest, [
        'GC_URL' => "{$base}owner/app.git", 'GC_BRANCH' => 'main', 'GC_DEPTH' => '1', 'GC_SUBMODULES' => '1',
        'GC_HTTPS_TEMPLATE' => "http://{host}:$port/",
    ]);

    expect($exit)->toBe(0, $err)
        ->and(file_get_contents("$dest/vendor/lib/lib.txt"))->toBe('lib')
        ->and(file_get_contents("$dest/tools/tools.txt"))->toBe('tools')
        ->and(file_get_contents("$dest/.gitmodules"))->toBe($gitmodules."\n")
        ->and(gitRun($area, $dest, ['git', 'status', '--porcelain']))->toBe('')
        ->and(gitRun($area, $dest, ['git', 'config', '--get', 'submodule.vendor/lib.url']))->toBe('git@127.0.0.1:owner/lib.git')
        ->and($out)->toContain('Submodule vendor/lib: ')->and($out)->toContain('Submodule tools: ');
});

it('checks out public and private HTTPS submodules with the token of the source, and never shows it', function () {
    $area = gitArea();
    gitRepo($area, 'owner/private-lib.git', ['secret.txt' => 'private']);
    gitRepo($area, 'owner/public-lib.git', ['public.txt' => 'public']);
    gitRepo($area, 'owner/app.git', ['index.html' => 'app']);
    $base = gitHttpServer($area, [
        'owner/app.git' => ['token' => 'tok3n-of-the-app'],
        'owner/private-lib.git' => ['token' => 'tok3n-of-the-app'],
    ]);
    gitSubmodule($area, 'owner/app.git', 'private', 'owner/private-lib.git', "{$base}owner/private-lib.git");
    gitSubmodule($area, 'owner/app.git', 'public', 'owner/public-lib.git', '../public-lib.git');
    file_put_contents("{$area['dir']}/token", "tok3n-of-the-app\n");
    $dest = "{$area['dir']}/artifacts/deploy";

    [$exit, $out, $err] = gitCheckout($area, $dest, [
        'GC_URL' => "{$base}owner/app.git", 'GC_BRANCH' => 'main', 'GC_SUBMODULES' => '1',
        'GC_MODE' => 'token', 'GC_TOKEN_FILE' => "{$area['dir']}/token", 'GC_TOKEN_BASE' => $base,
    ]);

    $configs = file_get_contents("$dest/.git/config").implode('', array_map('file_get_contents', glob("$dest/.git/modules/*/config")));
    expect($exit)->toBe(0, $err)
        ->and(file_get_contents("$dest/private/secret.txt"))->toBe('private')
        ->and(file_get_contents("$dest/public/public.txt"))->toBe('public')
        ->and($out.$err)->not->toContain('tok3n-of-the-app')
        ->and($configs)->not->toContain('tok3n-of-the-app')
        ->and(file_exists("{$area['dir']}/artifacts/.checkout"))->toBeFalse();
});

it('tells missing credentials, a wrong token and a token without permission apart', function (array $source, string $reason) {
    $area = gitArea();
    gitRepo($area, 'owner/private-lib.git', ['secret.txt' => 'private']);
    gitRepo($area, 'owner/app.git', ['index.html' => 'app']);
    $base = gitHttpServer($area, ['owner/private-lib.git' => ['token' => 'right', 'forbidden_tokens' => ['reader-of-other-repos']]]);
    gitSubmodule($area, 'owner/app.git', 'private', 'owner/private-lib.git', "{$base}owner/private-lib.git");
    if (isset($source['token'])) {
        file_put_contents("{$area['dir']}/token", $source['token']);
        $source = ['GC_MODE' => 'token', 'GC_TOKEN_FILE' => "{$area['dir']}/token", 'GC_TOKEN_BASE' => $base];
    }
    $dest = "{$area['dir']}/artifacts/deploy";

    [$exit, , $err] = gitCheckout($area, $dest, ['GC_URL' => "{$base}owner/app.git", 'GC_BRANCH' => 'main', 'GC_SUBMODULES' => '1', ...$source]);

    expect($exit)->toBe(1)
        ->and($err)->toContain('Submodule private ('.$base.'owner/private-lib.git')
        ->and($err)->toContain($reason)
        ->and($err)->not->toContain('already exists')
        ->and(file_exists($dest))->toBeFalse();
})->with([
    'no credentials' => [[], 'it asks for credentials'],
    'wrong token' => [['token' => 'wrong'], 'its access token was refused'],
    'no permission' => [['token' => 'reader-of-other-repos'], 'may not read it'],
]);

it('reports a submodule whose repository does not exist', function () {
    $area = gitArea();
    gitRepo($area, 'owner/lib.git', ['lib.txt' => 'lib']);
    gitRepo($area, 'owner/app.git', ['index.html' => 'app']);
    $base = gitHttpServer($area);
    gitSubmodule($area, 'owner/app.git', 'lib', 'owner/lib.git', "{$base}owner/gone.git");

    [$exit, , $err] = gitCheckout($area, "{$area['dir']}/artifacts/deploy", ['GC_URL' => "{$base}owner/app.git", 'GC_BRANCH' => 'main', 'GC_SUBMODULES' => '1']);

    expect($exit)->toBe(1)->and($err)->toContain("Submodule lib ({$base}owner/gone.git)")->and($err)->toContain('was not found');
});

it('checks out nested submodules in every level, with relative URLs', function () {
    $area = gitArea();
    gitRepo($area, 'owner/deep.git', ['deep.txt' => 'deep']);
    gitRepo($area, 'owner/middle.git', ['middle.txt' => 'middle']);
    gitSubmodule($area, 'owner/middle.git', 'deep', 'owner/deep.git', '../deep.git');
    gitRepo($area, 'owner/app.git', ['index.html' => 'app']);
    gitSubmodule($area, 'owner/app.git', 'middle', 'owner/middle.git', '../middle.git');
    $base = gitHttpServer($area);
    $dest = "{$area['dir']}/artifacts/deploy";

    [$exit, $out, $err] = gitCheckout($area, $dest, ['GC_URL' => "{$base}owner/app.git", 'GC_BRANCH' => 'main', 'GC_DEPTH' => '1', 'GC_SUBMODULES' => '1']);

    expect($exit)->toBe(0, $err)
        ->and(file_get_contents("$dest/middle/deep/deep.txt"))->toBe('deep')
        ->and($out)->toContain('Submodule middle/deep: ');
});

it('checks out each submodule at the commit its parent records, below the tip of a shallow clone', function (bool $serverAllowsShaFetch) {
    $area = gitArea();
    gitRepo($area, 'owner/lib.git', ['lib.txt' => 'v1'], ['uploadpack.allowReachableSHA1InWant' => $serverAllowsShaFetch ? 'true' : 'false']);
    $recorded = gitRun($area, "{$area['root']}/owner/lib.git", ['git', 'rev-parse', 'main']);
    gitRepo($area, 'owner/app.git', ['index.html' => 'app']);
    gitSubmodule($area, 'owner/app.git', 'lib', 'owner/lib.git', '../lib.git', $recorded);
    gitCommit($area, 'owner/lib.git', ['lib.txt' => 'v2']);
    $base = gitHttpServer($area);
    $dest = "{$area['dir']}/artifacts/deploy";

    [$exit, $out, $err] = gitCheckout($area, $dest, ['GC_URL' => "{$base}owner/app.git", 'GC_BRANCH' => 'main', 'GC_DEPTH' => '1', 'GC_SUBMODULES' => '1']);

    expect($exit)->toBe(0, $err)
        ->and(file_get_contents("$dest/lib/lib.txt"))->toBe('v1')
        ->and($out)->toContain("Submodule lib: $recorded");
})->with(['the server fetches by commit' => [true], 'the server only gives the history' => [false]]);

it('fails when a submodule is pinned to a commit its repository no longer has', function () {
    $area = gitArea();
    gitRepo($area, 'owner/lib.git', ['lib.txt' => 'v1']);
    $lost = gitCommit($area, 'owner/lib.git', ['lib.txt' => 'lost']);
    gitRepo($area, 'owner/app.git', ['index.html' => 'app']);
    gitSubmodule($area, 'owner/app.git', 'lib', 'owner/lib.git', '../lib.git', $lost);
    // The commit is force-pushed away.
    $work = gitWorkTree($area, 'owner/lib.git');
    gitRun($area, $work, ['git', 'reset', '--quiet', '--hard', 'HEAD~1']);
    gitRun($area, $work, ['git', 'push', '--quiet', '--force', 'origin', 'HEAD:main']);
    gitRun($area, "{$area['root']}/owner/lib.git", ['git', 'reflog', 'expire', '--expire=now', '--all']);
    gitRun($area, "{$area['root']}/owner/lib.git", ['git', 'gc', '--quiet', '--prune=now']);
    $base = gitHttpServer($area);

    [$exit, , $err] = gitCheckout($area, "{$area['dir']}/artifacts/deploy", ['GC_URL' => "{$base}owner/app.git", 'GC_BRANCH' => 'main', 'GC_DEPTH' => '1', 'GC_SUBMODULES' => '1']);

    expect($exit)->toBe(1)->and($err)->toContain('Submodule lib')->and($err)->toContain('is not available there');
});

it('skips submodules marked update = none', function () {
    $area = gitArea();
    gitRepo($area, 'owner/lib.git', ['lib.txt' => 'lib']);
    gitRepo($area, 'owner/app.git', ['index.html' => 'app']);
    gitSubmodule($area, 'owner/app.git', 'docs', 'owner/lib.git', '../nowhere.git');
    $work = gitWorkTree($area, 'owner/app.git');
    gitRun($area, $work, ['git', 'config', '--file', '.gitmodules', 'submodule.docs.update', 'none']);
    gitRun($area, $work, ['git', 'commit', '--quiet', '-am', 'skip docs']);
    gitRun($area, $work, ['git', 'push', '--quiet', 'origin', 'HEAD:main']);
    $base = gitHttpServer($area);
    $dest = "{$area['dir']}/artifacts/deploy";

    [$exit, $out, $err] = gitCheckout($area, $dest, ['GC_URL' => "{$base}owner/app.git", 'GC_BRANCH' => 'main', 'GC_SUBMODULES' => '1']);

    expect($exit)->toBe(0, $err)->and($out)->toContain('Submodule docs: skipped (update = none).');
});

it('retries a network failure from a fresh directory', function () {
    $area = gitArea();
    gitRepo($area, 'owner/lib.git', ['lib.txt' => 'lib']);
    gitRepo($area, 'owner/app.git', ['index.html' => 'app']);
    gitSubmodule($area, 'owner/app.git', 'lib', 'owner/lib.git', '../lib.git');
    $base = gitHttpServer($area, ['owner/lib.git' => ['fail' => 2]]);
    $dest = "{$area['dir']}/artifacts/deploy";

    [$exit, $out, $err] = gitCheckout($area, $dest, ['GC_URL' => "{$base}owner/app.git", 'GC_BRANCH' => 'main', 'GC_SUBMODULES' => '1']);

    expect($exit)->toBe(0, $err)
        ->and($out)->toContain('Attempt 1 of 3 failed (network); trying again in 0s from a fresh directory.')
        ->and($out.$err)->not->toContain('already exists')
        ->and(file_get_contents("$dest/lib/lib.txt"))->toBe('lib')
        ->and(leftovers("{$area['dir']}/artifacts"))->toBe([]);
});

it('gives up after the attempts, keeping the first error and the later ones', function () {
    $area = gitArea();
    gitRepo($area, 'owner/lib.git', ['lib.txt' => 'lib']);
    gitRepo($area, 'owner/app.git', ['index.html' => 'app']);
    gitSubmodule($area, 'owner/app.git', 'lib', 'owner/lib.git', '../lib.git');
    $base = gitHttpServer($area, ['owner/lib.git' => ['fail' => 100]]);
    $dest = "{$area['dir']}/artifacts/deploy";

    [$exit, , $err] = gitCheckout($area, $dest, ['GC_URL' => "{$base}owner/app.git", 'GC_BRANCH' => 'main', 'GC_SUBMODULES' => '1']);

    expect($exit)->toBe(1)
        ->and($err)->toContain('Could not check out the repository: Submodule lib')
        ->and($err)->toContain('the connection failed or was interrupted')
        ->and($err)->toContain('attempt 1: Submodule lib')->and($err)->toContain('attempt 3: Submodule lib')
        ->and($err)->not->toContain('already exists')
        ->and(file_exists($dest))->toBeFalse()
        ->and(leftovers("{$area['dir']}/artifacts"))->toBe([]);
});

it('refuses a destination that already has files, and keeps them', function () {
    $area = gitArea();
    gitRepo($area, 'owner/app.git', ['index.html' => 'app']);
    $base = gitHttpServer($area);
    $dest = "{$area['dir']}/artifacts/deploy";
    File::ensureDirectoryExists($dest);
    file_put_contents("$dest/keep.txt", 'other');

    [$exit, , $err] = gitCheckout($area, $dest, ['GC_URL' => "{$base}owner/app.git", 'GC_BRANCH' => 'main']);

    expect($exit)->toBe(1)->and($err)->toContain('already has files that this checkout did not create')
        ->and(file_get_contents("$dest/keep.txt"))->toBe('other')
        ->and(leftovers("{$area['dir']}/artifacts"))->toBe([]);
});

it('keeps concurrent checkouts apart', function () {
    $area = gitArea();
    gitRepo($area, 'owner/one.git', ['name.txt' => 'one']);
    gitRepo($area, 'owner/two.git', ['name.txt' => 'two']);
    $base = gitHttpServer($area, ['owner/one.git' => ['delay' => 1], 'owner/two.git' => ['delay' => 1]]);
    $parent = "{$area['dir']}/artifacts";

    $one = gitCheckout($area, "$parent/one", ['GC_URL' => "{$base}owner/one.git", 'GC_BRANCH' => 'main'], wait: false);
    $two = gitCheckout($area, "$parent/two", ['GC_URL' => "{$base}owner/two.git", 'GC_BRANCH' => 'main'], wait: false);
    $one->wait();
    $two->wait();

    expect($one->getExitCode())->toBe(0, $one->getErrorOutput())->and($two->getExitCode())->toBe(0, $two->getErrorOutput())
        ->and(file_get_contents("$parent/one/name.txt"))->toBe('one')
        ->and(file_get_contents("$parent/two/name.txt"))->toBe('two')
        ->and(leftovers($parent))->toBe([]);
});

it('leaves nothing behind when it is interrupted', function () {
    $area = gitArea();
    gitRepo($area, 'owner/app.git', ['index.html' => 'app']);
    $base = gitHttpServer($area, ['owner/app.git' => ['delay' => 5]]);
    $parent = "{$area['dir']}/artifacts";

    $process = gitCheckout($area, "$parent/deploy", ['GC_URL' => "{$base}owner/app.git", 'GC_BRANCH' => 'main'], wait: false);
    usleep(1_500_000);
    $process->signal(SIGTERM);
    $process->wait();

    expect($process->getExitCode())->toBe(130)
        ->and($process->getErrorOutput())->toContain('Checkout interrupted')
        ->and(file_exists("$parent/deploy"))->toBeFalse()
        ->and(leftovers($parent))->toBe([]);
});

it('downloads the Git LFS objects of the repository and of its submodules', function () {
    gitRequire('git-lfs');
    $area = gitArea();
    gitRepo($area, 'owner/lib.git', ['.gitattributes' => "*.bin filter=lfs diff=lfs merge=lfs -text\n"]);
    gitRepo($area, 'owner/app.git', ['.gitattributes' => "*.bin filter=lfs diff=lfs merge=lfs -text\n"]);
    foreach (['owner/lib.git' => 'lib.bin', 'owner/app.git' => 'app.bin'] as $repo => $file) {
        $work = gitWorkTree($area, $repo);
        gitRun($area, $work, ['git', 'lfs', 'install', '--local']);
        gitCommit($area, $repo, [$file => str_repeat("content of $file\n", 64)]);
    }
    gitSubmodule($area, 'owner/app.git', 'lib', 'owner/lib.git', "file://{$area['root']}/owner/lib.git");
    $url = "file://{$area['root']}/owner/app.git";

    [$exit, $out, $err] = gitCheckout($area, "{$area['dir']}/artifacts/on", ['GC_URL' => $url, 'GC_BRANCH' => 'main', 'GC_SUBMODULES' => '1', 'GC_LFS' => '1']);
    [$offExit, $offOut] = gitCheckout($area, "{$area['dir']}/artifacts/off", ['GC_URL' => $url, 'GC_BRANCH' => 'main', 'GC_SUBMODULES' => '1', 'GC_LFS' => '0']);

    expect($exit)->toBe(0, $err.$out)
        ->and(file_get_contents("{$area['dir']}/artifacts/on/app.bin"))->toBe(str_repeat("content of app.bin\n", 64))
        ->and(file_get_contents("{$area['dir']}/artifacts/on/lib/lib.bin"))->toBe(str_repeat("content of lib.bin\n", 64))
        ->and($offExit)->toBe(0)
        ->and(file_get_contents("{$area['dir']}/artifacts/off/app.bin"))->toStartWith('version https://git-lfs.github.com/spec/v1')
        ->and($offOut)->toContain('Git LFS is off, but');
});

it('checks out SSH submodules with the key of the source and pinned host keys', function () {
    gitRequire('/usr/sbin/sshd', 'ssh-keygen');
    $area = gitArea();
    $ssh = gitSshServer($area);
    $root = $area['root'];
    gitRepo($area, 'owner/lib.git', ['lib.txt' => 'lib']);
    gitRepo($area, 'owner/app.git', ['index.html' => 'app']);
    gitSubmodule($area, 'owner/app.git', 'lib', 'owner/lib.git', "ssh://{$ssh['user']}@127.0.0.1:{$ssh['port']}$root/owner/lib.git");
    file_put_contents("{$area['dir']}/pinned_known_hosts", $ssh['host_key']."\n");
    $dest = "{$area['dir']}/artifacts/deploy";

    [$exit, , $err] = gitCheckout($area, $dest, [
        'GC_URL' => "ssh://{$ssh['user']}@127.0.0.1:{$ssh['port']}$root/owner/app.git", 'GC_BRANCH' => 'main', 'GC_SUBMODULES' => '1',
        'GC_MODE' => 'key', 'GC_KEY_FILE' => $ssh['key'],
    ]);

    expect($exit)->toBe(0, $err)
        ->and(file_get_contents("$dest/lib/lib.txt"))->toBe('lib')
        // Pinned: nothing had to be trusted on first use.
        ->and(trim((string) @file_get_contents("{$area['dir']}/trusted_known_hosts")))->toBe('');
});

it('trusts an unknown SSH host on first use and refuses it when its key changes', function () {
    gitRequire('/usr/sbin/sshd', 'ssh-keygen');
    $area = gitArea();
    $ssh = gitSshServer($area);
    gitRepo($area, 'owner/app.git', ['index.html' => 'app']);
    $env = ['GC_URL' => "ssh://{$ssh['user']}@127.0.0.1:{$ssh['port']}{$area['root']}/owner/app.git", 'GC_BRANCH' => 'main', 'GC_MODE' => 'key', 'GC_KEY_FILE' => $ssh['key']];

    [$firstExit, , $firstErr] = gitCheckout($area, "{$area['dir']}/artifacts/first", $env);
    $trusted = file_get_contents("{$area['dir']}/trusted_known_hosts");
    // Another server answers with the same name.
    [$type, $other] = explode(' ', trim((string) file_get_contents($ssh['unknown_key'].'.pub')));
    file_put_contents("{$area['dir']}/trusted_known_hosts", "[127.0.0.1]:{$ssh['port']} $type $other\n");
    [$changedExit, , $changedErr] = gitCheckout($area, "{$area['dir']}/artifacts/second", $env);

    expect($firstExit)->toBe(0, $firstErr)
        ->and($trusted)->toContain(explode(' ', $ssh['host_key'], 2)[1])
        ->and($changedExit)->toBe(1)
        ->and($changedErr)->toContain('its SSH host key does not match the trusted one')
        ->and(file_exists("{$area['dir']}/artifacts/second"))->toBeFalse();
});

it('reports an SSH key that the server does not accept', function () {
    gitRequire('/usr/sbin/sshd', 'ssh-keygen');
    $area = gitArea();
    $ssh = gitSshServer($area);
    gitRepo($area, 'owner/app.git', ['index.html' => 'app']);
    file_put_contents("{$area['dir']}/pinned_known_hosts", $ssh['host_key']."\n");

    [$exit, , $err] = gitCheckout($area, "{$area['dir']}/artifacts/deploy", [
        'GC_URL' => "ssh://{$ssh['user']}@127.0.0.1:{$ssh['port']}{$area['root']}/owner/app.git", 'GC_BRANCH' => 'main',
        'GC_MODE' => 'key', 'GC_KEY_FILE' => $ssh['unknown_key'],
    ]);

    expect($exit)->toBe(1)->and($err)->toContain('the SSH key of this source was refused');
});

it('mixes SSH submodules with the key and public HTTPS submodules', function () {
    gitRequire('/usr/sbin/sshd', 'ssh-keygen');
    $area = gitArea();
    $ssh = gitSshServer($area);
    $base = gitHttpServer($area);
    gitRepo($area, 'owner/ssh-lib.git', ['ssh.txt' => 'ssh']);
    gitRepo($area, 'owner/http-lib.git', ['http.txt' => 'http']);
    gitRepo($area, 'owner/app.git', ['index.html' => 'app']);
    gitSubmodule($area, 'owner/app.git', 'ssh-lib', 'owner/ssh-lib.git', '../ssh-lib.git');
    gitSubmodule($area, 'owner/app.git', 'http-lib', 'owner/http-lib.git', "{$base}owner/http-lib.git");
    file_put_contents("{$area['dir']}/pinned_known_hosts", $ssh['host_key']."\n");
    $dest = "{$area['dir']}/artifacts/deploy";

    [$exit, , $err] = gitCheckout($area, $dest, [
        'GC_URL' => "ssh://{$ssh['user']}@127.0.0.1:{$ssh['port']}{$area['root']}/owner/app.git", 'GC_BRANCH' => 'main', 'GC_SUBMODULES' => '1',
        'GC_MODE' => 'key', 'GC_KEY_FILE' => $ssh['key'],
    ]);

    expect($exit)->toBe(0, $err)
        ->and(file_get_contents("$dest/ssh-lib/ssh.txt"))->toBe('ssh')
        ->and(file_get_contents("$dest/http-lib/http.txt"))->toBe('http');
});

it('checks out the reference of a pull request', function () {
    $area = gitArea();
    gitRepo($area, 'owner/app.git', ['index.html' => 'main']);
    $work = gitWorkTree($area, 'owner/app.git');
    gitRun($area, $work, ['git', 'checkout', '--quiet', '-b', 'feature']);
    file_put_contents("$work/index.html", 'pull request');
    gitRun($area, $work, ['git', 'commit', '--quiet', '-am', 'feature']);
    gitRun($area, $work, ['git', 'push', '--quiet', 'origin', 'HEAD:refs/pull/7/head']);
    $base = gitHttpServer($area);
    $dest = "{$area['dir']}/artifacts/deploy";

    [$exit, , $err] = gitCheckout($area, $dest, ['GC_URL' => "{$base}owner/app.git", 'GC_BRANCH' => 'main', 'GC_DEPTH' => '1', 'GC_FETCH_REF' => 'pull/7/head:pr-7', 'GC_CHECKOUT_REF' => 'pr-7']);

    expect($exit)->toBe(0, $err)->and(file_get_contents("$dest/index.html"))->toBe('pull request');
});

it('resolves a reference with the same transport and credentials', function () {
    $area = gitArea();
    gitRepo($area, 'owner/app.git', ['index.html' => 'v1']);
    gitRepo($area, 'owner/app-main.git', ['index.html' => 'other']);
    $tip = gitRun($area, "{$area['root']}/owner/app.git", ['git', 'rev-parse', 'main']);
    $base = gitHttpServer($area, ['owner/app.git' => ['token' => 'secret-token', 'fail' => 1]]);
    file_put_contents("{$area['dir']}/token", 'secret-token');
    $env = ['GC_URL' => "{$base}owner/app.git", 'GC_MODE' => 'token', 'GC_TOKEN_FILE' => "{$area['dir']}/token", 'GC_TOKEN_BASE' => $base];

    $resolved = gitResolve($area, 'refs/heads/main', $env);
    $missing = gitResolve($area, 'refs/heads/nada', $env);

    expect($resolved[0])->toBe(0, $resolved[2])
        ->and($resolved[1])->toContain("Commit of refs/heads/main: $tip")
        ->and($resolved[1])->toContain('Attempt 1 of 3 failed (network)')
        ->and($resolved[1].$resolved[2])->not->toContain('secret-token')
        ->and($missing[0])->toBe(1)
        ->and($missing[2])->toContain('refs/heads/nada does not exist there');
});

it('checks out only the paths that were asked for', function () {
    $area = gitArea();
    gitRepo($area, 'owner/app.git', [
        'app/docker-compose.yaml' => "services: {}\n",
        'app/[weird]*name?.yml' => 'weird',
        'app/other.txt' => 'other',
        'README.md' => 'readme',
    ], ['uploadpack.allowFilter' => 'true']);
    $base = gitHttpServer($area);
    $dest = "{$area['dir']}/artifacts/compose";

    [$exit, , $err] = gitCheckout($area, $dest, ['GC_URL' => "{$base}owner/app.git", 'GC_DEPTH' => '1', 'GC_SPARSE' => "/app/docker-compose.yaml\napp/[weird]*name?.yml"]);

    expect($exit)->toBe(0, $err)
        ->and(checkoutFiles($dest))->toBe(['app/[weird]*name?.yml', 'app/docker-compose.yaml'])
        ->and(file_get_contents("$dest/app/docker-compose.yaml"))->toBe("services: {}\n");
});

it('checks out, with only some paths, the submodules asked for and those that hold them', function () {
    $area = gitArea();
    gitRepo($area, 'owner/deep.git', ['compose.yaml' => "services: {}\n", '.env' => "A=1\n"]);
    gitRepo($area, 'owner/middle.git', ['middle.txt' => 'middle']);
    gitSubmodule($area, 'owner/middle.git', 'deep', 'owner/deep.git', '../deep.git');
    gitRepo($area, 'owner/other.git', ['other.txt' => 'other']);
    gitRepo($area, 'owner/app.git', ['compose.yaml' => "services: {}\n", 'big.txt' => 'big'], ['uploadpack.allowFilter' => 'true']);
    gitSubmodule($area, 'owner/app.git', 'middle', 'owner/middle.git', '../middle.git');
    gitSubmodule($area, 'owner/app.git', 'other', 'owner/other.git', '../other.git');
    $base = gitHttpServer($area);
    $dest = "{$area['dir']}/artifacts/compose";

    [$exit, $out, $err] = gitCheckout($area, $dest, [
        'GC_URL' => "{$base}owner/app.git", 'GC_DEPTH' => '1', 'GC_SPARSE' => "/compose.yaml\n/.gitmodules\n/middle/deep\n/middle",
        'GC_SUBMODULES' => '1', 'GC_SUBMODULE_PATHS' => 'middle/deep',
    ]);

    expect($exit)->toBe(0, $err)
        ->and(checkoutFiles($dest))->toBe(['.gitmodules', 'compose.yaml', 'middle/.git', 'middle/.gitmodules', 'middle/deep/.env', 'middle/deep/.git', 'middle/deep/compose.yaml', 'middle/middle.txt'])
        ->and($out)->toContain('Submodule middle/deep: ')
        ->and($out)->not->toContain('Submodule other');
});

it('uses the SSH port of a host only for that host', function () {
    gitRequire('/usr/sbin/sshd', 'ssh-keygen');
    $area = gitArea();
    $ssh = gitSshServer($area);
    gitRepo($area, 'owner/app.git', ['index.html' => 'app']);
    file_put_contents("{$area['dir']}/pinned_known_hosts", $ssh['host_key']."\n");
    $env = ['GC_URL' => "{$ssh['user']}@127.0.0.1:{$area['root']}/owner/app.git", 'GC_BRANCH' => 'main', 'GC_MODE' => 'key', 'GC_KEY_FILE' => $ssh['key']];

    [$exit, , $err] = gitCheckout($area, "{$area['dir']}/artifacts/deploy", [...$env, 'GC_SSH_PORTS' => "127.0.0.1={$ssh['port']}"]);
    [$injectionExit, , $injectionErr] = gitCheckout($area, "{$area['dir']}/artifacts/other", [...$env, 'GC_SSH_PORTS' => "127.0.0.1\nProxyCommand=1"]);

    expect($exit)->toBe(0, $err)
        ->and(file_get_contents("{$area['dir']}/artifacts/deploy/index.html"))->toBe('app')
        ->and($injectionExit)->toBe(2)
        ->and($injectionErr)->toContain('Invalid SSH port setting');
});

it('reaches Bitbucket over SSH on ssh.bitbucket.org, checked against the pinned key of bitbucket.org', function () {
    gitRequire('ssh', 'ssh-keygen');
    $area = gitArea();
    // An ssh that notes what OpenSSH would do for the host (ssh -G reads the same options), and fails.
    $bin = "{$area['dir']}/fake-ssh";
    File::ensureDirectoryExists($bin);
    $real = trim((string) shell_exec('command -v ssh'));
    file_put_contents("$bin/ssh", "#!/usr/bin/env bash\nargs=()\nfor argument in \"\$@\"; do case \"\$argument\" in git-upload-pack*|git-receive-pack*) break ;; esac; args+=(\"\$argument\"); done\n"
        ."'$real' -G \"\${args[@]}\" >>'{$area['dir']}/ssh-g.log' 2>&1\nexit 128\n");
    chmod("$bin/ssh", 0755);

    gitRun($area, $area['dir'], ['ssh-keygen', '-q', '-t', 'ed25519', '-N', '', '-f', "{$area['dir']}/deploy"]);

    [$exit] = gitCheckout($area, "{$area['dir']}/artifacts/deploy", [
        'GC_URL' => 'git@bitbucket.org:owner/app.git', 'GC_BRANCH' => 'main', 'GC_MODE' => 'key', 'GC_KEY_FILE' => "{$area['dir']}/deploy", 'PATH' => "$bin:".getenv('PATH'),
    ]);
    $effective = collect(file("{$area['dir']}/ssh-g.log", FILE_IGNORE_NEW_LINES))->mapWithKeys(fn ($line) => [strtok($line, ' ') => substr($line, strpos($line, ' ') + 1)]);

    expect($exit)->not->toBe(0)
        ->and($effective['hostname'] ?? null)->toBe('ssh.bitbucket.org')
        ->and($effective['hostkeyalias'] ?? null)->toBe('bitbucket.org')
        ->and($effective['port'] ?? null)->toBe('22')
        ->and($effective['stricthostkeychecking'] ?? null)->toBe('accept-new');
});

it('checks out a tag or a branch given as the commit of the deployment', function () {
    $area = gitArea();
    gitRepo($area, 'owner/app.git', ['index.html' => 'v1']);
    $work = gitWorkTree($area, 'owner/app.git');
    gitRun($area, $work, ['git', 'tag', 'v1.0']);
    gitRun($area, $work, ['git', 'push', '--quiet', 'origin', 'v1.0']);
    gitCommit($area, 'owner/app.git', ['index.html' => 'v2']);
    $base = gitHttpServer($area);

    [$exit, $out, $err] = gitCheckout($area, "{$area['dir']}/artifacts/tag", ['GC_URL' => "{$base}owner/app.git", 'GC_BRANCH' => 'main', 'GC_DEPTH' => '1', 'GC_COMMIT' => 'v1.0']);
    [$missingExit, , $missingErr] = gitCheckout($area, "{$area['dir']}/artifacts/missing", ['GC_URL' => "{$base}owner/app.git", 'GC_BRANCH' => 'main', 'GC_COMMIT' => 'v9.9']);

    expect($exit)->toBe(0, $err)
        ->and(file_get_contents("{$area['dir']}/artifacts/tag/index.html"))->toBe('v1')
        ->and($missingExit)->toBe(1)
        ->and($missingErr)->toContain('Reference v9.9');
});
