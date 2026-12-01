<?php

/*
 * The configuration of a Docker Compose application lists the other compose files next to its
 * compose file (the user ticks those Docker Compose merges over it) and the other projects of the
 * repository, each with its own root (a monorepo, a submodule), run as applications of their own
 * when the user asks. Environment Variables shows what the .env files of the root give.
 */

use App\Livewire\Project\Application\General;
use App\Livewire\Project\Shared\EnvironmentVariable\All;
use App\Models\Application;
use App\Models\InstanceSettings;
use App\Models\PlatformTenant;
use App\Models\PrivateKey;
use App\Models\Project;
use App\Models\Server;
use App\Models\StandaloneDocker;
use App\Models\Team;
use App\Models\User;
use App\Services\Platform\ComposeFiles;
use App\Services\Platform\RepositoryEnvironment;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Process\PendingProcess;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Visus\Cuid2\Cuid2;

uses(RefreshDatabase::class);

beforeEach(function () {
    Storage::fake('ssh-keys');
    Storage::fake('ssh-mux');
    config(['constants.ssh.mux_enabled' => false]);
    InstanceSettings::query()->firstOrCreate(['id' => 0]);
});

/** @return array{team: Team, user: User, application: Application} */
function composeScreenWorld(): array
{
    $team = Team::factory()->create();
    $user = User::factory()->create();
    $team->members()->attach($user, ['role' => 'owner']);
    $key = PrivateKey::create(['name' => 'node', 'private_key' => PrivateKey::generateNewKeyPair('ed25519')['private_key'], 'team_id' => $team->id]);
    $server = Server::forceCreate(['uuid' => (string) new Cuid2, 'name' => 'node', 'ip' => '10.0.0.9', 'team_id' => $team->id, 'private_key_id' => $key->id]);
    $destination = StandaloneDocker::withoutEvents(fn () => StandaloneDocker::forceCreate(['uuid' => (string) new Cuid2, 'name' => 'd', 'network' => 'n', 'server_id' => $server->id]));
    $project = Project::forceCreate(['uuid' => (string) new Cuid2, 'name' => 'P', 'team_id' => $team->id]);
    $application = Application::create([
        'name' => 'shop', 'git_repository' => 'https://github.com/owner/shop', 'git_branch' => 'main', 'build_pack' => 'dockercompose', 'ports_exposes' => '80',
        'docker_compose_location' => '/compose.yaml',
        'docker_compose_raw' => "services:\n  app:\n    image: app\n    environment:\n      APP_ENV: prod\n",
        'environment_id' => $project->environments()->first()->id, 'destination_id' => $destination->id, 'destination_type' => StandaloneDocker::class,
    ]);
    test()->actingAs($user);
    session(['currentTeam' => $team]);

    return ['team' => $team, 'user' => $user, 'application' => $application];
}

function rememberRepository(Application $application): void
{
    ComposeFiles::remember($application, [
        'next' => ['/compose.override.yaml', '/compose.prod.yaml'],
        'merged' => [],
        'projects' => [
            ['root' => 'assets/front', 'compose' => 'assets/front/compose.yaml', 'files' => ['assets/front/compose.override.yaml', 'assets/front/compose.yaml'], 'submodule' => 'assets/front'],
            ['root' => 'services/api', 'compose' => 'services/api/docker-compose.yml', 'files' => ['services/api/docker-compose.yml'], 'submodule' => null],
        ],
        'unseen' => ['wiki'],
        'environment' => RepositoryEnvironment::report(
            ['.env' => "APP_SECRET=synthetic-secret\nAPP_URL=https://shop.example.com\n", '.env.dev' => "FRONTEND_UI_DOMAIN=http://localhost:5173\n"],
            "services:\n  app:\n    image: app\n    environment:\n      APP_ENV: prod\n      APP_URL: \${APP_URL}\n",
            ['APP_URL' => 'https://shop.example.com'],
        ),
    ]);
}

/** A node where "Load Compose file" finds the compose files of rememberRepository(). */
function composeNode(string $merged): void
{
    $GLOBALS['nodeCommands'] = [];
    Process::fake(function (PendingProcess $process) use ($merged) {
        $command = (string) $process->command;
        $GLOBALS['nodeCommands'][] = $command;
        if (str_contains($command, 'ls-files --stage --recurse-submodules')) {
            return Process::result(output: "100644 aa 0\tcompose.yaml\n100644 bb 0\tcompose.override.yaml\n100644 cc 0\tcompose.prod.yaml\n100644 dd 0\t.env\n--- populated submodules ---\n");
        }
        if (str_contains($command, 'config --no-interpolate')) {
            return Process::result(output: "/artifacts/compose/.env\t".base64_encode("APP_URL=https://shop.example.com\n")."\n--- merged compose file ---\n".$merged);
        }
        if (str_contains($command, 'read-files')) {
            return Process::result(output: "/artifacts/compose/compose.yaml\t".base64_encode("services:\n  app:\n    image: app\n")."\n/artifacts/compose/.env\t".base64_encode("APP_URL=https://shop.example.com\n")."\n");
        }

        return Process::result();
    });
}

