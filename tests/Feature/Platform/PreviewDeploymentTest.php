<?php

/*
 * The deployment of a preview of a Docker Compose application: its own directory on the server,
 * its services known by their names in the repository (a preview deploys <name>-pr-N), and what
 * it changes of the application (nothing but its own domains).
 */

use App\Jobs\ApplicationDeploymentJob;
use App\Models\Application;
use App\Models\ApplicationDeploymentQueue;
use App\Models\ApplicationPreview;
use App\Models\InstanceSettings;
use App\Models\PrivateKey;
use App\Models\Project;
use App\Models\Server;
use App\Models\StandaloneDocker;
use App\Models\Team;
use App\Services\Platform\RepositoryFiles;
use App\Services\Platform\ServiceProtocols;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Process\PendingProcess;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Visus\Cuid2\Cuid2;

uses(RefreshDatabase::class);

beforeEach(function () {
    Queue::fake();
    Storage::fake('ssh-keys');
    Storage::fake('ssh-mux');
    config(['constants.ssh.mux_enabled' => false]);
    InstanceSettings::query()->firstOrCreate(['id' => 0]);
});

/** @return array{job: ApplicationDeploymentJob, application: Application, preview: ?ApplicationPreview, directory: string} */
function previewJobWorld(int $pullRequestId): array
{
    $team = Team::factory()->create();
    $key = PrivateKey::create(['name' => 'node', 'private_key' => PrivateKey::generateNewKeyPair('ed25519')['private_key'], 'team_id' => $team->id]);
    $server = Server::forceCreate(['uuid' => (string) new Cuid2, 'name' => 'node', 'ip' => '10.0.0.9', 'team_id' => $team->id, 'private_key_id' => $key->id]);
    $destination = StandaloneDocker::withoutEvents(fn () => StandaloneDocker::forceCreate(['uuid' => (string) new Cuid2, 'name' => 'd', 'network' => 'n', 'server_id' => $server->id]));
    $project = Project::forceCreate(['uuid' => (string) new Cuid2, 'name' => 'P', 'team_id' => $team->id]);
    $application = Application::create([
        'name' => 'app', 'git_repository' => 'https://github.com/owner/app', 'git_branch' => 'main', 'build_pack' => 'dockercompose', 'ports_exposes' => '80',
        'docker_compose_raw' => "services:\n  php:\n    image: php:fpm\n    volumes:\n      - .:/app\n  web:\n    image: nginx\n    volumes:\n      - ./public/:/var/www/public\n",
        'environment_id' => $project->environments()->first()->id, 'destination_id' => $destination->id, 'destination_type' => StandaloneDocker::class,
    ]);
    $application->settings->forceFill(['is_preserve_repository_enabled' => true])->save();
    if ($pullRequestId !== 0) {
        ApplicationPreview::forceCreate(['application_id' => $application->id, 'pull_request_id' => $pullRequestId, 'pull_request_html_url' => "https://github.com/owner/app/pull/$pullRequestId"]);
    }
    $queue = ApplicationDeploymentQueue::forceCreate([
        'application_id' => (string) $application->id, 'deployment_uuid' => (string) new Cuid2, 'pull_request_id' => $pullRequestId,
        'server_id' => $server->id, 'destination_id' => (string) $destination->id, 'status' => 'queued', 'commit' => 'HEAD',
    ]);
    $job = new ApplicationDeploymentJob($queue->id);

    return ['job' => $job, 'application' => previewJobState($job, 'application'), 'preview' => $pullRequestId !== 0 ? previewJobState($job, 'preview') : null, 'directory' => application_configuration_dir()."/{$application->uuid}"];
}

function previewJobState(ApplicationDeploymentJob $job, string $property): mixed
{
    return (fn () => $this->{$property})->call($job);
}

function previewJobCall(ApplicationDeploymentJob $job, string $method, mixed ...$arguments): mixed
{
    return (fn () => $this->{$method}(...$arguments))->call($job);
}

/** @return list<string> */
function previewJobLog(ApplicationDeploymentJob $job): array
{
    return collect(json_decode((string) previewJobState($job, 'application_deployment_queue')->fresh()->logs, true))->pluck('output')->all();
}

it('keeps the files and the variables of a preview in its own directory, and those of the main deployment where they were', function () {
    $preview = previewJobWorld(7);
    $main = previewJobWorld(0);

    expect(previewJobState($preview['job'], 'configuration_dir'))->toBe("{$preview['directory']}-pr-7")
        ->and(previewJobState($main['job'], 'configuration_dir'))->toBe($main['directory']);
});

