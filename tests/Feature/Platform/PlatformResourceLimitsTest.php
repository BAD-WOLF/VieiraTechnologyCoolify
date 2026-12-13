<?php

/*
 * Resource Limits on the platform: the number of CPUs and the maximum memory of the page are what
 * each container of the resource gets when it does not ask for its own, also for a Docker Compose
 * application (whose services Coolify does not write limits into), never above what the plan gives
 * a container; the page says what each container gets and which fields apply.
 */

use App\Livewire\Project\Shared\ResourceLimits;
use App\Models\Application;
use App\Models\InstanceSettings;
use App\Models\PlatformRegion;
use App\Models\PlatformTenant;
use App\Models\Project;
use App\Models\Server;
use App\Models\StandaloneDocker;
use App\Models\Team;
use App\Models\User;
use App\Services\Platform\HardeningContext;
use App\Services\Platform\PlatformGate;
use App\Services\Platform\TenantContainerPolicy;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Visus\Cuid2\Cuid2;

uses(RefreshDatabase::class);

beforeEach(function () {
    config([
        'constants.coolify.self_hosted' => false,
        'platform.enabled' => true,
        'platform.base_domain' => 'apps.example.com',
        'platform.container.default_cpus' => 0.5,
        'platform.container.default_memory_mb' => 512,
        'platform.plans.pro.quotas.cpus' => 2.0,
        'platform.plans.pro.quotas.memory_mb' => 4096,
    ]);
    InstanceSettings::query()->firstOrCreate(['id' => 0], ['fqdn' => 'https://cloud.example.com']);
    if (! Team::query()->whereKey(0)->exists()) {
        Team::forceCreate(['id' => 0, 'name' => 'Root Team', 'personal_team' => false]);
    }
});

function limitsNode(): Server
{
    $region = PlatformRegion::query()->firstOrCreate(['slug' => 'sa-east-1'], ['name' => 'São Paulo', 'is_default' => true]);

    return Server::query()->where('name', 'node-limits')->first() ?? Server::forceCreate([
        'uuid' => (string) new Cuid2, 'name' => 'node-limits', 'ip' => '10.0.0.21', 'team_id' => 0,
        'private_key_id' => 1, 'platform_region_id' => $region->id,
    ]);
}

/** @return array{team: Team, user: User, node: Server, application: Application} */
function limitsWorld(string $buildPack = 'dockercompose'): array
{
    $node = limitsNode();
    $team = Team::factory()->create();
    PlatformTenant::forTeam($team)->update(['plan' => 'pro', 'status' => PlatformTenant::STATUS_ACTIVE]);
    $user = User::factory()->create();
    $team->members()->attach($user, ['role' => 'owner']);
    $destination = StandaloneDocker::withoutEvents(fn () => StandaloneDocker::forceCreate([
        'uuid' => (string) new Cuid2, 'name' => "tenant-{$team->id}", 'network' => "tenant-{$team->id}",
        'server_id' => $node->id, 'team_id' => $team->id,
    ]));
    $project = Project::forceCreate(['uuid' => (string) new Cuid2, 'name' => 'Shop', 'team_id' => $team->id]);
    $application = Application::create([
        'name' => 'shop', 'git_repository' => 'https://github.com/owner/shop', 'git_branch' => 'main',
        'build_pack' => $buildPack, 'ports_exposes' => '80',
        'environment_id' => $project->environments()->first()->id,
        'destination_id' => $destination->id, 'destination_type' => StandaloneDocker::class,
    ]);

    return ['team' => $team, 'user' => $user, 'node' => $node, 'application' => $application];
}

/** @return array<string, array<string, mixed>> */
function limitsHardened(array $world): array
{
    $compose = ['services' => [
        'web' => ['image' => 'nginx'],
        'worker' => ['image' => 'busybox', 'cpus' => 0.25, 'mem_limit' => '256m'],
        'api' => ['image' => 'busybox', 'deploy' => ['resources' => ['limits' => ['cpus' => '0.75', 'memory' => '768M']]]],
    ]];

    return PlatformGate::harden($world['application']->fresh(), $compose, $world['node']->id)['services'];
}

it('gives the containers of a compose application that ask for nothing the limits of its Resource Limits page', function () {
    $world = limitsWorld();

    $services = limitsHardened($world);
    expect($services['web']['cpus'])->toBe(0.5)
        ->and($services['web']['mem_limit'])->toBe('512m');

    $world['application']->update(['limits_cpus' => '1.5', 'limits_memory' => '1g']);
    $services = limitsHardened($world);

    expect($services['web']['cpus'])->toBe(1.5)
        ->and($services['web']['mem_limit'])->toBe('1024m')
        ->and($services['web']['memswap_limit'])->toBe('1024m')
        // A service that asks for its own keeps them.
        ->and($services['worker']['cpus'])->toBe(0.25)
        ->and($services['worker']['mem_limit'])->toBe('256m')
        ->and($services['api']['cpus'])->toBe(0.75)
        ->and($services['api']['mem_limit'])->toBe('768m');
});

