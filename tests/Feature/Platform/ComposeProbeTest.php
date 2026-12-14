<?php

/*
 * After "docker compose up", each port the proxy routes is probed for what it speaks. A container
 * runs before its server listens: a port that does not answer yet is probed again for a while.
 * What the probes find is fixed in the same deployment, and said so: a service that does not
 * speak HTTP (found twice) loses its domain and its route, an HTTP server that serves another name
 * than its domain gets that name as its Host. What the user sets afterwards always wins.
 */

use App\Models\InstanceSettings;
use App\Services\Platform\ServiceProtocols;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Process\PendingProcess;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\Yaml\Yaml;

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
    $GLOBALS['probedCommands'] = [];
    Process::fake(function (PendingProcess $process) use (&$count, $answers) {
        $GLOBALS['probedCommands'][] = (string) $process->command;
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

/** A stack whose nginx the proxy routes (web.example.com), and that a worker depends on. */
function webCompose(string $service = 'nginx'): array
{
    return ['services' => [
        $service => ['image' => 'nginx', 'labels' => [
            'traefik.enable=true',
            "traefik.http.routers.http-0-app-{$service}.rule=Host(`web.example.com`) && PathPrefix(`/`)",
            "traefik.http.services.http-0-app-{$service}.loadbalancer.server.port=80",
        ]],
        'worker' => ['image' => 'worker', 'depends_on' => [$service]],
    ]];
}

/** The job as after "docker compose up -d": the deployment can start services again. */
function startedJob(array $world): \App\Jobs\ApplicationDeploymentJob
{
    (fn () => [$this->compose_up = ['docker compose --project-name app up -d', false], $this->probe_interval = 0])->call($world['job']);

    return $world['job'];
}

/** @return array<string, mixed> the Docker Compose file the deployment started last */
function startedCompose(\App\Jobs\ApplicationDeploymentJob $job): array
{
    return Yaml::parse((string) base64_decode((string) previewJobState($job, 'docker_compose_base64')));
}

/**
 * A node where each port of a service answers its own protocol, and the container exposes
 * $exposed (as docker inspect lists them).
 *
 * @param  array<int, string>  $byPort  what the probe prints, by port
 */
function probingPorts(array $byPort, string $exposed): void
{
    $GLOBALS['probedCommands'] = [];
    Process::fake(function (PendingProcess $process) use ($byPort, $exposed) {
        $command = (string) $process->command;
        $GLOBALS['probedCommands'][] = $command;
        if (str_contains($command, 'ExposedPorts')) {
            return Process::result(output: $exposed);
        }
        if (str_contains($command, 'probe-service.sh')) {
            foreach ($byPort as $port => $answer) {
                if (str_contains($command, "'\\''{$port}'\\''")) {
                    return Process::result(output: $answer);
                }
            }
        }

        return Process::result();
    });
}

/** A stack whose mail server the proxy routes with a domain without a port (mail.example.com). */
function mailCompose(string $service = 'mailer'): array
{
    return ['services' => [$service => ['image' => 'axllent/mailpit', 'labels' => [
        'traefik.enable=true',
        "traefik.http.routers.http-0-app-{$service}.rule=Host(`mail.example.com`) && PathPrefix(`/`)",
        "traefik.http.routers.http-0-app-{$service}.entryPoints=http",
    ]]]];
}

/** SMTP on 1025, POP3 on 1110 and the web interface on 8025, as Mailpit. */
const MAIL_PORTS = [
    1025 => 'protocol tcp 220 mailpit ESMTP Service ready..',
    1110 => 'protocol tcp +OK Mailpit POP3 server..',
    8025 => "protocol http\nstatus mail.example.com 200\nstatus localhost 200\nstatus mailer 200",
];

function ranUp(): bool
{
    return collect($GLOBALS['probedCommands'] ?? [])->contains(fn (string $command) => str_contains($command, 'docker compose --project-name app up -d'));
}

it('probes again a port that does not answer yet, until its server listens', function () {
    ['job' => $job, 'application' => $application] = previewJobWorld(0);
    (fn () => $this->probe_interval = 0)->call($job);
    $probes = probingServer(['protocol closed', 'protocol silent', 'protocol fastcgi FastCGI']);

    previewJobCall($job, 'check_compose_routes', probedCompose(), PROBED_CONTAINERS);

    // The third answers FastCGI, and a fourth confirms it.
    expect($probes())->toBe(4)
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

it('tells a port its container exposes that does not listen yet from a port only the domain names', function (?int $domainPort, string $exposed, string $message) {
    ['job' => $job] = previewJobWorld(0);
    (fn () => $this->probe_wait = 0)->call($job);
    $GLOBALS['probedCommands'] = [];
    Process::fake(function (PendingProcess $process) use ($exposed) {
        $GLOBALS['probedCommands'][] = (string) $process->command;
        if (str_contains($process->command, 'probe-service.sh')) {
            return Process::result(output: 'protocol closed');
        }
        if (str_contains($process->command, '.Config.ExposedPorts')) {
            return Process::result(output: $exposed);
        }

        return Process::result();
    });
    $labels = ['traefik.enable=true', 'traefik.http.routers.http-0-app-app.rule=Host(`app.example.com`) && PathPrefix(`/`)'];
    if ($domainPort !== null) {
        $labels[] = "traefik.http.services.http-0-app-app.loadbalancer.server.port={$domainPort}";
    }

    previewJobCall($job, 'check_compose_routes', ['services' => ['app' => ['labels' => $labels]]], [['service' => 'app', 'name' => 'app-1', 'state' => 'running']]);

    expect(collect(previewJobLog($job))->first(fn (string $line) => str_starts_with($line, 'Service app ')))->toStartWith($message);
})->with([
    'no port in the domain: the one it exposes' => [null, '8000/tcp ', 'Service app was not listening yet on port 8000, the port its container exposes, where the proxy sends app.example.com, 0 seconds after it started'],
    'the port it exposes in the domain' => [8000, '8000/tcp 9000/tcp ', 'Service app was not listening yet on port 8000, the port its container exposes'],
    'a port only the domain names' => [8001, '8000/tcp ', 'Service app does not listen on port 8001, where the proxy sends app.example.com: set the port in the domain'],
    // Nothing exposed: port 80 is the default of the proxy, not a port of the container.
    'no port in the domain, none exposed' => [null, '', 'Service app does not listen on port 80, where the proxy sends app.example.com: set the port in the domain'],
]);

it('does not check the port of a domain when Docker can not tell the ports of the container', function () {
    ['job' => $job] = previewJobWorld(0);
    (fn () => $this->probe_wait = 0)->call($job);
    $GLOBALS['probedCommands'] = [];
    Process::fake(function (PendingProcess $process) {
        $GLOBALS['probedCommands'][] = (string) $process->command;
        if (str_contains($process->command, '.Config.ExposedPorts')) {
            return Process::result(errorOutput: 'Error response from daemon: No such object: app-1', exitCode: 1);
        }

        return Process::result(output: 'protocol closed');
    });
    $labels = ['traefik.enable=true', 'traefik.http.routers.http-0-app-app.rule=Host(`app.example.com`) && PathPrefix(`/`)'];

    previewJobCall($job, 'check_compose_routes', ['services' => ['app' => ['labels' => $labels]]], [['service' => 'app', 'name' => 'app-1', 'state' => 'running']]);

    expect(previewJobLog($job))->toContain('The ports service app exposes could not be read from Docker, so the port its domain goes to was not checked.')
        ->and(collect(previewJobLog($job))->contains(fn (string $line) => str_starts_with($line, 'Service app ')))->toBeFalse()
        ->and(collect($GLOBALS['probedCommands'])->contains(fn (string $command) => str_contains($command, 'probe-service.sh')))->toBeFalse();
});

it('keeps the domain of a service that answers otherwise when probed again', function () {
    $world = previewJobWorld(0);
    $job = startedJob($world);
    $world['application']->forceFill(['docker_compose_domains' => json_encode(['php_fpm' => ['domain' => 'http://php.example.com']])])->saveQuietly();
    $probes = probingServer(['protocol tcp HTTP/1.1 200 OK', "protocol http\nstatus php.example.com 200\nstatus localhost 200\nstatus php-fpm 200"]);

    previewJobCall($job, 'check_compose_routes', probedCompose(), PROBED_CONTAINERS);

    expect($probes())->toBe(2)
        ->and(previewJobLog($job))->toContain('Service php-fpm answered on port 9001 as tcp, then as http: only the last answer counts, and its domain stays.')
        ->and(json_decode((string) $world['application']->fresh()->docker_compose_domains, true))->toBe(['php_fpm' => ['domain' => 'http://php.example.com']])
        ->and(ServiceProtocols::of($world['application']->fresh())['php-fpm']['protocol'])->toBe('http')
        ->and(ranUp())->toBeFalse();
});

it('takes the domain and the route from a service found twice not to speak HTTP, in the same deployment', function () {
    $world = previewJobWorld(0);
    $job = startedJob($world);
    $world['application']->forceFill(['docker_compose_domains' => json_encode(['php_fpm' => ['domain' => 'http://php.example.com', 'upstream_host' => 'localhost']])])->saveQuietly();
    $compose = probedCompose();
    $compose['services']['nginx'] = ['image' => 'nginx', 'depends_on' => ['php-fpm']];
    probingServer(['protocol fastcgi']);

    previewJobCall($job, 'check_compose_routes', $compose, PROBED_CONTAINERS);

    expect(startedCompose($job)['services']['php-fpm']['labels'])->toBe([])
        ->and(ranUp())->toBeTrue()
        // What else the user set for it stays; the domain is kept for "Route it again".
        ->and(json_decode((string) $world['application']->fresh()->docker_compose_domains, true))->toBe(['php_fpm' => ['upstream_host' => 'localhost']])
        ->and(ServiceProtocols::of($world['application']->fresh())['php-fpm'])->toMatchArray(['protocol' => 'fastcgi', 'removed_domain' => 'http://php.example.com'])
        ->and(previewJobLog($job))->toContain('Fixed automatically: removed the domains of services that do not speak HTTP: php-fpm: http://php.example.com. If a probe was wrong, "Route it again" next to the service, in Domains, gives the domain back.')
        ->and(previewJobLog($job))->toContain('Started php-fpm again without a route of the proxy.')
        ->and(previewJobLog($job))->toContain('Restarted nginx, which depend on them, so they reach their new containers.');
});

it('keeps the domain of a service the user routes again, telling what its port answers', function () {
    $world = previewJobWorld(0);
    $job = startedJob($world);
    $world['application']->forceFill(['docker_compose_domains' => json_encode(['php_fpm' => ['domain' => 'http://php.example.com']])])->saveQuietly();
    ServiceProtocols::remember($world['application'], ['php-fpm' => ['protocol' => 'fastcgi', 'port' => 9001, 'detail' => '']], 'abc');
    ServiceProtocols::routeAgain($world['application'], 'php-fpm');
    (fn () => $this->application->refresh())->call($job);
    probingServer(['protocol fastcgi']);

    expect(previewJobCall($job, 'services_without_http', ['php-fpm']))->toBe([]);
    previewJobCall($job, 'check_compose_routes', probedCompose(), PROBED_CONTAINERS);

    expect(ranUp())->toBeFalse()
        ->and(json_decode((string) $world['application']->fresh()->docker_compose_domains, true))->toBe(['php_fpm' => ['domain' => 'http://php.example.com']])
        ->and(collect(previewJobLog($job))->contains(fn (string $line) => str_contains($line, 'It keeps its domain (php.example.com), as you route it again: remove the domain if the probe is right')))->toBeTrue()
        ->and(ServiceProtocols::routedByUser($world['application']->fresh(), 'php-fpm'))->toBeTrue();
});

it('sends the Host its HTTP server serves to a service that serves none of the names of its domain, in the same deployment', function () {
    $world = previewJobWorld(0);
    $job = startedJob($world);
    $world['application']->forceFill(['docker_compose_domains' => json_encode(['nginx' => ['domain' => 'http://web.example.com']])])->saveQuietly();
    probingServer(["protocol http\nstatus web.example.com 404\nstatus localhost 500\nstatus nginx 404"]);

    previewJobCall($job, 'check_compose_routes', webCompose(), [['service' => 'nginx', 'name' => 'nginx-1', 'state' => 'running']]);
    $middleware = 'hostrema-host-nginx-'.strtolower($world['application']->uuid);

    expect(json_decode((string) $world['application']->fresh()->docker_compose_domains, true))->toBe(['nginx' => ['domain' => 'http://web.example.com', 'upstream_host' => 'localhost']])
        ->and(ServiceProtocols::of($world['application']->fresh())['nginx'])->toMatchArray(['protocol' => 'http', 'upstream_host_set' => 'localhost'])
        ->and(startedCompose($job)['services']['nginx']['labels'])->toContain("traefik.http.middlewares.{$middleware}.headers.customrequestheaders.Host=localhost")
        ->and(startedCompose($job)['services']['nginx']['labels'])->toContain("traefik.http.routers.http-0-app-nginx.middlewares={$middleware}")
        ->and(ranUp())->toBeTrue()
        ->and(previewJobLog($job))->toContain('Fixed automatically: service nginx answers 404 for web.example.com but 500 for localhost on port 80: its HTTP server does not serve the domain. The proxy now sends it Host: localhost, and the name the browser used in X-Forwarded-Host. Change or clear "Host sent to nginx" next to its domain: an application that builds its links from the Host sees localhost.')
        // What the domain answers now: the error of the application behind it, told as such.
        ->and(previewJobLog($job))->toContain('Service nginx answers 500 for localhost on port 80: its HTTP server is up, but the application behind it fails. Its log says why.')
        ->and(previewJobLog($job))->toContain('Started nginx again with the Host its HTTP server serves.')
        ->and(previewJobLog($job))->toContain('Restarted worker, which depend on them, so they reach their new containers.')
        ->and(collect(previewJobLog($job))->contains(fn (string $line) => str_contains($line, 'its HTTP server does not serve the domain (it serves other names')))->toBeFalse();
});

it('does not set again a Host the user cleared, and only tells why the domain answers 404', function () {
    $world = previewJobWorld(0);
    $job = startedJob($world);
    $world['application']->forceFill(['docker_compose_domains' => json_encode(['nginx' => ['domain' => 'http://web.example.com', 'upstream_host' => '']])])->saveQuietly();
    ServiceProtocols::rememberFix($world['application'], 'upstream_host_set', ['nginx' => 'localhost']);
    (fn () => $this->application->refresh())->call($job);
    probingServer(["protocol http\nstatus web.example.com 404\nstatus localhost 200\nstatus nginx 404"]);

    previewJobCall($job, 'check_compose_routes', webCompose(), [['service' => 'nginx', 'name' => 'nginx-1', 'state' => 'running']]);

    expect(ranUp())->toBeFalse()
        ->and(json_decode((string) $world['application']->fresh()->docker_compose_domains, true))->toBe(['nginx' => ['domain' => 'http://web.example.com', 'upstream_host' => '']])
        ->and(collect(previewJobLog($job))->contains(fn (string $line) => str_starts_with($line, 'Service nginx answers 404 for web.example.com but 200 for localhost on port 80') && str_contains($line, 'set "Host sent to nginx" to localhost')))->toBeTrue()
        ->and(collect(previewJobLog($job))->contains(fn (string $line) => str_starts_with($line, 'Fixed automatically')))->toBeFalse();
});

it('fixes the Host of a service of a preview in the preview only', function () {
    $world = previewJobWorld(7);
    $job = startedJob($world);
    $world['application']->forceFill(['docker_compose_domains' => json_encode(['nginx' => ['domain' => 'http://web.example.com']])])->saveQuietly();
    probingServer(["protocol http\nstatus web.example.com 404\nstatus localhost 200\nstatus nginx-pr-7 404"]);

    previewJobCall($job, 'check_compose_routes', webCompose('nginx-pr-7'), [['service' => 'nginx-pr-7', 'name' => 'nginx-pr-7-1', 'state' => 'running']]);
    $middleware = 'hostrema-host-nginx-pr-7-'.strtolower($world['application']->uuid).'-pr-7';

    expect(startedCompose($job)['services']['nginx-pr-7']['labels'])->toContain("traefik.http.middlewares.{$middleware}.headers.customrequestheaders.Host=localhost")
        ->and(json_decode((string) $world['application']->fresh()->docker_compose_domains, true))->toBe(['nginx' => ['domain' => 'http://web.example.com']])
        ->and($world['application']->fresh()->compose_analysis)->toBeNull()
        ->and(collect(previewJobLog($job))->contains(fn (string $line) => str_starts_with($line, 'Fixed automatically: service nginx-pr-7 answers 404 for web.example.com but 200 for localhost') && str_ends_with($line, '(in this preview; the application keeps its settings).')))->toBeTrue();
});

it('sends a domain without a port to the port that speaks HTTP when the lowest one does not, in the same deployment', function () {
    $world = previewJobWorld(0);
    $job = startedJob($world);
    $world['application']->forceFill(['docker_compose_domains' => json_encode(['mailer' => ['domain' => 'http://mail.example.com']])])->saveQuietly();
    probingPorts(MAIL_PORTS, '1025/tcp 1110/tcp 8025/tcp ');

    previewJobCall($job, 'check_compose_routes', mailCompose(), [['service' => 'mailer', 'name' => 'mailer-1', 'state' => 'running']]);
    $log = previewJobLog($job);

    // Before, its domain was removed: a proxy goes to the lowest port, the SMTP one.
    expect(json_decode((string) $world['application']->fresh()->docker_compose_domains, true))->toBe(['mailer' => ['domain' => 'http://mail.example.com:8025']])
        ->and(startedCompose($job)['services']['mailer']['labels'])->toContain('traefik.http.routers.http-0-app-mailer.service=http-0-app-mailer')
        ->and(startedCompose($job)['services']['mailer']['labels'])->toContain('traefik.http.services.http-0-app-mailer.loadbalancer.server.port=8025')
        ->and(ranUp())->toBeTrue()
        ->and(ServiceProtocols::of($world['application']->fresh())['mailer'])->toMatchArray(['protocol' => 'http', 'port' => 8025])
        ->and($log)->toContain('Fixed automatically: service mailer: a domain without a port goes to the lowest port the container exposes, 1025, which speaks another protocol (it answered "220 mailpit ESMTP Service ready.."), and port 8025 speaks HTTP: its domain goes there now (mail.example.com:8025, a port of the container: the address does not change). Change the port in its domain, in Domains, to send it elsewhere.')
        ->and($log)->toContain('Started mailer again with its domain on the port that speaks HTTP.')
        ->and(collect($log)->contains(fn (string $line) => str_contains($line, 'does not speak HTTP') || str_contains($line, 'removed the domains')))->toBeFalse();
});

it('routes the web interface of a service the user routes again, instead of its SMTP port', function () {
    $world = previewJobWorld(0);
    $job = startedJob($world);
    $world['application']->forceFill(['docker_compose_domains' => json_encode(['mailer' => ['domain' => 'http://mail.example.com']])])->saveQuietly();
    ServiceProtocols::remember($world['application'], ['mailer' => ['protocol' => 'tcp', 'port' => 1025, 'detail' => '220 mailpit ESMTP Service ready..']], 'abc');
    ServiceProtocols::routeAgain($world['application'], 'mailer');
    (fn () => $this->application->refresh())->call($job);
    probingPorts(MAIL_PORTS, '1025/tcp 1110/tcp 8025/tcp ');

    previewJobCall($job, 'check_compose_routes', mailCompose(), [['service' => 'mailer', 'name' => 'mailer-1', 'state' => 'running']]);

    expect(json_decode((string) $world['application']->fresh()->docker_compose_domains, true))->toBe(['mailer' => ['domain' => 'http://mail.example.com:8025']])
        // What it found replaces the SMTP port: the configuration shows its domain again, without a warning.
        ->and(ServiceProtocols::notHttp($world['application']->fresh(), 'mailer'))->toBeNull()
        ->and(ServiceProtocols::of($world['application']->fresh())['mailer'])->toMatchArray(['protocol' => 'http', 'port' => 8025]);
});

it('leaves a domain where the lowest port speaks HTTP, or that has a port of its own', function () {
    $world = previewJobWorld(0);
    $job = startedJob($world);
    $world['application']->forceFill(['docker_compose_domains' => json_encode(['mailer' => ['domain' => 'http://mail.example.com']])])->saveQuietly();
    probingPorts([80 => "protocol http\nstatus mail.example.com 200\nstatus localhost 200\nstatus mailer 200", 1025 => MAIL_PORTS[1025]], '80/tcp 1025/tcp ');

    previewJobCall($job, 'check_compose_routes', mailCompose(), [['service' => 'mailer', 'name' => 'mailer-1', 'state' => 'running']]);

    expect(ranUp())->toBeFalse()
        ->and(json_decode((string) $world['application']->fresh()->docker_compose_domains, true))->toBe(['mailer' => ['domain' => 'http://mail.example.com']]);

    // A port in the domain is the user's choice: only that one is probed.
    $compose = mailCompose();
    $compose['services']['mailer']['labels'][] = 'traefik.http.services.http-0-app-mailer.loadbalancer.server.port=8025';
    probingPorts(MAIL_PORTS, '1025/tcp 1110/tcp 8025/tcp ');
    previewJobCall($job, 'check_compose_routes', $compose, [['service' => 'mailer', 'name' => 'mailer-1', 'state' => 'running']]);

    expect(ranUp())->toBeFalse()
        ->and(collect($GLOBALS['probedCommands'])->filter(fn (string $command) => str_contains($command, 'probe-service.sh'))->count())->toBe(1);
});

it('sends the domain of a preview to the port that speaks HTTP, in the preview only', function () {
    $world = previewJobWorld(7);
    $job = startedJob($world);
    $world['application']->forceFill(['docker_compose_domains' => json_encode(['mailer' => ['domain' => 'http://mail.example.com']])])->saveQuietly();
    $world['preview']->forceFill(['docker_compose_domains' => json_encode(['mailer' => ['domain' => 'http://7.mail.example.com']])])->saveQuietly();
    probingPorts(MAIL_PORTS, '1025/tcp 1110/tcp 8025/tcp ');

    previewJobCall($job, 'check_compose_routes', mailCompose('mailer-pr-7'), [['service' => 'mailer-pr-7', 'name' => 'mailer-pr-7-1', 'state' => 'running']]);

    expect(json_decode((string) $world['preview']->fresh()->docker_compose_domains, true))->toBe(['mailer' => ['domain' => 'http://7.mail.example.com:8025']])
        ->and(json_decode((string) $world['application']->fresh()->docker_compose_domains, true))->toBe(['mailer' => ['domain' => 'http://mail.example.com']])
        ->and(startedCompose($job)['services']['mailer-pr-7']['labels'])->toContain('traefik.http.services.http-0-app-mailer-pr-7.loadbalancer.server.port=8025')
        ->and(collect(previewJobLog($job))->contains(fn (string $line) => str_starts_with($line, 'Fixed automatically: service mailer-pr-7: a domain without a port') && str_ends_with($line, 'In this preview; the application keeps its settings.')))->toBeTrue();
});

it('fails the deployment of a container that restarts while it is checked, with what its log says', function () {
    $world = previewJobWorld(0);
    $job = $world['job'];
    $compose = ['services' => ['app' => ['image' => 'app'], 'database' => ['image' => 'postgres']]];
    (fn () => [$this->docker_compose_base64 = base64_encode(Yaml::dump($compose, 10)), $this->probe_interval = 0])->call($job);
    $inspections = 0;
    Process::fake(function (PendingProcess $process) use (&$inspections) {
        $command = (string) $process->command;
        if (str_contains($command, 'docker ps -a --filter')) {
            // Running at every look: the entrypoint fails a few seconds after each start.
            return Process::result(output: "app\tapp-1\trunning\tUp 3 seconds\ndatabase\tdatabase-1\trunning\tUp 40 seconds (healthy)\n");
        }
        if (str_contains($command, 'RestartCount')) {
            return Process::result(output: $inspections++ === 0 ? "a1\t/app-1\t0\nd1\t/database-1\t0\n" : "a1\t/app-1\t4\nd1\t/database-1\t0\n");
        }
        if (str_contains($command, 'docker logs --tail 30')) {
            return Process::result(output: '[critical] Error thrown while running command "cache:clear". Message: "Environment variable not found: "FRONTEND_UI_DOMAIN"."');
        }

        return Process::result();
    });

    // Before, it ended "Success", and the app only "did not listen" on its port.
    expect(fn () => previewJobCall($job, 'verify_compose_services'))->toThrow(RuntimeException::class, 'app restarts in a loop (it restarted 4 times while the deployment checked it)')
        ->and(previewJobLog($job))->toContain('Service app (app-1) restarts in a loop (it restarted 4 times while the deployment checked it). Its last lines of log:')
        ->and(previewJobLog($job))->toContain('[critical] Error thrown while running command "cache:clear". Message: "Environment variable not found: "FRONTEND_UI_DOMAIN"."')
        ->and(collect(previewJobLog($job))->contains(fn (string $line) => str_contains($line, 'Service database')))->toBeFalse();
});
