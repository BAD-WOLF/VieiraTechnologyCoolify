<?php

/*
 * The domains of a Docker Compose application on its configuration page: generating or saving
 * one parses the stored compose file again, which is all that changes, and never reads the
 * repository again (a helper container and a checkout on the server: seconds in which the button
 * looked dead and a second click generated another domain).
 */

use App\Livewire\Project\Application\General;
use App\Models\Application;
use App\Models\EnvironmentVariable;
use App\Models\InstanceSettings;
use App\Models\Project;
use App\Models\Server;
use App\Models\StandaloneDocker;
use App\Models\Team;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Process;
use Livewire\Livewire;
use Visus\Cuid2\Cuid2;

uses(RefreshDatabase::class);

beforeEach(function () {
    InstanceSettings::query()->firstOrCreate(['id' => 0])->update(['is_dns_validation_enabled' => false]);
    $this->team = Team::factory()->create();
    $this->user = User::factory()->create();
    $this->team->members()->attach($this->user, ['role' => 'owner']);
    $server = Server::forceCreate(['uuid' => (string) new Cuid2, 'name' => 'node', 'ip' => '10.0.0.9', 'team_id' => $this->team->id, 'private_key_id' => 1]);
    $server->settings()->update(['wildcard_domain' => 'http://apps.example.com']);
    $destination = StandaloneDocker::withoutEvents(fn () => StandaloneDocker::forceCreate(['uuid' => (string) new Cuid2, 'name' => 'd', 'network' => 'n', 'server_id' => $server->id]));
    $project = Project::forceCreate(['uuid' => (string) new Cuid2, 'name' => 'P', 'team_id' => $this->team->id]);
    $this->application = Application::create([
        'name' => 'app', 'git_repository' => 'https://github.com/owner/app', 'git_branch' => 'main', 'build_pack' => 'dockercompose', 'ports_exposes' => '80',
        'docker_compose_location' => '/docker-compose.yml',
        'docker_compose_raw' => "services:\n  web:\n    image: nginx\n  api-v2:\n    image: nginx\n",
        'environment_id' => $project->environments()->first()->id, 'destination_id' => $destination->id, 'destination_type' => StandaloneDocker::class,
    ]);
    $this->actingAs($this->user);
    session(['currentTeam' => $this->team]);
});

function composeDomainVariable(Application $application, string $key): ?string
{
    return EnvironmentVariable::query()->where('resourceable_type', Application::class)->where('resourceable_id', $application->id)
        ->where('key', $key)->where('is_preview', false)->value('value');
}

it('generates the domain of a service at once, from the compose file it has', function () {
    Process::fake();
    $page = Livewire::test(General::class, ['application' => $this->application->fresh()]);

    $domain = $page->call('generateDomain', 'api-v2')->assertDispatched('success', 'Domain generated.')->assertDispatched('refreshEnvs')->effects['returns'][0];

    expect($domain)->toStartWith('http://')->toEndWith('.apps.example.com')
        ->and(json_decode((string) $this->application->fresh()->docker_compose_domains, true)['api-v2']['domain'])->toBe($domain)
        ->and(composeDomainVariable($this->application, 'SERVICE_FQDN_API_V2'))->toBe(str($domain)->after('http://')->toString())
        ->and(composeDomainVariable($this->application, 'SERVICE_URL_API_V2'))->toBe($domain);
    $page->assertSet('parsedServiceDomains.api_v2.domain', $domain);
    // Nothing ran on the server: the repository was not read again.
    Process::assertNothingRan();
});

it('applies a domain saved by hand without reading the repository again', function () {
    Process::fake();

    Livewire::test(General::class, ['application' => $this->application->fresh()])
        ->set('parsedServiceDomains.web.domain', 'http://shop.example.com')
        ->call('submit')
        ->assertDispatched('success', 'Application settings updated!');

    expect(json_decode((string) $this->application->fresh()->docker_compose_domains, true)['web']['domain'])->toBe('http://shop.example.com')
        ->and(composeDomainVariable($this->application, 'SERVICE_URL_WEB'))->toBe('http://shop.example.com');
    Process::assertNothingRan();
});
