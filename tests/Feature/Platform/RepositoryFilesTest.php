<?php

/*
 * The files of the repository of a Docker Compose application on the server: which mounts need
 * them, where the generated files go, and resources/scripts/sync-repository.sh, which follows
 * each commit without touching what the application wrote there.
 */

use App\Models\Application;
use App\Models\ApplicationSetting;
use App\Services\Platform\GitCheckout;
use App\Services\Platform\RepositoryEnvironment;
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

it('loads the environment file of the application after the env_file of each service, so its values win', function () {
    $services = [
        'web' => ['env_file' => '.env'],
        'worker' => ['env_file' => ['./.env', 'worker.env', '.env.local']],
        'long' => ['env_file' => [['path' => '../.env', 'required' => true], ['path' => 'optional.env', 'required' => false]]],
        'db' => ['image' => 'mysql'],
    ];
    $paths = ['.env', 'worker.env', 'deploy/.env', 'deploy/worker.env'];

    [$root, $rootNotices] = RepositoryEnvironment::withEnvFiles($services, '/', $paths, RepositoryFiles::ENV);
    [$nested] = RepositoryEnvironment::withEnvFiles($services, '/deploy', $paths, RepositoryFiles::ENV);

    expect($root['web']['env_file'])->toBe(['.env', '.hostrema.env'])
        ->and($root['worker']['env_file'])->toBe(['./.env', 'worker.env', '.hostrema.env'])
        ->and($root['long']['env_file'])->toBe([['path' => 'optional.env', 'required' => false], '.hostrema.env'])
        ->and($root['db'])->toBe(['image' => 'mysql', 'env_file' => ['.hostrema.env']])
        ->and($rootNotices)->toBe([
            'Service worker: env_file .env.local is not in the repository at this commit (it exists only where the repository was cloned by hand): not loaded. Set its variables in Environment Variables.',
            'Service long: env_file ../.env is not in the repository at this commit (it exists only where the repository was cloned by hand): not loaded. Set its variables in Environment Variables.',
        ])
        ->and($nested['long']['env_file'])->toBe([['path' => '../.env', 'required' => true], ['path' => 'optional.env', 'required' => false], '.hostrema.env'])
        ->and($nested['web']['env_file'])->toBe(['.env', '.hostrema.env']);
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

function syncFile(string $area, string $name, string $content): array
{
    $process = Process::fromShellCommandline('printf "%s" "$CONTENT" | bash "$SCRIPT" --file "$NAME" "$TARGET"', null, [
        'CONTENT' => $content, 'SCRIPT' => base_path('resources/scripts/sync-repository.sh'), 'NAME' => $name, 'TARGET' => "$area/server",
    ]);
    $process->run();

    return [$process->getExitCode(), $process->getOutput().$process->getErrorOutput()];
}

it('puts a mounted file in place, even where Docker made an empty directory for it', function () {
    $area = repositoryArea();

    [$first, $output] = syncFile($area, 'nginx.conf-pr-7', 'server {}');
    File::ensureDirectoryExists("$area/server/made-by-docker");
    [$second] = syncFile($area, 'made-by-docker', 'file');
    File::ensureDirectoryExists("$area/server/full");
    file_put_contents("$area/server/full/data", 'x');
    [$third, $refused] = syncFile($area, 'full', 'file');
    [$fourth] = syncFile($area, '../escape', 'x');

    expect($first)->toBe(0)->and($output)->toContain('Repository file on the server: nginx.conf-pr-7.')
        ->and(file_get_contents("$area/server/nginx.conf-pr-7"))->toBe('server {}')
        ->and($second)->toBe(0)->and(file_get_contents("$area/server/made-by-docker"))->toBe('file')
        ->and($third)->toBe(1)->and($refused)->toContain('is a directory with files in it')
        ->and(file_get_contents("$area/server/full/data"))->toBe('x')
        ->and($fourth)->toBe(2)->and(file_exists("$area/escape"))->toBeFalse();
});

it('replaces the empty directories Docker made where mounted files were missing', function () {
    $area = repositoryArea();
    File::ensureDirectoryExists("$area/server/docker/nginx.conf");

    [$exit] = deployFiles($area, 'one', ['docker/nginx.conf' => 'server {}', 'index.php' => 'x']);

    expect($exit)->toBe(0)->and(file_get_contents("$area/server/docker/nginx.conf"))->toBe('server {}');
});

it('puts each mounted path of a preview where the parser mounts it', function (string $source, string $target) {
    expect(RepositoryFiles::previewTarget($source, '/data/coolify/applications/app', 7))->toBe($target);
})->with([
    'project' => ['.', '/data/coolify/applications/app-pr-7'],
    'directory' => ['./src', '/data/coolify/applications/app/src-pr-7'],
    'directory with a slash' => ['./src/', '/data/coolify/applications/app/src-pr-7'],
    'file' => ['./docker/nginx.conf', '/data/coolify/applications/app/docker/nginx.conf-pr-7'],
]);

it('copies a directory or a file of a preview from a container that sees only where it goes', function () {
    $arguments = (new Process(['bash', '-c', 'eval "set -- ${1#docker exec }"; printf "%s\0" "$@"', '_', RepositoryFiles::mountCopyCommand('helper', '/artifacts/d/docker/nginx.conf', '/data/coolify/applications/app/docker/nginx.conf-pr-7', 'helper:1')]))->mustRun()->getOutput();
    [, , , $inner] = explode("\0", rtrim($arguments, "\0"));

    expect($inner)->toBe("set -o pipefail; if [ -d '/artifacts/d/docker/nginx.conf' ]; then tar -C '/artifacts/d/docker/nginx.conf' -cf - . | docker run --rm -i --network none -v '/data/coolify/applications/app/docker/nginx.conf-pr-7:/repo' --entrypoint bash 'helper:1' -c \"\$(cat ".GitCheckout::DIR."/sync-repository.sh)\" sync-repository /repo; else docker run --rm -i --network none -v '/data/coolify/applications/app/docker:/repo' --entrypoint bash 'helper:1' -c \"\$(cat ".GitCheckout::DIR."/sync-repository.sh)\" sync-repository --file 'nginx.conf-pr-7' /repo < '/artifacts/d/docker/nginx.conf'; fi");
});

function composeApplication(array $attributes = [], bool $raw = false): Application
{
    $application = (new Application)->forceFill(['build_pack' => 'dockercompose', ...$attributes]);
    $application->uuid = 'app';
    $application->setRelation('settings', (new ApplicationSetting)->forceFill(['is_raw_compose_deployment_enabled' => $raw]));

    return $application;
}

it('keeps the files of a preview of a Docker Compose application in a directory of its own', function (string $buildPack, bool $raw, int $pr, string $expected) {
    expect(RepositoryFiles::serverDirectory(composeApplication(['build_pack' => $buildPack], $raw), $pr))->toBe(application_configuration_dir()."/$expected");
})->with([
    'main deployment' => ['dockercompose', false, 0, 'app'],
    // The directory the parser mounts for "." in the preview.
    'preview' => ['dockercompose', false, 7, 'app-pr-7'],
    // A raw Docker Compose file is deployed as written: nothing gets -pr-N.
    'preview of a raw Docker Compose file' => ['dockercompose', true, 7, 'app'],
    'preview of another build pack' => ['dockerfile', false, 7, 'app'],
]);

it('copies the other mounted paths of a preview next to the files of the main deployment, once each', function () {
    $mounts = RepositoryFiles::mounts(['services' => [
        'php' => ['volumes' => ['.:/app', './:/srv']],
        'web' => ['volumes' => ['./public/:/var/www/public', './public:/again', './docker/nginx.conf:/etc/nginx/nginx.conf:ro']],
    ]]);

    // "." and "./" are the directory of the preview, which gets the whole base directory.
    expect(RepositoryFiles::previewCopies($mounts, '/data/coolify/applications/app', 7))->toBe([
        '/data/coolify/applications/app/public-pr-7' => 'public',
        '/data/coolify/applications/app/docker/nginx.conf-pr-7' => 'docker/nginx.conf',
    ])->and(RepositoryFiles::previewCopies([], '/data/coolify/applications/app', 7))->toBe([]);
});

it('records what a preview mounts inside the directory of the application, and only that', function () {
    $directory = '/data/coolify/applications/app';
    $parsed = ['services' => [
        'php-pr-7' => ['volumes' => ["$directory-pr-7:/app", 'app_vendor-pr-7:/app/vendor', '/var/run/docker.sock:/var/run/docker.sock']],
        'web-pr-7' => ['volumes' => [
            ['type' => 'bind', 'source' => "$directory/public-pr-7", 'target' => '/var/www/public'],
            "$directory/docker/nginx.conf-pr-7:/etc/nginx/nginx.conf:ro",
            "$directory/public-pr-7:/again",
            "$directory/shared:/shared",
            '/srv/data-pr-7:/data',
            "$directory/data-pr-17:/other",
            ['type' => 'volume', 'source' => 'cache-pr-7', 'target' => '/cache'],
        ]],
    ]];

    // Its own directory is not listed: it always goes with the preview.
    expect(RepositoryFiles::previewSources($parsed, $directory, 7))->toBe(["$directory/public-pr-7", "$directory/docker/nginx.conf-pr-7"])
        ->and(RepositoryFiles::previewSources([], $directory, 7))->toBe([]);
});

it('finds what a preview leaves on the server, and never a path the main deployment mounts', function () {
    $application = composeApplication([
        'docker_compose_location' => '/deploy/compose.yaml',
        'docker_compose_raw' => "services:\n  php:\n    volumes:\n      - .:/app\n      - ./data:/data\n      - ./data-pr-7:/keep\n      - ./docker/nginx.conf:/etc/nginx/nginx.conf\n      - ../shared:/shared\n      - /srv:/srv\n      - cache:/cache\n",
    ]);
    $directory = application_configuration_dir().'/app';
    $recorded = ["$directory/public-pr-7", "$directory/a/../b-pr-7", '/srv-pr-7', "$directory/../escape-pr-7", "$directory/other-pr-8", "$directory/public-pr-7"];

    expect(RepositoryFiles::previewLeftovers($application, 7, $recorded))->toBe([
        'directory' => "$directory-pr-7",
        'paths' => [
            // Recorded by its deployments (public was only in the Docker Compose file of the pull request).
            'public-pr-7', 'b-pr-7',
            // From the Docker Compose file the application has now: ./data-pr-7 of the main
            // deployment is what ./data of the preview would be, so it stays.
            'data-pr-7-pr-7', 'docker/nginx.conf-pr-7',
            // Where earlier versions wrote its Docker Compose files.
            'docker-compose-pr-7.yaml', 'deploy/.hostrema-compose-pr-7.yaml',
        ],
    ]);
});

it('leaves nothing to remove for a main deployment or another build pack', function (string $buildPack, int $pr) {
    expect(RepositoryFiles::previewLeftovers(composeApplication(['build_pack' => $buildPack, 'docker_compose_raw' => "services:\n  php:\n    volumes:\n      - ./data:/data\n"]), $pr, ['/data/coolify/applications/app/data-pr-7']))
        ->toBe(['directory' => null, 'paths' => []]);
})->with([
    'main deployment' => ['dockercompose', 0],
    'preview of a Dockerfile application' => ['dockerfile', 7],
]);

it('still finds what a preview leaves when the Docker Compose file of the application is not valid YAML', function () {
    $leftovers = RepositoryFiles::previewLeftovers(composeApplication(['docker_compose_raw' => "services: [\n"]), 7, []);

    expect($leftovers['directory'])->toBe(application_configuration_dir().'/app-pr-7')->and($leftovers['paths'])->toBe(['docker-compose-pr-7.yaml', '.hostrema-compose-pr-7.yaml']);
});

/** A docker CLI that runs "run -v <directory>:/repo --entrypoint rm" with /repo replaced by the directory. */
function removalDocker(string $area): string
{
    $bin = "$area/bin";
    File::ensureDirectoryExists($bin);
    file_put_contents("$bin/docker", <<<'SH'
        #!/usr/bin/env bash
        printf '%s\n' "$@" >>"$(dirname "$0")/calls"
        [ "$1 $2 $3 $4 $5" = 'run --rm --network none -v' ] || exit 2
        source=${6%:/repo}
        [ "$7 $8" = '--entrypoint rm' ] || exit 2
        shift 9
        args=()
        for argument in "$@"; do args+=("${argument/#\/repo\//$source/}"); done
        exec rm "${args[@]}"
        SH);
    chmod("$bin/docker", 0755);

    return $bin;
}

function runRemoval(string $bin, array $commands): Process
{
    $process = new Process(['bash', '-c', implode("\n", $commands)], null, ['PATH' => "$bin:".getenv('PATH')]);
    $process->run();

    return $process;
}

it('removes the directory of a preview, and its paths inside the directory of the application through a container that mounts only that directory', function () {
    $area = repositoryArea();
    $directory = "$area/applications/app";
    $files = ['public-pr-7/index.php', 'docker/nginx.conf-pr-7', "it's here-pr-7", 'docker/nginx.conf', 'public/index.php', 'data-pr-7/db', 'docker-compose.yaml'];
    foreach ([...array_map(fn ($file) => "$directory/$file", $files), "$directory-pr-7/.env", "$area/applications/other-pr-7/keep"] as $file) {
        File::ensureDirectoryExists(dirname($file));
        file_put_contents($file, 'x');
    }
    $bin = removalDocker($area);

    $process = runRemoval($bin, RepositoryFiles::removeCommands($directory, ['directory' => "$directory-pr-7", 'paths' => ['public-pr-7', 'docker/nginx.conf-pr-7', "it's here-pr-7"]], 'helper:1'));

    expect($process->getExitCode())->toBe(0, $process->getErrorOutput())
        ->and(file_exists("$directory-pr-7"))->toBeFalse()
        ->and(file_exists("$directory/public-pr-7"))->toBeFalse()
        ->and(file_exists("$directory/docker/nginx.conf-pr-7"))->toBeFalse()
        ->and(file_exists("$directory/it's here-pr-7"))->toBeFalse()
        // The files of the main deployment and of another application stay.
        ->and(collect(File::allFiles($directory, true))->map(fn ($file) => str_replace('\\', '/', $file->getRelativePathname()))->sort()->values()->all())
        ->toBe(['data-pr-7/db', 'docker-compose.yaml', 'docker/nginx.conf', 'public/index.php'])
        ->and(file_exists("$area/applications/other-pr-7/keep"))->toBeTrue()
        ->and(file("$bin/calls", FILE_IGNORE_NEW_LINES))->toBe(['run', '--rm', '--network', 'none', '-v', "$directory:/repo", '--entrypoint', 'rm', 'helper:1', '-rf', '--', '/repo/public-pr-7', '/repo/docker/nginx.conf-pr-7', "/repo/it's here-pr-7"]);
});

it('does not make the directory of the application again to clean a preview', function () {
    $area = repositoryArea();
    $directory = "$area/applications/app";
    File::ensureDirectoryExists("$directory-pr-7");
    $bin = removalDocker($area);

    runRemoval($bin, RepositoryFiles::removeCommands($directory, ['directory' => "$directory-pr-7", 'paths' => ['public-pr-7']], 'helper:1'));

    expect(file_exists("$directory-pr-7"))->toBeFalse()->and(file_exists($directory))->toBeFalse()->and(file_exists("$bin/calls"))->toBeFalse()
        ->and(RepositoryFiles::removeCommands($directory, ['directory' => null, 'paths' => []], 'helper:1'))->toBe([]);
});
