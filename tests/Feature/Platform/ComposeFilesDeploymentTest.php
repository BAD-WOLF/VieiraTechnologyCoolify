<?php

/*
 * A deployment reads the compose file from its checkout: merged by Docker Compose with the files
 * the user chose next to it (in the order Docker Compose merges them), with the .env files of its
 * root (the variables of ${VAR} take the value of the .env) and what is around it, for the
 * configuration: the other compose files and the projects of other roots, submodules included.
 */

use App\Models\InstanceSettings;
use App\Services\Platform\ComposeFiles;
use App\Services\Platform\GitCheckout;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Process\PendingProcess;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;

require_once __DIR__.'/Support/deployment.php';

uses(RefreshDatabase::class);

beforeEach(function () {
    Queue::fake();
    Storage::fake('ssh-keys');
    Storage::fake('ssh-mux');
    config(['constants.ssh.mux_enabled' => false]);
    InstanceSettings::query()->firstOrCreate(['id' => 0]);
});

/**
 * The checkout of a deployment on the node: $files (with the files of the submodules checked
 * out), the submodules not checked out, what Docker Compose prints when it merges.
 *
 * @param  array<string, string>  $files  contents by path from the root of the repository
 * @param  list<string>  $populated  submodules whose files are in $files
 * @param  list<string>  $empty  submodules not checked out
 */
function checkoutOnNode(array $files, array $populated = [], array $empty = [], string $merged = ''): void
{
    $GLOBALS['nodeCommands'] = [];
    Process::fake(function (PendingProcess $process) use ($files, $populated, $empty, $merged) {
        $command = (string) $process->command;
        $GLOBALS['nodeCommands'][] = $command;
        if (str_contains($command, 'ls-files --stage --recurse-submodules')) {
            $lines = array_map(fn (string $path) => '100644 '.sha1($path)." 0\t{$path}", array_keys($files));
            foreach ($empty as $submodule) {
                $lines[] = '160000 '.sha1($submodule)." 0\t{$submodule}";
            }

            return Process::result(output: implode("\n", [...$lines, '--- populated submodules ---', ...$populated])."\n");
        }
        if (str_contains($command, 'config --no-interpolate')) {
            return Process::result(output: $merged);
        }
        if (str_contains($command, 'base64 <')) {
            $names = array_keys($files);
            usort($names, fn ($a, $b) => strlen($b) <=> strlen($a));
            foreach ($names as $name) {
                if (str_contains($command, "/{$name}")) {
                    return Process::result(output: base64_encode($files[$name]));
                }
            }

            return Process::result(errorOutput: 'No such file or directory', exitCode: 1);
        }

        return Process::result();
    });
}

/** @return list<string> the commands that merged compose files */
function mergeCommands(): array
{
    return array_values(array_filter($GLOBALS['nodeCommands'] ?? [], fn (string $command) => str_contains($command, 'config --no-interpolate')));
}

function repositoryFiles(): array
{
    return [
        'compose.yaml' => "services:\n  app:\n    image: app\n    environment:\n      APP_ENV: prod\n      APP_URL: \${APP_URL}\n",
        'compose.override.yaml' => "services:\n  app:\n    environment:\n      APP_ENV: dev\n",
        'compose.prod.yaml' => "services: {}\n",
        '.env' => "APP_URL=https://app.example.com\nAPP_SECRET=synthetic-secret\n",
        '.env.dev' => "FRONTEND_UI_DOMAIN=http://localhost:5173\n",
        'assets/front/compose.yaml' => "services:\n  front:\n    build: .\n",
        'assets/front/.env.production' => "API=https://api.example.com\n",
        'README.md' => 'readme',
    ];
}

function deployingCompose(array $world, string $location = '/compose.yaml'): void
{
    $world['application']->forceFill(['docker_compose_location' => $location])->save();
    (fn () => $this->docker_compose_location = $location)->call($world['job']);
}

