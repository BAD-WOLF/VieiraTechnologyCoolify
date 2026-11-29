<?php

/*
 * Where browsers reach the applications of a node whose proxy is not on 80 and 443 (the local
 * environment when those ports are in use): links, SERVICE_URL_* and COOLIFY_URL carry the ports
 * the node really publishes, while domains keep meaning the port of the container.
 */

use App\Models\Application;
use App\Models\Project;
use App\Models\Server;
use App\Models\Service;
use App\Models\StandaloneDocker;
use App\Models\Team;
use App\Services\Platform\PublicUrl;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Visus\Cuid2\Cuid2;

uses(RefreshDatabase::class);

function portsServer(?int $http = null, ?int $https = null): Server
{
    $team = Team::factory()->create();

    return Server::forceCreate([
        'uuid' => (string) new Cuid2, 'name' => 'local-node', 'ip' => 'hostrema-node', 'team_id' => $team->id, 'private_key_id' => 1,
        'public_http_port' => $http, 'public_https_port' => $https,
    ]);
}

it('puts the public port of the proxy in the address, never the port of the container', function (?int $http, ?int $https, string $domain, string $expected) {
    expect(PublicUrl::of($domain, (new Server)->forceFill(['public_http_port' => $http, 'public_https_port' => $https])))->toBe($expected);
})->with([
    // As links always showed them (getFqdnWithoutPort), the port of the proxy added.
    'default ports' => [null, null, 'http://app.localhost', 'http://app.localhost/'],
    'container port dropped' => [null, null, 'http://app.localhost:3000', 'http://app.localhost/'],
    'http published elsewhere' => [8080, null, 'http://app.localhost:3000/admin', 'http://app.localhost:8080/admin'],
    'https published elsewhere' => [8080, 8443, 'https://app.example.com', 'https://app.example.com:8443/'],
    'http only for http' => [8080, null, 'https://app.example.com', 'https://app.example.com/'],
    '80 is the default' => [80, 443, 'http://app.localhost:9000', 'http://app.localhost/'],
]);

it('shows links as before when the proxy is on 80 and 443', function (string $domain) {
    expect(PublicUrl::of($domain, (new Server)->forceFill(['public_http_port' => null])))->toBe(getFqdnWithoutPort($domain));
})->with(['http://app.localhost', 'http://app.localhost:3000/admin', 'https://a.example.com/x/']);

it('tells the public port of each scheme only when it is not the default one', function () {
    $server = (new Server)->forceFill(['public_http_port' => 8080, 'public_https_port' => 443]);

    expect(PublicUrl::port('http', $server))->toBe(8080)
        ->and(PublicUrl::port('HTTPS', $server))->toBeNull()
        ->and(PublicUrl::port('http', null))->toBeNull()
        ->and(PublicUrl::list('http://a.localhost:3000, https://b.localhost', $server))->toBe('http://a.localhost:8080,https://b.localhost');
});

it('sets and shows the public ports of a node', function () {
    $server = portsServer();

    $this->artisan('platform:node-ports', ['server' => 'local-node', '--http' => '8080', '--https' => '8443'])->expectsOutput('http=8080 https=8443')->assertSuccessful();
    expect($server->fresh()->only('public_http_port', 'public_https_port'))->toBe(['public_http_port' => 8080, 'public_https_port' => 8443]);

    $this->artisan('platform:node-ports', ['server' => $server->uuid, '--show' => true])->expectsOutput('http=8080 https=8443')->assertSuccessful();
    $this->artisan('platform:node-ports', ['server' => 'local-node', '--http' => '80'])->expectsOutput('http=80 https=8443')->assertSuccessful();
    expect($server->fresh()->public_http_port)->toBeNull();

    $this->artisan('platform:node-ports', ['server' => 'local-node', '--http' => '99999'])->assertFailed();
    $this->artisan('platform:node-ports', ['server' => 'local-node', '--https' => 'abc'])->assertFailed();
    $this->artisan('platform:node-ports', ['server' => 'nowhere', '--show' => true])->assertFailed();
    expect($server->fresh()->public_https_port)->toBe(8443);
});

it('gives SERVICE_URL_* the public port of the node, and SERVICE_FQDN_* only the host', function (?int $http, string $url) {
    $server = portsServer($http);
    $destination = StandaloneDocker::withoutEvents(fn () => StandaloneDocker::forceCreate(['uuid' => (string) new Cuid2, 'name' => 'd', 'network' => 'n', 'server_id' => $server->id]));
    $project = Project::forceCreate(['uuid' => (string) new Cuid2, 'name' => 'P', 'team_id' => $server->team_id]);
    $application = Application::create([
        'name' => 'app', 'git_repository' => 'https://github.com/owner/app', 'git_branch' => 'main', 'build_pack' => 'dockercompose', 'ports_exposes' => '80',
        'docker_compose_raw' => "services:\n  web:\n    image: nginx\n",
        'docker_compose_domains' => json_encode(['web' => ['domain' => 'http://web.localhost:3000']]),
        'environment_id' => $project->environments()->first()->id, 'destination_id' => $destination->id, 'destination_type' => StandaloneDocker::class,
    ]);

    $application->fresh()->parse();
    $variables = $application->fresh()->environment_variables->pluck('value', 'key');

    expect($variables['SERVICE_URL_WEB'] ?? null)->toBe($url)
        ->and($variables['SERVICE_FQDN_WEB'] ?? null)->toBe('web.localhost');
})->with([
    'proxy on 80' => [null, 'http://web.localhost'],
    'proxy on 8080' => [8080, 'http://web.localhost:8080'],
]);

it('gives SERVICE_URL_* of one-click services the public port of the node, and keeps the domain', function (?int $http, string $url) {
    $server = portsServer($http);
    $server->settings->forceFill(['wildcard_domain' => 'http://localhost'])->save();
    $destination = StandaloneDocker::withoutEvents(fn () => StandaloneDocker::forceCreate(['uuid' => (string) new Cuid2, 'name' => 'd', 'network' => 'n', 'server_id' => $server->id]));
    $project = Project::forceCreate(['uuid' => (string) new Cuid2, 'name' => 'P', 'team_id' => $server->team_id]);
    $service = Service::create([
        'name' => 'tool', 'docker_compose_raw' => "services:\n  web:\n    image: nginx\n    environment:\n      - SERVICE_URL_WEB_8080\n",
        'environment_id' => $project->environments()->first()->id, 'server_id' => $server->id,
        'destination_id' => $destination->id, 'destination_type' => $destination->getMorphClass(),
    ]);

    $service->fresh()->parse();
    $value = $service->fresh()->environment_variables->firstWhere('key', 'SERVICE_URL_WEB')?->value;
    $domain = $service->fresh()->applications->firstWhere('name', 'web')?->fqdn;

    expect($value)->toMatch($url)
        // The domain keeps meaning the port of the container.
        ->and($domain)->toMatch('#^http://web-[a-z0-9]+\.localhost:8080$#');
})->with([
    'proxy on 80' => [null, '#^http://web-[a-z0-9]+\.localhost$#'],
    'proxy on 9080' => [9080, '#^http://web-[a-z0-9]+\.localhost:9080$#'],
]);
