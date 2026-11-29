<?php

/*
 * The files of the repository of a Docker Compose application on the server: which mounts need
 * them, where the generated files go, and resources/scripts/sync-repository.sh, which follows
 * each commit without touching what the application wrote there.
 */

use App\Services\Platform\GitCheckout;
use App\Services\Platform\RepositoryFiles;
use Illuminate\Support\Facades\File;
use Symfony\Component\Process\Process;

afterEach(function () {
    foreach ($GLOBALS['repositoryFilesAreas'] ?? [] as $directory) {
        File::deleteDirectory($directory);
    }
    $GLOBALS['repositoryFilesAreas'] = [];
});

function repositoryArea(): string
{
    $directory = sys_get_temp_dir().'/repository-files-'.bin2hex(random_bytes(6));
    File::ensureDirectoryExists($directory);
    $GLOBALS['repositoryFilesAreas'][] = $directory;

    return $directory;
}

/** @param  array<string, string>  $files */
function deployFiles(string $area, string $name, array $files): array
{
    $checkout = "$area/$name";
    foreach ($files as $path => $content) {
        File::ensureDirectoryExists(dirname("$checkout/$path"));
        file_put_contents("$checkout/$path", $content);
    }
    File::ensureDirectoryExists($checkout);
    $process = Process::fromShellCommandline('tar -C "$CHECKOUT" -cf - . | bash "$SCRIPT" "$TARGET"', null, [
        'CHECKOUT' => $checkout, 'SCRIPT' => base_path('resources/scripts/sync-repository.sh'), 'TARGET' => "$area/server",
    ]);
    $process->run();

    return [$process->getExitCode(), $process->getOutput().$process->getErrorOutput()];
}

function serverFiles(string $area): array
{
    return collect(File::allFiles("$area/server", true))->map(fn ($file) => str_replace('\\', '/', $file->getRelativePathname()))
        ->reject(fn ($path) => $path === RepositoryFiles::MANIFEST)->sort()->values()->all();
}

it('finds the bind mounts of the repository, and only those', function () {
    $compose = ['services' => [
        'php' => ['volumes' => ['.:/app:cached', 'vendor:/app/vendor', '/var/run/docker.sock:/var/run/docker.sock']],
        'nginx' => ['volumes' => [['type' => 'bind', 'source' => './docker/nginx.conf', 'target' => '/etc/nginx/conf.d/default.conf'], ['type' => 'volume', 'source' => 'logs', 'target' => '/var/log']]],
        'mysql' => ['image' => 'mysql', 'volumes' => ['db:/var/lib/mysql']],
        'tools' => ['volumes' => ['~/.ssh:/root/.ssh', '../shared:/shared', './a/../b:/b', '/data']],
    ]];

    expect(RepositoryFiles::mounts($compose))->toBe([
        ['service' => 'php', 'source' => '.', 'target' => '/app', 'path' => '', 'inside' => true],
        ['service' => 'nginx', 'source' => './docker/nginx.conf', 'target' => '/etc/nginx/conf.d/default.conf', 'path' => 'docker/nginx.conf', 'inside' => true],
        ['service' => 'tools', 'source' => '../shared', 'target' => '/shared', 'path' => '', 'inside' => false],
        ['service' => 'tools', 'source' => './a/../b', 'target' => '/b', 'path' => 'b', 'inside' => true],
    ])
        // Resolved from the directory of the Compose file.
        ->and(RepositoryFiles::mounts(['services' => ['web' => ['volumes' => ['..:/app', './src:/src']]]], 'docker'))->toBe([
            ['service' => 'web', 'source' => '..', 'target' => '/app', 'path' => '', 'inside' => true],
            ['service' => 'web', 'source' => './src', 'target' => '/src', 'path' => 'docker/src', 'inside' => true],
        ]);
});

it('puts the generated Docker Compose file next to the repository\'s, under a reserved name', function (string $location, int $pr, string $expected) {
    expect(RepositoryFiles::generatedCompose($location, $pr))->toBe($expected);
})->with([
    'root' => ['/docker-compose.yml', 0, '/.hostrema-compose.yaml'],
    'subdirectory' => ['/deploy/compose.yaml', 0, '/deploy/.hostrema-compose.yaml'],
    'hidden directory' => ['/.config/compose.yml', 0, '/.config/.hostrema-compose.yaml'],
    'pull request' => ['/docker-compose.yaml', 7, '/.hostrema-compose-pr-7.yaml'],
]);

