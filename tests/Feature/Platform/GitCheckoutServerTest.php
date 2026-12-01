<?php

/*
 * The checkout as deployments run it, through a real SSH connection to the "server" (sshd on
 * this machine) and a stand-in docker CLI (tests/Fixtures/git/fake-docker): the files reach the
 * container by SCP and `docker cp -`, the script runs there, the credentials are deleted, and
 * the host keys trusted on first use come back to the application. Needs root (the stand-in
 * isolates each container in a mount namespace, as Docker would).
 */

use App\Models\Application;
use App\Models\InstanceSettings;
use App\Models\PrivateKey;
use App\Models\Project;
use App\Models\Server;
use App\Models\StandaloneDocker;
use App\Models\Team;
use App\Services\Platform\GitCheckout;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Symfony\Component\Process\Process;
use Visus\Cuid2\Cuid2;

require_once __DIR__.'/Support/git.php';

uses(RefreshDatabase::class);

beforeEach(function () {
    gitRequire('git', 'python3', '/usr/sbin/sshd', 'ssh-keygen', 'unshare', 'tar');
    if (! function_exists('posix_getuid') || posix_getuid() !== 0) {
        $this->markTestSkipped('The stand-in for docker needs root (mount namespaces).');
    }
    $probe = new Process(['unshare', '-m', '--propagation', 'private', 'true']);
    if ($probe->run() !== 0) {
        $this->markTestSkipped('Mount namespaces are not available here.');
    }
    $this->createdMountpoints = [];
    foreach (['/artifacts'] as $mountpoint) {
        if (! is_dir($mountpoint)) {
            mkdir($mountpoint);
            $this->createdMountpoints[] = $mountpoint;
        }
    }
    config(['constants.ssh.mux_enabled' => false]);
    InstanceSettings::query()->firstOrCreate(['id' => 0]);
});

afterEach(function () {
    foreach ($GLOBALS['checkoutServerKeys'] ?? [] as $location) {
        @unlink($location);
    }
    $GLOBALS['checkoutServerKeys'] = [];
    gitCleanUp();
    foreach ($this->createdMountpoints ?? [] as $mountpoint) {
        @rmdir($mountpoint);
    }
});

/** sshd as the server (with the docker stand-in on its PATH) and the Server that reaches it. */
function checkoutServer(array $area): array
{
    $bin = "{$area['dir']}/bin";
    $containers = "{$area['dir']}/docker";
    File::ensureDirectoryExists($bin);
    File::ensureDirectoryExists($containers);
    copy(base_path('tests/Fixtures/git/fake-docker'), "$bin/docker");
    chmod("$bin/docker", 0755);
    $compose = collect(['/usr/libexec/docker/cli-plugins/docker-compose', '/usr/local/lib/docker/cli-plugins/docker-compose', '/usr/lib/docker/cli-plugins/docker-compose'])->first(fn (string $binary) => is_executable($binary));
    $ssh = gitSshServer($area, [
        "SetEnv PATH=$bin:/usr/local/sbin:/usr/local/bin:/usr/sbin:/usr/bin:/sbin:/bin FAKE_DOCKER_ROOT=$containers".($compose ? " FAKE_DOCKER_COMPOSE=$compose" : ''),
        // scp copies over SFTP.
        'Subsystem sftp internal-sftp',
    ]);
    $team = Team::factory()->create();
    $key = PrivateKey::create(['name' => 'server', 'private_key' => file_get_contents($ssh['key']), 'team_id' => $team->id]);
    // Where SSH reads the key in the Coolify container (PrivateKey::getKeyLocation).
    $location = $key->getKeyLocation();
    if (! is_dir(dirname($location))) {
        $created = dirname($location);
        while (! is_dir(dirname($created))) {
            $created = dirname($created);
        }
        $GLOBALS['gitTestAreas'][] = $created;
        File::ensureDirectoryExists(dirname($location), 0700);
    }
    file_put_contents($location, file_get_contents($ssh['key']));
    chmod($location, 0600);
    $GLOBALS['checkoutServerKeys'][] = $location;
    $server = Server::forceCreate([
        'uuid' => (string) new Cuid2, 'name' => 'node', 'ip' => '127.0.0.1', 'port' => $ssh['port'], 'user' => $ssh['user'],
        'team_id' => $team->id, 'private_key_id' => $key->id,
    ]);

    return ['ssh' => $ssh, 'server' => $server, 'team' => $team, 'containers' => $containers, 'compose' => $compose];
}

