<?php

/*
 * A deployment job of a Docker Compose application (the main deployment or a preview), built as
 * the queue builds it, for the tests of its steps: its server is never reached (Process::fake).
 */

use App\Jobs\ApplicationDeploymentJob;
use App\Models\Application;
use App\Models\ApplicationDeploymentQueue;
use App\Models\ApplicationPreview;
use App\Models\PrivateKey;
use App\Models\Project;
use App\Models\Server;
use App\Models\StandaloneDocker;
use App\Models\Team;
use Visus\Cuid2\Cuid2;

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
