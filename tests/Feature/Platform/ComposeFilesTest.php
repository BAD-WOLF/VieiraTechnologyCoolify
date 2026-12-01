<?php

/*
 * The compose files of a repository, the way Docker Compose finds and combines them: the files
 * next to the compose file of the application can be merged over it (by Docker Compose, when the
 * user ticks them); another directory with a compose file of its own (a project of a monorepo, a
 * submodule) is another root, which runs as an application of its own.
 */

use App\Services\Platform\ComposeFiles;
use App\Services\Platform\GitCheckout;
use App\Services\Platform\RepositoryEnvironment;
use Symfony\Component\Process\Process;
use Symfony\Component\Yaml\Yaml;

require_once __DIR__.'/Support/git.php';

afterEach(function () {
    gitCleanUp();
});

/** A repository like an application with a front end in a submodule (synthetic). */
function monorepoPaths(): array
{
    return [
        '.env', '.env.dev', '.env.test', '.gitmodules',
        'compose.yaml', 'compose.override.yaml', 'compose.prod.yaml', 'compose.dev.yaml', 'compose.simple.yaml', 'compose.test.yaml',
        'assets/react/compose.yaml', 'assets/react/compose.override.yaml', 'assets/react/.env.development', 'assets/react/src/main.tsx',
        'docker/compose.ci.yaml', 'docker/php/Dockerfile',
        'services/api/docker-compose.yml', 'services/api/.env',
        'wiki/Home.md', 'composer.json', 'src/Kernel.php',
    ];
}

it('finds the files next to the compose file, the override first, and the projects of other roots', function () {
    $found = ComposeFiles::discover(monorepoPaths(), 'compose.yaml', ['assets/react', 'wiki']);

    expect($found['next'])->toBe(['compose.override.yaml', 'compose.dev.yaml', 'compose.prod.yaml', 'compose.simple.yaml', 'compose.test.yaml'])
        ->and($found['projects'])->toBe([
            ['root' => 'assets/react', 'compose' => 'assets/react/compose.yaml', 'files' => ['assets/react/compose.override.yaml', 'assets/react/compose.yaml'], 'submodule' => 'assets/react'],
            ['root' => 'services/api', 'compose' => 'services/api/docker-compose.yml', 'files' => ['services/api/docker-compose.yml'], 'submodule' => null],
        ]);
});

it('takes the root of an application in a subdirectory as its own, and the repository root as another project', function () {
    $found = ComposeFiles::discover(monorepoPaths(), '/assets/react/compose.yaml', ['assets/react']);

    expect($found['next'])->toBe(['assets/react/compose.override.yaml'])
        ->and(array_column($found['projects'], 'root'))->toBe(['', 'services/api'])
        ->and($found['projects'][0]['compose'])->toBe('compose.yaml')
        ->and($found['projects'][0]['submodule'])->toBeNull();
});

it('does not take a directory with only variants of a compose file for a project', function () {
    $found = ComposeFiles::discover(['compose.yaml', 'docker/compose.ci.yaml', 'docker/compose.override.yaml'], 'compose.yaml');

    expect($found['projects'])->toBe([])->and($found['next'])->toBe([]);
});

it('knows the names Docker Compose reads and the override it merges by itself', function (string $path, bool $compose, bool $override) {
    expect(ComposeFiles::isCompose($path))->toBe($compose)->and(ComposeFiles::isOverride($path))->toBe($override);
})->with([
    ['compose.yaml', true, false],
    ['a/docker-compose.yml', true, false],
    ['compose.override.yml', true, true],
    ['docker-compose.override.yaml', true, true],
    ['compose.prod.yaml', true, false],
    ['compose.yaml.dist', false, false],
    ['my-compose.yaml', false, false],
    ['compose.json', false, false],
]);