it('copies the checkout of a preview to its own directory, and its other mounts next to the files of the main deployment', function () {
    ['job' => $job, 'directory' => $directory] = previewJobWorld(7);
    (function () {
        $this->start_with_repository_files = true;
        $this->repository_mounts = RepositoryFiles::mounts(['services' => [
            'php' => ['volumes' => ['.:/app']],
            'web' => ['volumes' => ['./public/:/var/www/public', './docker/nginx.conf:/etc/nginx/nginx.conf:ro']],
        ]]);
    })->call($job);
    Process::fake();

    previewJobCall($job, 'sync_repository_files');

    [$helper, $workdir] = [previewJobState($job, 'deployment_uuid'), previewJobState($job, 'workdir')];
    $image = config('constants.coolify.helper_image').':'.instanceSettings()->helper_version;
    $ran = fn (string $command) => Process::assertRan(fn (PendingProcess $process) => str_contains($process->command, $command));

    $ran("mkdir -p $directory-pr-7");
    $ran(RepositoryFiles::syncCommand($helper, $workdir, "$directory-pr-7", $image));
    $ran(RepositoryFiles::mountCopyCommand($helper, "$workdir/public", "$directory/public-pr-7", $image));
    $ran(RepositoryFiles::mountCopyCommand($helper, "$workdir/docker/nginx.conf", "$directory/docker/nginx.conf-pr-7", $image));
    // The checkout never goes to the directory of the main deployment.
    Process::assertDidntRun(fn (PendingProcess $process) => str_contains($process->command, RepositoryFiles::syncCommand($helper, $workdir, $directory, $image)));
    Process::assertRanTimes(fn (PendingProcess $process) => str_contains($process->command, 'docker exec'), 3);
    expect(previewJobState($job, 'repository_files_synced'))->toBeTrue();
});

it('sends to the services of a preview the Host set for them in the application', function () {
    ['job' => $job, 'application' => $application] = previewJobWorld(7);
    $application->forceFill(['docker_compose_domains' => json_encode([
        'nginx' => ['domain' => 'http://app.test', 'upstream_host' => 'localhost'],
        'php_fpm' => ['domain' => '', 'upstream_host' => 'not a host'],
    ])])->saveQuietly();

    expect(previewJobCall($job, 'compose_upstream_hosts', ['nginx-pr-7', 'php-fpm-pr-7', 'web-pr-7']))->toBe(['nginx-pr-7' => 'localhost'])
        ->and(previewJobLog($job))->toContain('Ignored the Host set for service php-fpm-pr-7 ("not a host"): only a name, maybe with a port.');
});

it('routes no service of a preview that the main deployment found not to speak HTTP', function () {
    ['job' => $job, 'application' => $application] = previewJobWorld(7);
    ServiceProtocols::remember($application, [
        'php-fpm' => ['protocol' => 'fastcgi', 'port' => 9000, 'detail' => 'FastCGI'],
        'nginx' => ['protocol' => 'http', 'port' => 80, 'detail' => '200'],
    ], 'abc');

    expect(previewJobCall($job, 'services_without_http', ['php-fpm-pr-7', 'nginx-pr-7', 'php-fpm-pr-8']))->toHaveKeys(['php-fpm-pr-7'])
        ->and(array_keys(previewJobCall($job, 'services_without_http', ['php-fpm-pr-7', 'nginx-pr-7', 'php-fpm-pr-8'])))->toBe(['php-fpm-pr-7']);
});

it('leaves what the services of the application are to its main deployment', function () {
    $preview = previewJobWorld(7);
    $main = previewJobWorld(0);
    $fastcgi = ['protocol' => 'fastcgi', 'port' => 9000, 'detail' => 'FastCGI'];

    previewJobCall($preview['job'], 'remember_compose_services', ['php-fpm-pr-7' => $fastcgi]);
    previewJobCall($main['job'], 'remember_compose_services', ['php-fpm' => $fastcgi]);

    expect($preview['application']->fresh()->compose_analysis)->toBeNull()
        ->and(ServiceProtocols::of($main['application']->fresh()))->toHaveKey('php-fpm');
});