it('merges the chosen files with Docker Compose, gives ${VAR} the value of the .env, and keeps what is around the compose file', function () {
    $world = previewJobWorld(0);
    deployingCompose($world);
    $world['application']->forceFill(['docker_compose_extra_files' => json_encode(['/compose.override.yaml'])])->save();
    $merged = "services:\n  app:\n    image: app\n    environment:\n      - APP_ENV=dev\n      - APP_URL=\${APP_URL}\n";
    checkoutOnNode(repositoryFiles(), ['assets/front'], ['wiki'], $merged);

    previewJobCall($world['job'], 'load_compose_file_from_checkout');
    $application = $world['application']->fresh();
    $repository = ComposeFiles::of($application);
    $log = implode("\n", previewJobLog($world['job']));

    // Quoted for the shell of the server as the commands tested through docker exec (ComposeFilesTest).
    [$uuid, $basedir, $workdir] = [previewJobState($world['job'], 'deployment_uuid'), previewJobState($world['job'], 'basedir'), previewJobState($world['job'], 'workdir')];
    expect(implode("\n", $GLOBALS['nodeCommands']))
        ->toContain(GitCheckout::exec($uuid, ComposeFiles::listCommand($basedir)))
        ->toContain(GitCheckout::exec($uuid, ComposeFiles::mergeCommand($workdir, ["{$basedir}/compose.yaml", "{$basedir}/compose.override.yaml"])));

    expect(mergeCommands())->toHaveCount(1)
        ->and(mergeCommands()[0])->toMatch('#compose\.yaml.+-f .+compose\.override\.yaml.+config --no-interpolate --no-path-resolution --no-normalize#')
        ->and(mergeCommands()[0])->not->toContain('compose.prod.yaml')
        ->and($application->docker_compose_raw)->toBe(trim($merged))
        ->and($application->environment_variables()->where('key', 'APP_URL')->first()?->value)->toBe('https://app.example.com')
        ->and($repository['next'])->toBe(['/compose.override.yaml', '/compose.prod.yaml'])
        ->and($repository['merged'])->toBe(['/compose.override.yaml'])
        ->and($repository['projects'])->toBe([['root' => 'assets/front', 'compose' => 'assets/front/compose.yaml', 'files' => ['assets/front/compose.yaml'], 'submodule' => 'assets/front']])
        ->and($repository['unseen'])->toBe(['wiki'])
        ->and($repository['environment']['services']['app']['value'])->toBe('dev')
        ->and($repository['environment']['services']['app']['chain'][2])->toBe(['file' => '.env.dev', 'present' => true])
        ->and($repository['environment']['files']['.env']['APP_SECRET'])->toBe('••••')
        ->and(json_encode($repository))->not->toContain('synthetic-secret')
        ->and($log)->toContain('Merged compose.override.yaml over compose.yaml with Docker Compose')
        ->and($log)->toContain('The variables APP_URL of the compose file have the values of the .env of the repository')
        ->and($log)->toContain('Other projects in the repository, each with its own root, compose and .env files: /assets/front (submodule).');
});

it('reads the merged compose file in the syntax Docker Compose writes: long ports, volumes and dependencies', function () {
    $world = previewJobWorld(0);
    deployingCompose($world);
    $world['application']->forceFill(['docker_compose_extra_files' => json_encode(['/compose.override.yaml'])])->save();
    $merged = <<<'YAML'
networks:
  backend:
    name: backend_network
services:
  app:
    build:
      args:
        NO_DEV: "0"
      context: .
    depends_on:
      database:
        condition: service_healthy
        required: true
    environment:
      - APP_ENV=dev
    networks:
      backend: null
    ports:
      - mode: ingress
        protocol: tcp
        published: "8000"
        target: 8000
    volumes:
      - bind:
          create_host_path: true
        source: ./src
        target: /app/src
        type: bind
  database:
    environment:
      POSTGRES_DB: ${POSTGRES_DB:-app}
    image: postgres:16-alpine
    networks:
      backend: null
    ports:
      - mode: ingress
        protocol: tcp
        published: "5432"
        target: 5432
YAML;
    checkoutOnNode(repositoryFiles(), [], [], $merged);

    previewJobCall($world['job'], 'load_compose_file_from_checkout');

    expect($world['application']->fresh()->docker_compose_raw)->toBe(trim($merged))
        ->and(isDatabaseImage('postgres:16-alpine', Symfony\Component\Yaml\Yaml::parse($merged)['services']['database']))->toBeTrue();
});

it('reads the compose file alone when nothing is chosen, as before', function () {
    $world = previewJobWorld(0);
    deployingCompose($world);
    $files = repositoryFiles();
    unset($files['.env']);
    checkoutOnNode($files);

    previewJobCall($world['job'], 'load_compose_file_from_checkout');

    expect(mergeCommands())->toBe([])
        ->and($world['application']->fresh()->docker_compose_raw)->toBe($files['compose.yaml'])
        ->and(implode("\n", previewJobLog($world['job'])))->not->toContain('Merged')
        ->and(ComposeFiles::of($world['application']->fresh())['environment']['services']['app']['value'])->toBe('prod');
});