it('lists the compose files next to the compose file and the other projects of the repository', function () {
    $world = composeScreenWorld();
    rememberRepository($world['application']);

    Livewire::test(General::class, ['application' => $world['application']->fresh()])
        ->assertSee('Other compose files next to /compose.yaml')
        ->assertSee('/compose.override.yaml')
        ->assertSee('(the one docker compose up merges by itself)')
        ->assertSee('/compose.prod.yaml')
        ->assertSee('Other projects of the repository')
        ->assertSee('/assets/front')
        ->assertSee('submodule assets/front')
        ->assertSee('/services/api')
        ->assertSee('Run it too')
        ->assertSee('Submodules wiki: the projects in them show here after a deployment');
});

it('asks to read the compose file again when the repository was not looked at yet', function () {
    $world = composeScreenWorld();

    Livewire::test(General::class, ['application' => $world['application']->fresh()])
        ->assertSee('Reload the compose file to see the other compose files next to it')
        ->assertDontSee('Other projects of the repository');
});

it('merges the ticked files in the order of Docker Compose and reads the compose file again', function () {
    $world = composeScreenWorld();
    rememberRepository($world['application']);
    $merged = "services:\n  app:\n    image: app\n    environment:\n      - APP_ENV=dev\n";
    composeNode($merged);

    Livewire::test(General::class, ['application' => $world['application']->fresh()])
        ->set('composeExtraFiles', ['/compose.prod.yaml', '/compose.override.yaml'])
        ->call('useComposeFiles')
        ->assertHasNoErrors()
        ->assertNotDispatched('error');
    $application = $world['application']->fresh();
    $merges = array_values(array_filter($GLOBALS['nodeCommands'], fn (string $command) => str_contains($command, 'config --no-interpolate')));

    $checkouts = array_filter($GLOBALS['nodeCommands'], fn (string $command) => str_contains($command, 'git-checkout.sh'));

    expect(ComposeFiles::selection($application))->toBe(['/compose.override.yaml', '/compose.prod.yaml'])
        ->and($checkouts)->toHaveCount(1)
        ->and(array_values($checkouts)[0])->toContain('ls-files --stage --recurse-submodules')
        ->and($merges)->toHaveCount(1)
        ->and($merges[0])->toMatch('#compose\.override\.yaml.+compose\.prod\.yaml#')
        ->and($application->docker_compose_raw)->toBe(trim($merged))
        ->and(ComposeFiles::of($application)['merged'])->toBe(['/compose.override.yaml', '/compose.prod.yaml']);
});

it('checks the submodule of an application out at once when it knows it holds the application', function (array $holders, int $checkouts) {
    $world = composeScreenWorld();
    $application = $world['application'];
    $application->forceFill(['base_directory' => '/assets/front'])->save();
    \App\Services\Platform\ComposeAnalysis::put($application, 'holders', $holders);
    $GLOBALS['nodeCommands'] = [];
    Process::fake(function (PendingProcess $process) {
        $command = (string) $process->command;
        $GLOBALS['nodeCommands'][] = $command;
        if (str_contains($command, 'ls-files --stage --recurse-submodules')) {
            return Process::result(output: "100644 aa 0\tcompose.yaml\n100644 bb 0\tassets/front/compose.yaml\n--- populated submodules ---\nassets/front\n");
        }
        if (str_contains($command, 'read-files')) {
            return Process::result(output: "/artifacts/compose/assets/front/compose.yaml\t".base64_encode("services:\n  front:\n    image: front\n")."\n");
        }

        return Process::result();
    });

    ComposeFiles::load($application->fresh());

    expect(collect($GLOBALS['nodeCommands'])->filter(fn (string $command) => str_contains($command, 'git-checkout.sh'))->count())->toBe($checkouts)
        ->and($application->fresh()->docker_compose_raw)->toBe("services:\n  front:\n    image: front\n")
        ->and(\App\Services\Platform\ComposeAnalysis::fresh($application, 'holders'))->toBe(['assets/front']);
})->with([
    'known' => [['assets/front'], 1],
    'found by the listing' => [[], 2],
]);

