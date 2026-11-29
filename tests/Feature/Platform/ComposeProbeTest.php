<?php

/*
 * After "docker compose up", each port the proxy routes is probed for what it speaks. A container
 * runs before its server listens: a port that does not answer yet is probed again for a while.
 */

use App\Models\InstanceSettings;
use App\Services\Platform\ServiceProtocols;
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

function probedCompose(): array
{
    return ['services' => ['php-fpm' => ['labels' => [
        'traefik.enable=true',
        'traefik.http.routers.http-0-app-php-fpm.rule=Host(`php.example.com`) && PathPrefix(`/`)',
        'traefik.http.services.http-0-app-php-fpm.loadbalancer.server.port=9001',
    ]]]];
}

/**
 * A server whose probes answer $answers in turn (the last one from then on).
 *
 * @param  list<string>  $answers  outputs of resources/scripts/probe-service.sh
 * @return Closure(): int how many probes ran
 */
function probingServer(array $answers): Closure
{
    $count = 0;
    Process::fake(function (PendingProcess $process) use (&$count, $answers) {
        if (str_contains($process->command, 'probe-service.sh')) {
            return Process::result(output: $answers[min($count++, count($answers) - 1)]);
        }

        return Process::result();
    });

    return function () use (&$count): int {
        return $count;
    };
}

const PROBED_CONTAINERS = [['service' => 'php-fpm', 'name' => 'php-fpm-1', 'state' => 'running']];

it('probes again a port that does not answer yet, until its server listens', function () {
    ['job' => $job, 'application' => $application] = previewJobWorld(0);
    (fn () => $this->probe_interval = 0)->call($job);
    $probes = probingServer(['protocol closed', 'protocol silent', 'protocol fastcgi FastCGI']);

    previewJobCall($job, 'check_compose_routes', probedCompose(), PROBED_CONTAINERS);

    expect($probes())->toBe(3)
        ->and(collect(previewJobLog($job))->contains(fn (string $line) => str_starts_with($line, 'Service php-fpm speaks FastCGI on port 9001, not HTTP')))->toBeTrue()
        ->and(collect(previewJobLog($job))->contains(fn (string $line) => str_contains($line, 'does not listen on port 9001')))->toBeFalse()
        ->and(ServiceProtocols::of($application->fresh())['php-fpm']['protocol'])->toBe('fastcgi');
});

it('does not wait for a port that answers', function () {
    ['job' => $job] = previewJobWorld(0);
    $probes = probingServer(["protocol http 200\nstatus php.example.com 200\nstatus localhost 200"]);

    previewJobCall($job, 'check_compose_routes', probedCompose(), PROBED_CONTAINERS);

    expect($probes())->toBe(1);
});

it('tells a port that never answers once the servers had the time to start', function () {
    ['job' => $job] = previewJobWorld(0);
    (fn () => $this->probe_wait = 0)->call($job);
    $probes = probingServer(['protocol closed']);

    previewJobCall($job, 'check_compose_routes', probedCompose(), PROBED_CONTAINERS);

    expect($probes())->toBe(1)
        ->and(collect(previewJobLog($job))->contains(fn (string $line) => str_starts_with($line, 'Service php-fpm does not listen on port 9001')))->toBeTrue();
});