it('keeps only the chosen files still next to the compose file, in the order Docker Compose merges them', function () {
    $next = ['app/compose.override.yaml', 'app/compose.dev.yaml', 'app/compose.prod.yaml'];

    expect(ComposeFiles::chosen(['/compose.prod.yaml', '/compose.override.yaml', '/gone.yaml', '/../etc/compose.yaml'], $next, '/app'))
        ->toBe(['app/compose.override.yaml', 'app/compose.prod.yaml'])
        ->and(ComposeFiles::chosen([], $next, '/app'))->toBe([])
        ->and(ComposeFiles::fromRoot('/app/', '/compose.yaml'))->toBe('app/compose.yaml')
        ->and(ComposeFiles::fromRoot('/', '/compose.yaml'))->toBe('compose.yaml')
        ->and(ComposeFiles::fromBase('/app', 'app/compose.dev.yaml'))->toBe('/compose.dev.yaml')
        ->and(ComposeFiles::fromBase('/', 'compose.dev.yaml'))->toBe('/compose.dev.yaml');
});

it('reads the listing of a checkout: files, submodules checked out or not, names Git quotes left out', function () {
    $listing = implode("\n", [
        "100644 1111111111111111111111111111111111111111 0\tcompose.yaml",
        "100644 2222222222222222222222222222222222222222 0\tassets/react/compose.yaml",
        "160000 3333333333333333333333333333333333333333 0\twiki",
        "100644 4444444444444444444444444444444444444444 0\t\"we\\tird.yaml\"",
        "100755 5555555555555555555555555555555555555555 0\tbin/run",
        '--- populated submodules ---',
        'assets/react',
        '',
    ]);

    expect(ComposeFiles::parseListing($listing))->toBe([
        'paths' => ['compose.yaml', 'assets/react/compose.yaml', 'bin/run'],
        'submodules' => ['assets/react', 'wiki'],
        'populated' => ['assets/react'],
    ])->and(ComposeFiles::holder('assets/react/sub/compose.yaml', ['assets', 'assets/react', 'assets/react/sub']))->toBe('assets/react/sub')
        ->and(ComposeFiles::holder('assets/reactor/compose.yaml', ['assets/react']))->toBeNull()
        ->and(ComposeFiles::holder('compose.yaml', ['assets/react']))->toBeNull();
});

it('knows the submodules that hold a path and the directories above it', function () {
    expect(ComposeFiles::holders('a/b/c/compose.yaml', ['a/b', 'x', 'a', 'a/bc']))->toBe(['a', 'a/b'])
        ->and(ComposeFiles::holders('compose.yaml', ['a']))->toBe([])
        ->and(ComposeFiles::prefixes('/a/b/c/'))->toBe(['a', 'a/b', 'a/b/c'])
        ->and(ComposeFiles::prefixes(''))->toBe([]);
});

it('lists a real checkout with its submodules, checked out or not', function () {
    gitRequire('git');
    $area = gitArea();
    gitRepo($area, 'owner/front.git', ['compose.yaml' => "services: {}\n", '.env.production' => "API=x\n"]);
    gitRepo($area, 'owner/docs.git', ['Home.md' => 'docs']);
    gitRepo($area, 'owner/app.git', ['compose.yaml' => "services: {}\n", 'compose.override.yaml' => "services: {}\n"]);
    gitSubmodule($area, 'owner/app.git', 'assets/front', 'owner/front.git', '../front.git');
    gitSubmodule($area, 'owner/app.git', 'docs', 'owner/docs.git', '../docs.git');
    $clone = "{$area['dir']}/clone";
    gitRun($area, $area['dir'], ['git', 'clone', '--quiet', "{$area['root']}/owner/app.git", $clone]);
    gitRun($area, $clone, ['git', 'submodule', 'update', '--init', '--quiet', '--', 'assets/front']);

    $process = Process::fromShellCommandline(ComposeFiles::listCommand($clone), null, ['HOME' => $area['home'], 'GIT_CONFIG_NOSYSTEM' => '1']);
    $process->mustRun();
    $tree = ComposeFiles::parseListing($process->getOutput());
    $found = ComposeFiles::discover($tree['paths'], 'compose.yaml', $tree['submodules']);

    expect($tree['populated'])->toBe(['assets/front'])
        ->and($tree['submodules'])->toEqualCanonicalizing(['assets/front', 'docs'])
        ->and($tree['paths'])->toContain('assets/front/compose.yaml', 'assets/front/.env.production', 'compose.override.yaml')
        ->and($tree['paths'])->not->toContain('docs')
        ->and($found['next'])->toBe(['compose.override.yaml'])
        ->and($found['projects'])->toBe([['root' => 'assets/front', 'compose' => 'assets/front/compose.yaml', 'files' => ['assets/front/compose.yaml'], 'submodule' => 'assets/front']]);
});

