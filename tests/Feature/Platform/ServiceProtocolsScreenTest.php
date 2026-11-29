<?php

/*
 * The domains of a Docker Compose application on its configuration page: a service that a
 * deployment found not to speak HTTP shows why it has no domain, and gets none on request.
 */

use App\Livewire\Project\Application\General;
use App\Models\Application;
use App\Models\InstanceSettings;
use App\Models\Project;
use App\Models\Server;
use App\Models\StandaloneDocker;
use App\Models\Team;
use App\Models\User;
use App\Services\Platform\ServiceProtocols;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Visus\Cuid2\Cuid2;

uses(RefreshDatabase::class);

it('shows why a service that does not speak HTTP has no domain, and refuses one', function () {
    $team = Team::factory()->create();
    $user = User::factory()->create();
    $team->members()->attach($user, ['role' => 'owner']);
    $server = Server::forceCreate(['uuid' => (string) new Cuid2, 'name' => 'node', 'ip' => '10.0.0.9', 'team_id' => $team->id, 'private_key_id' => 1]);
    $destination = StandaloneDocker::withoutEvents(fn () => StandaloneDocker::forceCreate(['uuid' => (string) new Cuid2, 'name' => 'd', 'network' => 'n', 'server_id' => $server->id]));
    $project = Project::forceCreate(['uuid' => (string) new Cuid2, 'name' => 'P', 'team_id' => $team->id]);
    $application = Application::create([
        'name' => 'app', 'git_repository' => 'https://github.com/owner/app', 'git_branch' => 'main', 'build_pack' => 'dockercompose', 'ports_exposes' => '80',
        'docker_compose_location' => '/docker-compose.yml',
        'docker_compose_raw' => "services:\n  php:\n    build: .\n  web:\n    image: nginx\n",
        'environment_id' => $project->environments()->first()->id, 'destination_id' => $destination->id, 'destination_type' => StandaloneDocker::class,
    ]);
    ServiceProtocols::remember($application, ['php' => ['protocol' => 'fastcgi', 'port' => 9000, 'detail' => '']], str_repeat('a', 40));
    $this->actingAs($user);
    session(['currentTeam' => $team]);

    $page = Livewire::test(General::class, ['application' => $application->fresh()]);

    $page->assertSee('no domain. A deployment found', false)
        ->assertSee('that port 9000 speaks fastcgi, not HTTP', false)
        ->assertSee('Domains for web')
        ->assertDontSee('Domains for php')
        ->call('generateDomain', 'php')
        ->assertDispatched('error', 'Service php speaks fastcgi on port 9000, not HTTP: a domain there could only answer 502.');

    expect(json_decode((string) $application->fresh()->docker_compose_domains, true)['php']['domain'] ?? null)->toBeNull()
        ->and(ServiceProtocols::notHttp($application->fresh(), 'php'))->toMatchArray(['protocol' => 'fastcgi', 'port' => 9000, 'commit' => str_repeat('a', 40)])
        ->and(ServiceProtocols::notHttp($application->fresh(), 'web'))->toBeNull();
});

it('keeps the Host sent to a service with its domain, and refuses anything but a name', function () {
    InstanceSettings::query()->firstOrCreate(['id' => 0]);
    $team = Team::factory()->create();
    $user = User::factory()->create();
    $team->members()->attach($user, ['role' => 'owner']);
    $server = Server::forceCreate(['uuid' => (string) new Cuid2, 'name' => 'node', 'ip' => '10.0.0.9', 'team_id' => $team->id, 'private_key_id' => 1]);
    $destination = StandaloneDocker::withoutEvents(fn () => StandaloneDocker::forceCreate(['uuid' => (string) new Cuid2, 'name' => 'd', 'network' => 'n', 'server_id' => $server->id]));
    $project = Project::forceCreate(['uuid' => (string) new Cuid2, 'name' => 'P', 'team_id' => $team->id]);
    $application = Application::create([
        'name' => 'app', 'git_repository' => 'https://github.com/owner/app', 'git_branch' => 'main', 'build_pack' => 'dockercompose', 'ports_exposes' => '80',
        'docker_compose_location' => '/docker-compose.yml',
        'docker_compose_raw' => "services:\n  my-web:\n    image: nginx\n",
        'environment_id' => $project->environments()->first()->id, 'destination_id' => $destination->id, 'destination_type' => StandaloneDocker::class,
    ]);
    $this->actingAs($user);
    session(['currentTeam' => $team]);

    // The page tells validation errors in a toast (handleError), and saves nothing then.
    Livewire::test(General::class, ['application' => $application->fresh()])
        ->assertSee('Host sent to my-web (optional)')
        ->set('parsedServiceDomains.my_web.upstream_host', "localhost\r\nX-Admin: yes")
        ->call('submit')
        ->assertDispatched('error');
    expect(json_decode((string) $application->fresh()->docker_compose_domains, true)['my_web']['upstream_host'] ?? null)->toBeNull();

    // The rule of the page: a name, maybe with a port.
    $rule = (fn () => $this->rules()['parsedServiceDomains.*.upstream_host'])->call(new General);
    foreach (['localhost' => true, 'app.internal:8080' => true, 'two words' => false, "x\nY: z" => false] as $host => $valid) {
        expect(validator(['parsedServiceDomains' => ['my_web' => ['upstream_host' => $host]]], ['parsedServiceDomains.*.upstream_host' => $rule])->passes())->toBe($valid);
    }
});