it('removes the domain a preview has for a service that does not speak HTTP, never the application\'s', function () {
    ['job' => $job, 'application' => $application, 'preview' => $preview] = previewJobWorld(7);
    $application->forceFill(['docker_compose_domains' => json_encode(['php_fpm' => ['domain' => 'http://app.test'], 'nginx' => ['domain' => 'http://web.test']])])->saveQuietly();
    $preview->forceFill(['docker_compose_domains' => json_encode(['php_fpm' => ['domain' => 'http://7.app.test'], 'nginx' => ['domain' => 'http://7.web.test']])])->saveQuietly();

    previewJobCall($job, 'remove_compose_domains', ['php-fpm-pr-7']);

    expect(json_decode($preview->fresh()->docker_compose_domains, true))->toBe(['nginx' => ['domain' => 'http://7.web.test']])
        ->and(json_decode($application->fresh()->docker_compose_domains, true))->toHaveKeys(['php_fpm', 'nginx'])
        ->and(previewJobLog($job))->toContain('Removed the domains of services that do not speak HTTP (set them again if a probe was wrong): php-fpm: http://7.app.test.');
});

it('removes the domain the application has for a service that does not speak HTTP in its main deployment', function () {
    ['job' => $job, 'application' => $application] = previewJobWorld(0);
    $application->forceFill(['docker_compose_domains' => json_encode(['php_fpm' => ['domain' => 'http://app.test'], 'nginx' => ['domain' => 'http://web.test']])])->saveQuietly();

    previewJobCall($job, 'remove_compose_domains', ['php-fpm']);

    expect(json_decode($application->fresh()->docker_compose_domains, true))->toBe(['nginx' => ['domain' => 'http://web.test']]);
});

it('records what a preview mounts inside the directory of the application, across its deployments', function () {
    ['job' => $job, 'preview' => $preview, 'directory' => $directory] = previewJobWorld(7);
    $preview->forceFill(['server_paths' => json_encode(["$directory/old-pr-7"])])->saveQuietly();
    $compose = ['services' => ['web-pr-7' => ['volumes' => ["$directory/public-pr-7:/var/www/public", "$directory-pr-7:/app", '/srv/data:/data']]]];

    previewJobCall($job, 'record_preview_paths', $compose);
    previewJobCall($job, 'record_preview_paths', $compose);

    expect(json_decode($preview->fresh()->server_paths, true))->toBe(["$directory/old-pr-7", "$directory/public-pr-7"]);
});

it('records nothing for the main deployment', function () {
    ['job' => $job, 'directory' => $directory] = previewJobWorld(0);

    previewJobCall($job, 'record_preview_paths', ['services' => ['web' => ['volumes' => ["$directory/public-pr-7:/var/www/public"]]]]);

    expect(ApplicationPreview::query()->whereNotNull('server_paths')->count())->toBe(0);
});

it('knows the services of a preview by their names in the repository', function (int $pr, string $service, string $expected) {
    expect(previewJobCall(previewJobWorld($pr)['job'], 'original_service_name', $service))->toBe($expected);
})->with([
    'service of the preview' => [7, 'php-fpm-pr-7', 'php-fpm'],
    'suffix twice' => [7, 'a-pr-7-pr-7', 'a-pr-7'],
    'another preview' => [7, 'php-pr-70', 'php-pr-70'],
    'no suffix' => [7, 'php', 'php'],
    'main deployment' => [0, 'php-pr-7', 'php-pr-7'],
]);

it('checks the Composer dependencies of the service of a preview where it mounts the repository', function () {
    ['job' => $job] = previewJobWorld(7);
    (fn () => $this->repository_mounts = RepositoryFiles::mounts(['services' => ['php' => ['volumes' => ['.:/app']]]]))->call($job);
    Process::fake(function (PendingProcess $process) {
        return match (true) {
            str_contains($process->command, 'for path in') => Process::result(output: 'composer.json'),
            str_contains($process->command, 'base64 <') && str_contains($process->command, 'composer.json') => Process::result(output: base64_encode(json_encode(['require' => ['php' => '>=8.1']]))),
            str_contains($process->command, "docker exec 'php-pr-7-1' sh -c") => Process::result(output: "runs-php\nphpversion=8.3.0\nextensions=json\ncomposer=Composer version 2.7.1"),
            default => Process::result(),
        };
    });

    previewJobCall($job, 'check_composer_dependencies', [
        ['service' => 'php-pr-7', 'name' => 'php-pr-7-1', 'state' => 'running'],
        // Another preview's container of the same service is not this deployment's.
        ['service' => 'php-pr-8', 'name' => 'php-pr-8-1', 'state' => 'running'],
    ]);

    expect(collect(previewJobLog($job))->filter(fn (string $line) => str_starts_with($line, 'Service php: /app/vendor/autoload.php does not exist in the container'))->count())->toBe(1);
    Process::assertDidntRun(fn (PendingProcess $process) => str_contains($process->command, "docker exec 'php-pr-8-1'"));
});