it('lists a checkout and merges compose files through docker exec, whatever the paths hold', function () {
    gitRequire('git');
    $area = gitArea();
    gitRepo($area, 'owner/front.git', ['compose.yaml' => "services:\n  front:\n    image: front\n"]);
    gitRepo($area, 'owner/app.git', [
        'compose.yaml' => "services:\n  app:\n    image: app\n    environment:\n      APP_ENV: prod\n",
        'compose.override.yaml' => "services:\n  app:\n    environment:\n      APP_ENV: dev\n",
    ]);
    gitSubmodule($area, 'owner/app.git', 'assets/front', 'owner/front.git', '../front.git');
    $clone = "{$area['dir']}/it's a clone";
    gitRun($area, $area['dir'], ['git', 'clone', '--quiet', "{$area['root']}/owner/app.git", $clone]);
    gitRun($area, $clone, ['git', 'submodule', 'update', '--init', '--quiet']);
    // "docker exec <container> ..." runs here, as the server runs it in the container.
    $bin = "{$area['dir']}/bin";
    mkdir($bin);
    file_put_contents("$bin/docker", "#!/bin/sh\nif [ \"\$1\" = exec ]; then shift 2; exec \"\$@\"; fi\nif [ \"\$1\" = compose ] && [ -n \"\$COMPOSE_BIN\" ]; then shift; exec \"\$COMPOSE_BIN\" \"\$@\"; fi\nexit 99\n");
    chmod("$bin/docker", 0755);
    $compose = collect(['/usr/libexec/docker/cli-plugins/docker-compose', '/usr/local/lib/docker/cli-plugins/docker-compose', '/usr/lib/docker/cli-plugins/docker-compose'])->first(fn (string $binary) => is_executable($binary));
    $env = ['HOME' => $area['home'], 'GIT_CONFIG_NOSYSTEM' => '1', 'PATH' => "$bin:".getenv('PATH'), 'COMPOSE_BIN' => (string) $compose, 'DOCKER_HOST' => 'unix:///nonexistent.sock'];

    $tree = ComposeFiles::parseListing(Process::fromShellCommandline(GitCheckout::exec('helper', ComposeFiles::listCommand($clone)), null, $env)->mustRun()->getOutput());

    expect($tree['populated'])->toBe(['assets/front'])
        ->and($tree['paths'])->toContain('assets/front/compose.yaml', 'compose.override.yaml')
        ->and(ComposeFiles::discover($tree['paths'], 'compose.yaml', $tree['submodules'])['projects'][0]['submodule'])->toBe('assets/front');
    if (! $compose) {
        $this->markTestSkipped('Docker Compose is not installed here: the listing went through docker exec, the merge did not.');
    }
    $merged = Process::fromShellCommandline(GitCheckout::exec('helper', ComposeFiles::mergeCommand($clone, ["$clone/compose.yaml", "$clone/compose.override.yaml"])), null, $env)->mustRun()->getOutput();
    expect(RepositoryEnvironment::serviceEnvironment(Yaml::parse($merged)['services']['app']))->toBe(['APP_ENV' => 'dev']);
});