it('never gives a container more than the plan, and takes 0 or nonsense as the platform default', function () {
    $world = limitsWorld();

    $world['application']->update(['limits_cpus' => '8', 'limits_memory' => '16g']);
    $services = limitsHardened($world);
    expect($services['web']['cpus'])->toBe(2.0)
        ->and($services['web']['mem_limit'])->toBe('4096m');

    $world['application']->update(['limits_cpus' => '0', 'limits_memory' => '0']);
    expect(HardeningContext::containerLimits($world['application']->fresh()))->toBe([
        'cpus' => 0.5, 'memory_mb' => 512, 'default_cpus' => 0.5, 'default_memory_mb' => 512, 'max_cpus' => 2.0, 'max_memory_mb' => 4096,
    ]);

    // Only CPUs: the memory stays the default.
    $world['application']->update(['limits_cpus' => '1', 'limits_memory' => '0']);
    $limits = HardeningContext::containerLimits($world['application']->fresh());
    expect($limits['cpus'])->toBe(1.0)->and($limits['memory_mb'])->toBe(512);

    // A plan smaller than the default lowers the default too.
    config(['platform.plans.pro.quotas.cpus' => 0.25, 'platform.plans.pro.quotas.memory_mb' => 256]);
    $limits = HardeningContext::containerLimits($world['application']->fresh());
    expect($limits)->toMatchArray(['cpus' => 0.25, 'memory_mb' => 256, 'default_cpus' => 0.25, 'default_memory_mb' => 256]);

    expect(TenantContainerPolicy::memoryToMb('1g'))->toBe(1024)
        ->and(TenantContainerPolicy::memoryToMb('1337m'))->toBe(1337)
        ->and(TenantContainerPolicy::memoryToMb('0'))->toBe(0)
        ->and(TenantContainerPolicy::memoryToMb(null))->toBe(0)
        ->and(TenantContainerPolicy::memoryToMb('lots'))->toBe(0);
});

it('keeps the limits Coolify writes for the applications it builds the compose file of', function () {
    $world = limitsWorld('nixpacks');
    $world['application']->update(['limits_cpus' => '1.5', 'limits_memory' => '1g']);

    // What Coolify writes from the page for a Nixpacks or Dockerfile application, and 0 when unset.
    $written = PlatformGate::harden($world['application']->fresh(), ['services' => [
        $world['application']->uuid => ['image' => 'app', 'cpus' => 1.5, 'mem_limit' => '1g', 'mem_reservation' => '256m'],
    ]], $world['node']->id)['services'][$world['application']->uuid];
    expect($written['cpus'])->toBe(1.5)
        ->and($written['mem_limit'])->toBe('1024m')
        ->and($written['mem_reservation'])->toBe('256m');

    $world['application']->update(['limits_cpus' => '0', 'limits_memory' => '0']);
    $unset = PlatformGate::harden($world['application']->fresh(), ['services' => [
        $world['application']->uuid => ['image' => 'app', 'cpus' => 0.0, 'mem_limit' => '0'],
    ]], $world['node']->id)['services'][$world['application']->uuid];
    expect($unset['cpus'])->toBe(0.5)->and($unset['mem_limit'])->toBe('512m');
});

it('says on the page what each container gets and which fields apply', function () {
    $world = limitsWorld();
    $this->actingAs($world['user']);
    session(['currentTeam' => $world['team']]);

    Livewire::test(ResourceLimits::class, ['resource' => $world['application']->fresh()])
        ->assertSee('Each container of this resource whose service does not set its own limits gets 0.5 vCPU and 512 MB.')
        ->assertSee('0 means the default of a container: 0.5 vCPU and 512 MB.')
        ->assertSee('Your plan gives a container at most 2 vCPU and 4096 MB')
        ->assertSee('the number of CPUs and the maximum memory apply to each container')
        ->set('resource.limits_cpus', '1.5')
        ->set('resource.limits_memory', '1g')
        ->call('submit')
        ->assertDispatched('success')
        ->assertSee('whose service does not set its own limits gets 1.5 vCPU and 1024 MB.');

    $other = limitsWorld('nixpacks');
    Livewire::test(ResourceLimits::class, ['resource' => $other['application']->fresh()])
        ->assertSee('Each container of this resource gets 0.5 vCPU and 512 MB.')
        ->assertSee('CPU sets, CPU weight, swappiness and swap do not.')
        ->assertDontSee('whose service does not set its own limits');
});

it('shows nothing of the platform outside it', function () {
    $world = limitsWorld();
    $this->actingAs($world['user']);
    session(['currentTeam' => $world['team']]);
    config(['platform.enabled' => false]);

    Livewire::test(ResourceLimits::class, ['resource' => $world['application']->fresh()])
        ->assertSee('Limit your container resources by CPU')
        ->assertDontSee('Each container of this resource')
        ->assertDontSee('Containers have no swap.');
});