function checkoutServerApplication(array $world, array $attributes): Application
{
    $destination = StandaloneDocker::withoutEvents(fn () => StandaloneDocker::forceCreate([
        'uuid' => (string) new Cuid2, 'name' => 'd', 'network' => 'n', 'server_id' => $world['server']->id,
    ]));
    $project = Project::forceCreate(['uuid' => (string) new Cuid2, 'name' => 'P', 'team_id' => $world['team']->id]);

    return Application::create([
        'name' => 'app', 'git_branch' => 'main', 'build_pack' => 'dockercompose', 'ports_exposes' => '80',
        'environment_id' => $project->environments()->first()->id, 'destination_id' => $destination->id,
        'destination_type' => StandaloneDocker::class, ...$attributes,
    ]);
}

it('reads the Docker Compose file through the server in a short-lived container', function () {
    $area = gitArea();
    $world = checkoutServer($area);
    gitRepo($area, 'owner/app.git', ['app/docker-compose.yaml' => "services:\n  web:\n    image: nginx\n", 'big.txt' => str_repeat('x', 1000)]);
    $base = gitHttpServer($area);
    $application = checkoutServerApplication($world, ['git_repository' => "{$base}owner/app.git"]);

    $content = GitCheckout::for($application)->readFile($world['server'], '/app/docker-compose.yaml');
    $calls = file_get_contents("{$world['containers']}/calls.log");

    expect($content)->toBe("services:\n  web:\n    image: nginx\n")
        ->and(glob("{$world['containers']}/containers/*"))->toBe([])
        ->and($calls)->toContain('run -d --rm --name hostrema-git-')
        ->and($calls)->toContain('cp - hostrema-git-')
        ->and(glob('/tmp/hostrema-git-*.tar'))->toBe([]);
});

it('merges the chosen compose files with Docker Compose in the container, with the .env files of the root', function () {
    $area = gitArea();
    $world = checkoutServer($area);
    if (! $world['compose']) {
        $this->markTestSkipped('Docker Compose is not installed here.');
    }
    gitRepo($area, 'owner/app.git', [
        'compose.yaml' => "services:\n  app:\n    image: app\n    environment:\n      APP_ENV: prod\n      APP_URL: \${APP_URL}\n    volumes:\n      - ./public:/srv/public\n",
        'compose.override.yaml' => "services:\n  app:\n    environment:\n      APP_ENV: dev\n",
        'compose.prod.yaml' => "services:\n  app:\n    environment:\n      APP_ENV: production\n",
        '.env' => "APP_URL=https://app.example.com\n",
        '.env.dev' => "ONLY_DEV=1\n",
        'big.txt' => str_repeat('x', 1000),
    ], ['uploadpack.allowFilter' => 'true']);
    $base = gitHttpServer($area);
    $application = checkoutServerApplication($world, ['git_repository' => "{$base}owner/app.git", 'docker_compose_location' => '/compose.yaml']);

    $context = GitCheckout::for($application)->readComposeContext($world['server'], '/', '/compose.yaml', ['/compose.override.yaml']);
    $merged = Symfony\Component\Yaml\Yaml::parse((string) $context['content']);

    expect(\App\Services\Platform\RepositoryEnvironment::serviceEnvironment($merged['services']['app']))->toBe(['APP_ENV' => 'dev', 'APP_URL' => '${APP_URL}'])
        ->and(data_get($merged, 'services.app.volumes.0.source'))->toBe('./public')
        ->and($context['merged'])->toBe(['compose.override.yaml'])
        ->and($context['env'])->toBe(['.env' => "APP_URL=https://app.example.com\n", '.env.dev' => "ONLY_DEV=1\n"])
        ->and($context['paths'])->toContain('big.txt', 'compose.prod.yaml')
        ->and(glob("{$world['containers']}/containers/*"))->toBe([]);
});

it('reads the compose file of an application whose root is a submodule, checking out only that one', function () {
    $area = gitArea();
    $world = checkoutServer($area);
    gitRepo($area, 'owner/front.git', ['compose.yaml' => "services:\n  front:\n    build: .\n", '.env.production' => "API=https://api.example.com\n"]);
    gitRepo($area, 'owner/docs.git', ['Home.md' => 'docs']);
    gitRepo($area, 'owner/app.git', ['compose.yaml' => "services:\n  app:\n    image: app\n"], ['uploadpack.allowFilter' => 'true']);
    gitSubmodule($area, 'owner/app.git', 'assets/front', 'owner/front.git', '../front.git');
    gitSubmodule($area, 'owner/app.git', 'docs', 'owner/docs.git', '../docs.git');
    $base = gitHttpServer($area);
    $application = checkoutServerApplication($world, ['git_repository' => "{$base}owner/app.git", 'base_directory' => '/assets/front', 'docker_compose_location' => '/compose.yaml']);

    $context = GitCheckout::for($application)->readComposeContext($world['server'], '/assets/front', '/compose.yaml', []);

    expect($context['content'])->toBe("services:\n  front:\n    build: .\n")
        ->and($context['populated'])->toBe(['assets/front'])
        ->and($context['submodules'])->toEqualCanonicalizing(['assets/front', 'docs'])
        ->and($context['env'])->toBe(['.env.production' => "API=https://api.example.com\n"])
        ->and(\App\Services\Platform\ComposeFiles::discover($context['paths'], 'assets/front/compose.yaml', $context['submodules'])['projects'][0]['root'])->toBe('');

    $application->settings->forceFill(['is_git_submodules_enabled' => false])->save();
    expect(GitCheckout::for($application->fresh())->readComposeContext($world['server'], '/assets/front', '/compose.yaml', [])['content'])->toBeNull()
        ->and(fn () => \App\Services\Platform\ComposeFiles::load($application->fresh()))->toThrow(RuntimeException::class, 'Docker Compose file not found at: /assets/front/compose.yaml');
});