it('refuses a file that is not next to the compose file', function () {
    $world = composeScreenWorld();
    rememberRepository($world['application']);
    Process::fake();

    Livewire::test(General::class, ['application' => $world['application']->fresh()])
        ->set('composeExtraFiles', ['/../../etc/compose.yaml'])
        ->call('useComposeFiles')
        ->assertHasErrors('composeExtraFiles');

    expect($world['application']->fresh()->docker_compose_extra_files)->toBeNull();
    Process::assertNothingRan();
});

it('runs another project of the repository as an application of its own, once', function () {
    $world = composeScreenWorld();
    $world['application']->settings->forceFill(['is_git_submodules_enabled' => false, 'is_git_lfs_enabled' => false])->save();
    rememberRepository($world['application']);
    $world['application']->environment_variables()->create(['key' => 'APP_URL', 'value' => 'https://shop.example.com', 'is_preview' => false]);

    $page = Livewire::test(General::class, ['application' => $world['application']->fresh()])->call('createProjectApplication', 'assets/front');
    $created = Application::query()->where('base_directory', '/assets/front')->first();

    expect($created)->not->toBeNull()
        ->and($created->only(['git_repository', 'git_branch', 'build_pack', 'docker_compose_location', 'environment_id', 'destination_id']))->toBe([
            'git_repository' => 'https://github.com/owner/shop', 'git_branch' => 'main', 'build_pack' => 'dockercompose',
            'docker_compose_location' => '/compose.yaml', 'environment_id' => $world['application']->environment_id, 'destination_id' => $world['application']->destination_id,
        ])
        ->and($created->name)->toBe('shop (assets/front)')
        ->and($created->settings->is_git_submodules_enabled)->toBeTrue()
        ->and($created->settings->is_git_lfs_enabled)->toBeFalse()
        ->and($created->environment_variables()->count())->toBe(0)
        ->and($created->docker_compose_domains)->toBeNull()
        ->and(\App\Services\Platform\ComposeAnalysis::fresh($created, 'holders'))->toBe(['assets/front']);
    $page->assertRedirect(route('project.application.configuration', [
        'project_uuid' => $created->environment->project->uuid, 'environment_uuid' => $created->environment->uuid, 'application_uuid' => $created->uuid,
    ]));

    Livewire::test(General::class, ['application' => $world['application']->fresh()])
        ->assertSee('Its application: shop (assets/front)')
        ->call('createProjectApplication', 'assets/front');
    Livewire::test(General::class, ['application' => $world['application']->fresh()])->call('createProjectApplication', 'services/api');

    expect(Application::query()->where('base_directory', '/assets/front')->count())->toBe(1)
        ->and(Application::query()->where('base_directory', '/services/api')->first()?->docker_compose_location)->toBe('/docker-compose.yml');
});

it('creates nothing for a project that is no longer in the repository', function () {
    $world = composeScreenWorld();
    rememberRepository($world['application']);

    Livewire::test(General::class, ['application' => $world['application']->fresh()])
        ->call('createProjectApplication', 'gone')
        ->assertDispatched('error', 'This project is no longer in the repository. Reload the compose file.');

    expect(Application::query()->count())->toBe(1);
});

it('keeps to the plan of the team when it runs another project', function () {
    $world = composeScreenWorld();
    rememberRepository($world['application']);
    config(['constants.coolify.self_hosted' => false, 'platform.enabled' => true, 'platform.plans.pro.quotas.resources' => 1]);
    // Provisioning (a destination on a node of the region) is not what this test is about.
    PlatformTenant::withoutEvents(fn () => PlatformTenant::forTeam($world['team'])->update(['plan' => 'pro', 'status' => PlatformTenant::STATUS_ACTIVE, 'current_period_end' => now()->addMonth(), 'provisioned_at' => now()]));

    Livewire::test(General::class, ['application' => $world['application']->fresh()])
        ->call('createProjectApplication', 'assets/front')
        ->assertDispatched('error', fn (string $name, array $params) => str_contains((string) ($params[0] ?? ''), 'Your plan allows 1 resources'));

    expect(Application::query()->count())->toBe(1);
});

it('shows on Environment Variables what the .env files of the root give, without secrets', function () {
    $world = composeScreenWorld();
    rememberRepository($world['application']);

    Livewire::test(All::class, ['resource' => $world['application']->fresh()])
        ->assertSee('From the repository')
        ->assertSee('Variables of the compose file')
        ->assertSee('APP_URL')
        ->assertSee('Service app: APP_ENV=prod')
        ->assertSee('.env.prod (not in the repository)')
        ->assertSee('FRONTEND_UI_DOMAIN (.env.dev)')
        ->assertDontSee('synthetic-secret');
});