it('loads the environment file of the application after the repository\'s, where a service loads .env', function () {
    $compose = ['services' => [
        'web' => ['env_file' => '.env'],
        'worker' => ['env_file' => ['./.env', 'worker.env']],
        'long' => ['env_file' => [['path' => '../.env', 'required' => true]]],
        'db' => ['image' => 'mysql'],
    ]];

    $root = RepositoryFiles::withApplicationEnvFile($compose, '', '.env', RepositoryFiles::ENV);
    $nested = RepositoryFiles::withApplicationEnvFile($compose, 'deploy', '.env', RepositoryFiles::ENV);

    expect($root['services']['web']['env_file'])->toBe(['.env', '.hostrema.env'])
        ->and($root['services']['worker']['env_file'])->toBe(['./.env', '.hostrema.env', 'worker.env'])
        ->and($root['services']['long']['env_file'])->toBe([['path' => '../.env', 'required' => true]])
        ->and($root['services']['db'])->toBe(['image' => 'mysql'])
        ->and($nested['services']['long']['env_file'])->toBe([['path' => '../.env', 'required' => true], '../.hostrema.env'])
        ->and($nested['services']['web']['env_file'])->toBe(['.env']);
});

it('copies the repository from a container that sees only the directory of the application', function () {
    $arguments = (new Process(['bash', '-c', 'eval "set -- ${1#docker exec }"; printf "%s\0" "$@"', '_', RepositoryFiles::syncCommand('helper', "/artifacts/it's", '/data/coolify/applications/app', 'ghcr.io/coollabsio/coolify-helper:1.0.11')]))->mustRun()->getOutput();
    [$container, $bash, $flag, $inner] = explode("\0", rtrim($arguments, "\0"));

    expect([$container, $bash, $flag])->toBe(['helper', 'bash', '-c'])
        ->and($inner)->toBe("set -o pipefail; tar -C '/artifacts/it'\\''s' -cf - . | docker run --rm -i --network none -v '/data/coolify/applications/app:/repo' --entrypoint bash 'ghcr.io/coollabsio/coolify-helper:1.0.11' -c \"\$(cat ".GitCheckout::DIR.'/sync-repository.sh)" sync-repository /repo');
});

it('follows each commit: files no longer in the repository go, files of the application stay', function () {
    $area = repositoryArea();

    [$firstExit, $first] = deployFiles($area, 'one', ['src/Old.php' => 'old', 'src/Kept.php' => 'v1', 'public/index.php' => 'index', 'docs/a/b.md' => 'doc']);
    File::ensureDirectoryExists("$area/server/var/cache");
    file_put_contents("$area/server/var/cache/data", 'runtime');
    file_put_contents("$area/server/public/upload.jpg", 'upload');
    [$secondExit, $second] = deployFiles($area, 'two', ['src/Kept.php' => 'v2', 'public/index.php' => 'index', 'src/New.php' => 'new']);

    expect($firstExit)->toBe(0)->and($first)->toContain('First deployment that lists them')
        ->and($secondExit)->toBe(0)->and($second)->toContain('Repository files on the server: 3 (2 removed: no longer in the repository).')
        ->and(serverFiles($area))->toBe(['public/index.php', 'public/upload.jpg', 'src/Kept.php', 'src/New.php', 'var/cache/data'])
        ->and(file_get_contents("$area/server/src/Kept.php"))->toBe('v2')
        // The directory left empty goes with its last file.
        ->and(is_dir("$area/server/docs"))->toBeFalse();
});

it('keeps files of earlier deployments that it cannot tell apart, on the first deployment that lists them', function () {
    $area = repositoryArea();
    File::ensureDirectoryExists("$area/server");
    file_put_contents("$area/server/left-by-an-old-deployment.php", 'old');

    [$exit, $output] = deployFiles($area, 'one', ['index.php' => 'index']);

    expect($exit)->toBe(0)->and($output)->toContain('First deployment that lists them')
        ->and(serverFiles($area))->toBe(['index.php', 'left-by-an-old-deployment.php']);
});

it('never removes a path of the list that leaves the directory, nor a directory the application made', function () {
    $area = repositoryArea();
    $outside = "$area/outside.txt";
    file_put_contents($outside, 'not ours');
    deployFiles($area, 'one', ['a.txt' => 'a', 'dir/file' => 'f']);
    // The list is in a directory the application can write: it may say anything.
    file_put_contents("$area/server/".RepositoryFiles::MANIFEST, "../outside.txt\n/etc/hostname\na.txt\ndir\n");
    unlink("$area/server/dir/file");
    file_put_contents("$area/server/dir/made-by-the-app", 'x');

    [$exit] = deployFiles($area, 'two', ['b.txt' => 'b']);

    expect($exit)->toBe(0)
        ->and(file_get_contents($outside))->toBe('not ours')
        ->and(serverFiles($area))->toBe(['b.txt', 'dir/made-by-the-app']);
});

it('fails without changing anything when the files of the deployment cannot be read', function () {
    $area = repositoryArea();
    deployFiles($area, 'one', ['a.txt' => 'a']);
    $process = Process::fromShellCommandline('printf "not a tar" | bash "$SCRIPT" "$TARGET"', null, ['SCRIPT' => base_path('resources/scripts/sync-repository.sh'), 'TARGET' => "$area/server"]);
    $process->run();

    expect($process->getExitCode())->toBe(1)
        ->and($process->getErrorOutput())->toContain('Could not read the files of the deployment.')
        ->and(serverFiles($area))->toBe(['a.txt']);
});