it('reports a Docker Compose file that is not in the repository', function () {
    $area = gitArea();
    $world = checkoutServer($area);
    gitRepo($area, 'owner/app.git', ['docker-compose.yml' => "services: {}\n"]);
    $base = gitHttpServer($area);
    $application = checkoutServerApplication($world, ['git_repository' => "{$base}owner/app.git"]);

    expect(GitCheckout::for($application)->readFile($world['server'], '/docker-compose.yaml'))->toBeNull()
        ->and(glob("{$world['containers']}/containers/*"))->toBe([]);
});

it('checks out with the deploy key, deletes it, and trusts the Git host on first use', function () {
    $area = gitArea();
    $world = checkoutServer($area);
    $ssh = $world['ssh'];
    gitRepo($area, 'owner/lib.git', ['lib.txt' => 'lib']);
    gitRepo($area, 'owner/app.git', ['index.html' => 'app']);
    gitSubmodule($area, 'owner/app.git', 'lib', 'owner/lib.git', '../lib.git');
    // A key of its own for the repositories (the server's key cannot be stored twice).
    (new Process(['ssh-keygen', '-q', '-t', 'ed25519', '-N', '', '-f', "{$area['dir']}/deploy"]))->mustRun();
    file_put_contents("{$area['dir']}/sshd/authorized_keys", file_get_contents("{$area['dir']}/deploy.pub"), FILE_APPEND);
    $deployKey = PrivateKey::create(['name' => 'deploy', 'private_key' => file_get_contents("{$area['dir']}/deploy"), 'team_id' => $world['team']->id]);
    $application = checkoutServerApplication($world, [
        'git_repository' => "ssh://{$ssh['user']}@127.0.0.1:{$ssh['port']}{$area['root']}/owner/app.git", 'private_key_id' => $deployKey->id,
    ]);
    $application->settings->forceFill(['is_git_submodules_enabled' => true])->save();
    $container = (string) new Cuid2;
    instant_remote_process(["docker run -d --rm --name $container helper"], $world['server']);
    $checkout = GitCheckout::for($application->fresh());

    $checkout->install($world['server'], $container, $checkout->settings());
    $output = instant_remote_process([GitCheckout::checkoutCommand($container, "/artifacts/$container")], $world['server']);
    instant_remote_process([GitCheckout::forgetCredentialsCommand($container)], $world['server']);
    $trusted = $checkout->rememberFrom($world['server'], $container);
    $inContainer = "{$world['containers']}/containers/$container";

    expect($output)->toContain("Checked out into /artifacts/$container.")
        ->and(file_get_contents("$inContainer/artifacts/$container/lib/lib.txt"))->toBe('lib')
        ->and(file_exists("$inContainer/root/.hostrema-git/key"))->toBeFalse()
        ->and(file_exists("$inContainer/root/.hostrema-git/config"))->toBeFalse()
        ->and($trusted)->toHaveCount(1)
        ->and($trusted[0]['host'])->toBe("[127.0.0.1]:{$ssh['port']}")
        ->and($application->fresh()->git_known_hosts)->toContain(explode(' ', $ssh['host_key'], 2)[1])
        ->and(file_get_contents("{$world['containers']}/calls.log"))->not->toContain('PRIVATE KEY');

    // The host now presents another key: refused, with what to do.
    [$type, $other] = explode(' ', trim(file_get_contents($ssh['unknown_key'].'.pub')));
    $application->forceFill(['git_known_hosts' => "[127.0.0.1]:{$ssh['port']} $type $other\n"])->saveQuietly();
    $checkout = GitCheckout::for($application->fresh());
    $checkout->install($world['server'], $container, $checkout->settings());

    expect(fn () => instant_remote_process([GitCheckout::checkoutCommand($container, "/artifacts/$container")], $world['server']))
        ->toThrow(RuntimeException::class, 'forget the trusted SSH host keys on the Source page');
});
