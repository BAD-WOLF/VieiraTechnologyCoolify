<?php

/*
 * A preview of a Docker Compose application keeps its files where the parser mounts them for it
 * (its own directory for ".", <path>-pr-N for the other paths), never over the files of the
 * main deployment, and they go with it.
 */

use App\Models\Application;
use App\Models\ApplicationPreview;
use App\Models\InstanceSettings;
use App\Models\PrivateKey;
use App\Models\Project;
use App\Models\Server;
use App\Models\StandaloneDocker;
use App\Models\Team;
use App\Services\Platform\RepositoryFiles;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Process\PendingProcess;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Visus\Cuid2\Cuid2;

uses(RefreshDatabase::class);

beforeEach(function () {
    // The parser records the mounted files; writing them on the server is a job for the server.
    Queue::fake();
    Storage::fake('ssh-keys');
    Storage::fake('ssh-mux');
    config(['constants.ssh.mux_enabled' => false]);
    InstanceSettings::query()->firstOrCreate(['id' => 0]);
});

const PREVIEW_COMPOSE = "services:\n  php:\n    image: php:fpm\n    volumes:\n      - .:/app\n  web:\n    image: nginx\n    volumes:\n      - ./docker/nginx.conf:/etc/nginx/nginx.conf:ro\n      - ./public/:/var/www/public\n";

function previewWorld(string $buildPack = 'dockercompose'): array
{
    $team = Team::factory()->create();
    $key = PrivateKey::create(['name' => 'node', 'private_key' => PrivateKey::generateNewKeyPair('ed25519')['private_key'], 'team_id' => $team->id]);
    $server = Server::forceCreate(['uuid' => (string) new Cuid2, 'name' => 'node', 'ip' => '10.0.0.9', 'team_id' => $team->id, 'private_key_id' => $key->id]);
    $destination = StandaloneDocker::withoutEvents(fn () => StandaloneDocker::forceCreate(['uuid' => (string) new Cuid2, 'name' => 'd', 'network' => 'n', 'server_id' => $server->id]));
    $project = Project::forceCreate(['uuid' => (string) new Cuid2, 'name' => 'P', 'team_id' => $team->id]);
    $application = Application::create([
        'name' => 'app', 'git_repository' => 'https://github.com/owner/app', 'git_branch' => 'main', 'build_pack' => $buildPack, 'ports_exposes' => '80',
        'docker_compose_raw' => PREVIEW_COMPOSE,
        'environment_id' => $project->environments()->first()->id, 'destination_id' => $destination->id, 'destination_type' => StandaloneDocker::class,
    ]);
    $preview = ApplicationPreview::forceCreate(['application_id' => $application->id, 'pull_request_id' => 7, 'pull_request_html_url' => 'https://github.com/owner/app/pull/7']);

    return ['application' => $application->fresh(), 'preview' => $preview, 'directory' => application_configuration_dir()."/{$application->uuid}"];
}

/** @return list<string> */
function bindSources(iterable $parsed): array
{
    return collect(data_get(collect($parsed)->toArray(), 'services'))->flatMap(fn ($service) => collect(data_get($service, 'volumes', []))
        ->map(fn ($volume) => is_array($volume) ? $volume['source'] ?? null : explode(':', $volume)[0]))->filter()->values()->all();
}

it('copies the paths of a preview where the parser mounts them, and keeps its files in the directory the parser mounts for "."', function () {
    ['application' => $application, 'preview' => $preview, 'directory' => $directory] = previewWorld();

    $parsed = $application->parse(pull_request_id: 7, preview_id: $preview->id);
    $sources = bindSources($parsed);
    $copies = RepositoryFiles::previewCopies(RepositoryFiles::mounts(['services' => ['php' => ['volumes' => ['.:/app']], 'web' => ['volumes' => ['./docker/nginx.conf:/etc/nginx/nginx.conf:ro', './public/:/var/www/public']]]]), $directory, 7);

    expect($sources)->toHaveCount(3)
        ->and($sources)->toEqualCanonicalizing([RepositoryFiles::serverDirectory($application, 7), ...array_keys($copies)])
        ->and(RepositoryFiles::serverDirectory($application, 7))->toBe("$directory-pr-7")
        // None of them is the directory the main deployment mounts.
        ->and($sources)->not->toContain($directory)
        // What its deployment records to remove with it.
        ->and(RepositoryFiles::previewSources(convertToArray($parsed), $directory, 7))->toEqualCanonicalizing(array_keys($copies));
});

it('removes the files of a preview from the server with it', function () {
    ['application' => $application, 'preview' => $preview, 'directory' => $directory] = previewWorld();
    $preview->forceFill(['server_paths' => json_encode(["$directory/public-pr-7", "$directory/assets-pr-7"])])->save();
    Process::fake();

    $preview->forceDelete();

    Process::assertRan(fn (PendingProcess $process) => str_contains($process->command, "rm -rf -- '$directory-pr-7'")
        && str_contains($process->command, "test -d '$directory' && docker run --rm --network none -v '$directory:/repo' --entrypoint rm")
        && str_contains($process->command, "'/repo/public-pr-7' '/repo/assets-pr-7' '/repo/docker/nginx.conf-pr-7' '/repo/docker-compose-pr-7.yaml' '/repo/.hostrema-compose-pr-7.yaml'"));
    // Never the directory of the main deployment.
    Process::assertDidntRun(fn (PendingProcess $process) => str_contains($process->command, "rm -rf -- '$directory'") || str_contains($process->command, "rm -rf $directory\n"));
});

it('removes nothing of the main deployment with the preview of another build pack', function () {
    ['preview' => $preview] = previewWorld('dockerfile');
    Process::fake();

    $preview->forceDelete();

    Process::assertDidntRun(fn (PendingProcess $process) => str_contains($process->command, 'rm -rf'));
});

it('keeps the deletion of a preview going when its server cannot be reached', function () {
    ['preview' => $preview] = previewWorld();
    config(['constants.ssh.max_retries' => 1, 'constants.ssh.retry_base_delay' => 0]);
    Process::fake(['*' => Process::result(errorOutput: 'ssh: connect to host 10.0.0.9 port 22: Connection timed out', exitCode: 255)]);

    $preview->forceDelete();

    expect(ApplicationPreview::withTrashed()->find($preview->id))->toBeNull();
});

it('removes the directories of the previews with the configuration of the application', function () {
    ['application' => $application, 'directory' => $directory] = previewWorld();
    Process::fake();

    $application->deleteConfigurations();

    Process::assertRan(fn (PendingProcess $process) => str_contains($process->command, "rm -rf $directory\nrm -rf $directory-pr-[0-9]*"));
});