it('merges a chosen file only while it is still next to the compose file', function () {
    $world = previewJobWorld(0);
    deployingCompose($world);
    $world['application']->forceFill(['docker_compose_extra_files' => json_encode(['/compose.gone.yaml'])])->save();
    checkoutOnNode(repositoryFiles());

    previewJobCall($world['job'], 'load_compose_file_from_checkout');

    expect(mergeCommands())->toBe([])->and($world['application']->fresh()->docker_compose_raw)->toBe(repositoryFiles()['compose.yaml']);
});

it('stops the deployment when Docker Compose can not merge the chosen files', function () {
    $world = previewJobWorld(0);
    deployingCompose($world);
    $world['application']->forceFill(['docker_compose_extra_files' => json_encode(['/compose.override.yaml'])])->save();
    Process::fake(function (PendingProcess $process) {
        if (str_contains((string) $process->command, 'ls-files --stage')) {
            return Process::result(output: "100644 aa 0\tcompose.yaml\n100644 bb 0\tcompose.override.yaml\n--- populated submodules ---\n");
        }
        if (str_contains((string) $process->command, 'config --no-interpolate')) {
            return Process::result(errorOutput: 'services.app.environment must be a mapping', exitCode: 15);
        }

        return Process::result();
    });

    expect(fn () => previewJobCall($world['job'], 'load_compose_file_from_checkout'))->toThrow(Exception::class, 'services.app.environment must be a mapping');
});

it('deploys an application whose root is a submodule, with its own .env files', function () {
    $world = previewJobWorld(0);
    $world['application']->forceFill(['base_directory' => '/assets/front'])->save();
    (fn () => $this->workdir = "{$this->basedir}/assets/front")->call($world['job']);
    deployingCompose($world);
    checkoutOnNode(repositoryFiles(), ['assets/front']);

    previewJobCall($world['job'], 'load_compose_file_from_checkout');
    $repository = ComposeFiles::of($world['application']->fresh());

    expect($world['application']->fresh()->docker_compose_raw)->toBe(repositoryFiles()['assets/front/compose.yaml'])
        ->and($repository['next'])->toBe([])
        ->and(array_column($repository['projects'], 'root'))->toBe([''])
        // The root of the repository is named as the configuration names it.
        ->and(implode("\n", previewJobLog($world['job'])))->toContain('Other projects in the repository, each with its own root, compose and .env files: /. They are not part of this application')
        ->and($repository['environment']['files'])->toBe(['.env.production' => ['API' => 'https://api.example.com']])
        ->and(\App\Services\Platform\ComposeAnalysis::fresh($world['application'], 'holders'))->toBe(['assets/front']);
});

it('does not change the variables of the application for a pull request', function () {
    $world = previewJobWorld(7);
    deployingCompose($world);
    $world['application']->environment_variables()->create(['key' => 'APP_URL', 'value' => null, 'is_preview' => false]);
    checkoutOnNode(repositoryFiles());

    previewJobCall($world['job'], 'load_compose_file_from_checkout');

    expect($world['application']->fresh()->environment_variables()->where('key', 'APP_URL')->first()->value)->toBe('')
        ->and(ComposeFiles::of($world['application']->fresh()))->toBe([])
        ->and(implode("\n", previewJobLog($world['job'])))->not->toContain('Other projects');
});

it('reads the message of the commit in the repository, also for an application whose root is a submodule', function () {
    $world = previewJobWorld(0);
    $world['application']->forceFill(['base_directory' => '/assets/front'])->save();
    (fn () => $this->workdir = "{$this->basedir}/assets/front")->call($world['job']);
    $GLOBALS['nodeCommands'] = [];
    Process::fake(function (PendingProcess $process) {
        $GLOBALS['nodeCommands'][] = (string) $process->command;

        return Process::result(output: str_contains((string) $process->command, 'git log -1') ? 'Merge pull request #76' : '');
    });

    previewJobCall($world['job'], 'clone_repository');
    $basedir = previewJobState($world['job'], 'basedir');

    expect(collect($GLOBALS['nodeCommands'])->first(fn (string $command) => str_contains($command, 'git log -1')))->toContain("cd {$basedir} && git log -1")
        ->and(collect($GLOBALS['nodeCommands'])->contains(fn (string $command) => str_contains($command, "cd {$basedir}/assets/front && git log")))->toBeFalse();
});