it('merges the chosen files with Docker Compose itself, keeping variables and relative paths for the deployment', function () {
    $compose = dockerComposeBinary();
    $dir = sys_get_temp_dir().'/compose-merge-'.bin2hex(random_bytes(4));
    mkdir($dir);
    file_put_contents("$dir/compose.yaml", "services:\n  app:\n    build: .\n    environment:\n      APP_ENV: prod\n      DATABASE_URL: \${DATABASE_URL:-postgresql://db/app}\n    volumes:\n      - ./public:/srv/public\n  db:\n    image: postgres:16\n");
    file_put_contents("$dir/compose.override.yaml", "services:\n  app:\n    environment:\n      APP_ENV: dev\n      MAILER_DSN: smtp://mailer:1025\n  mailer:\n    image: axllent/mailpit\n");

    $command = str_replace('docker compose ', escapeshellarg($compose).' ', ComposeFiles::mergeCommand($dir, ["$dir/compose.yaml", "$dir/compose.override.yaml"]));
    $process = Process::fromShellCommandline($command, null, ['DOCKER_HOST' => 'unix:///nonexistent.sock']);
    $process->run();
    array_map('unlink', glob("$dir/*"));
    rmdir($dir);
    expect($process->isSuccessful())->toBeTrue($process->getErrorOutput());
    $merged = Yaml::parse($process->getOutput());
    // Docker Compose writes its own syntax (environment as a list, long volumes): the same file.
    $environment = RepositoryEnvironment::serviceEnvironment($merged['services']['app']);

    expect(array_keys($merged['services']))->toEqualCanonicalizing(['app', 'db', 'mailer'])
        ->and($environment)->toBe(['APP_ENV' => 'dev', 'DATABASE_URL' => '${DATABASE_URL:-postgresql://db/app}', 'MAILER_DSN' => 'smtp://mailer:1025'])
        ->and(data_get($merged, 'services.app.volumes.0.source'))->toBe('./public')
        ->and(data_get($merged, 'services.app.build.context', data_get($merged, 'services.app.build')))->toBe('.');
});

it('keeps the env_file of a service Docker Compose can load from the checkout, in its order', function () {
    $paths = ['.env', '.env.dev', 'app/.env', 'app/config/app.env'];

    expect(RepositoryEnvironment::envFiles(['.env', './.env.local', '.env.dev'], '/', $paths))->toBe(['kept' => ['.env', '.env.dev'], 'skipped' => ['./.env.local']])
        ->and(RepositoryEnvironment::envFiles('config/app.env', '/app', $paths))->toBe(['kept' => ['config/app.env'], 'skipped' => []])
        ->and(RepositoryEnvironment::envFiles([['path' => '.env.local', 'required' => false], ['path' => '../.env']], '/app', $paths))
        ->toBe(['kept' => [['path' => '.env.local', 'required' => false], ['path' => '../.env']], 'skipped' => []])
        ->and(RepositoryEnvironment::envFiles(['/etc/app.env', '../../outside.env'], '/app', $paths))->toBe(['kept' => [], 'skipped' => ['/etc/app.env', '../../outside.env']])
        ->and(RepositoryEnvironment::envFiles(null, '/', $paths))->toBe(['kept' => [], 'skipped' => []]);
});

/** The Docker Compose plugin of this machine (config needs no daemon), or the test is skipped. */
function dockerComposeBinary(): string
{
    foreach (['/usr/libexec/docker/cli-plugins/docker-compose', '/usr/local/lib/docker/cli-plugins/docker-compose', '/usr/lib/docker/cli-plugins/docker-compose', (getenv('HOME') ?: '/root').'/.docker/cli-plugins/docker-compose'] as $binary) {
        if (is_executable($binary)) {
            return $binary;
        }
    }
    test()->markTestSkipped('Docker Compose is not installed here.');
}
