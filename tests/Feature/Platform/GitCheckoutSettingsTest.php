<?php

/*
 * How deployments hand a checkout to resources/scripts/git-checkout.sh: settings per kind of
 * source, credentials outside the commands, quoting, SSH host keys (pinned and trusted on first
 * use) and the rule that a command which ran and failed is never retried as an SSH failure.
 */

use App\Exceptions\RemoteCommandFailed;
use App\Helpers\SshRetryHandler;
use App\Livewire\Platform\GitHostKeys;
use App\Models\Application;
use App\Models\ApplicationSetting;
use App\Models\GithubApp;
use App\Models\PrivateKey;
use App\Models\Project;
use App\Models\Server;
use App\Models\StandaloneDocker;
use App\Models\Team;
use App\Models\User;
use App\Services\Platform\GitCheckout;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Symfony\Component\Process\Process;
use Visus\Cuid2\Cuid2;

uses(RefreshDatabase::class);

function checkoutApplication(array $attributes = [], array $settings = [], ?GithubApp $source = null, ?string $key = null): Application
{
    $application = (new Application)->forceFill([
        'uuid' => 'app-uuid', 'git_repository' => 'https://github.com/owner/app', 'git_branch' => 'main', 'git_commit_sha' => 'HEAD', ...$attributes,
    ]);
    $application->setRelation('settings', (new ApplicationSetting)->forceFill([
        'is_git_shallow_clone_enabled' => false, 'is_git_submodules_enabled' => true, 'is_git_lfs_enabled' => true, ...$settings,
    ]));
    $application->setRelation('source', $source);
    if ($key !== null) {
        $application->private_key_id = 7;
        $application->setRelation('private_key', (new PrivateKey)->forceFill(['private_key' => $key]));
    }

    return $application;
}

function githubSource(bool $public, string $url = 'https://github.com'): GithubApp
{
    return (new GithubApp)->forceFill(['html_url' => $url, 'api_url' => 'https://api.github.com', 'is_public' => $public]);
}

/** The arguments a shell would pass for $command, with "docker exec" swapped for printf. */
function commandArguments(string $command): array
{
    expect($command)->toStartWith('docker exec ');
    $process = Process::fromShellCommandline("printf '%s\\0' ".substr($command, strlen('docker exec ')));
    $process->mustRun();

    return explode("\0", rtrim($process->getOutput(), "\0"));
}

it('pins the SSH host keys that GitHub, GitLab and Bitbucket publish, also under the other names they serve them', function () {
    $fingerprints = collect(GitCheckout::entries(GitCheckout::PINNED_KNOWN_HOSTS))->mapWithKeys(fn ($entry) => [$entry['host'] => $entry['fingerprint']]);

    // docs.github.com (githubs-ssh-key-fingerprints; using SSH over the HTTPS port), GitLab.com
    // documentation, Atlassian (ssh-host-key-changes; the move of SSH to ssh.bitbucket.org).
    expect($fingerprints->all())->toBe([
        'github.com' => 'SHA256:+DiY3wvvV6TuJJhbpZisF/zLDA0zPMSvHdkr4UvCOqU',
        '[ssh.github.com]:443' => 'SHA256:+DiY3wvvV6TuJJhbpZisF/zLDA0zPMSvHdkr4UvCOqU',
        'gitlab.com' => 'SHA256:eUXGGm1YGsMAS7vkcx6JOJdOGHPem5gQp4taiCfCLB8',
        'bitbucket.org' => 'SHA256:ybgmFkzwOSotHTHLJgHO0QN8L0xErw6vd0VhFA9m3SM',
        'ssh.bitbucket.org' => 'SHA256:ybgmFkzwOSotHTHLJgHO0QN8L0xErw6vd0VhFA9m3SM',
        '[altssh.bitbucket.org]:443' => 'SHA256:ybgmFkzwOSotHTHLJgHO0QN8L0xErw6vd0VhFA9m3SM',
    ]);
});

it('checks out a public GitHub source over HTTPS without credentials', function () {
    $settings = GitCheckout::for(checkoutApplication(['git_repository' => 'owner/app'], source: githubSource(true)))->settings(['commit' => 'abc1234']);

    expect($settings['config'])->toMatchArray([
        'GC_URL' => 'https://github.com/owner/app', 'GC_BRANCH' => 'main', 'GC_COMMIT' => 'abc1234', 'GC_MODE' => 'public',
        'GC_SUBMODULES' => '1', 'GC_LFS' => '1', 'GC_DEPTH' => '', 'GC_KNOWN_HOSTS' => GitCheckout::DIR.'/known_hosts',
    ])->and($settings['secrets'])->toBe([])->and($settings['branch'])->toBe('main');
});

it('uses the installation token of a private GitHub source, asked for only when the files are made', function (string $url, string $base) {
    $settings = GitCheckout::for(checkoutApplication(['git_repository' => 'owner/app'], source: githubSource(false, $url)))->settings();

    expect($settings['config'])->toMatchArray(['GC_URL' => "$url/owner/app.git", 'GC_MODE' => 'token', 'GC_TOKEN_FILE' => GitCheckout::DIR.'/token', 'GC_TOKEN_BASE' => $base])
        ->and($settings['secrets']['token'])->toBeInstanceOf(Closure::class)
        ->and(GitCheckout::configFile($settings['config']))->not->toContain('x-access-token');
})->with([
    'github.com' => ['https://github.com', 'https://github.com/'],
    'GitHub Enterprise on a port' => ['https://ghe.example.com:8443', 'https://ghe.example.com:8443/'],
]);

it('uses the deploy key, with the SSH port only for the host of the repository', function (string $repository, string $url, string $ports) {
    $key = "-----BEGIN OPENSSH PRIVATE KEY-----\nAAAA\n-----END OPENSSH PRIVATE KEY-----";
    $settings = GitCheckout::for(checkoutApplication(['git_repository' => $repository], key: $key))->settings();

    expect($settings['config'])->toMatchArray(['GC_URL' => $url, 'GC_SSH_PORTS' => $ports, 'GC_MODE' => 'key', 'GC_KEY_FILE' => GitCheckout::DIR.'/key'])
        ->and($settings['secrets'])->toBe(['key' => $key."\n"])
        ->and(GitCheckout::configFile($settings['config']))->not->toContain('PRIVATE KEY');
})->with([
    'host:port/path' => ['git@git.example.com:2222/owner/app.git', 'git@git.example.com:owner/app.git', 'git.example.com=2222'],
    'ssh:// URL with its port' => ['ssh://git@git.example.com:2222/owner/app.git', 'ssh://git@git.example.com:2222/owner/app.git', ''],
    'default port' => ['git@github.com:owner/app.git', 'git@github.com:owner/app.git', ''],
]);

it('refuses a deploy key that is missing', function () {
    GitCheckout::for(checkoutApplication(['git_repository' => 'git@github.com:owner/app.git'], key: ''))->settings();
})->throws(RuntimeException::class, 'Private key not found');

it('checks out a public repository URL as it is, its port included', function (string $url) {
    $settings = GitCheckout::for(checkoutApplication(['git_repository' => $url]))->settings();

    expect($settings['config'])->toMatchArray(['GC_URL' => $url, 'GC_MODE' => 'public', 'GC_SSH_PORTS' => ''])
        ->and($settings['secrets'])->toBe([]);
})->with([
    'https' => ['https://gitlab.com/owner/app.git'],
    // convertGitUrl() turns this one into http:/git.example.com:3000/owner/app.git
    'https on a port' => ['https://git.example.com:3000/owner/app.git'],
    'http on a port' => ['http://127.0.0.1:8080/owner/app.git'],
]);

it('fetches the reference of a pull request the way each provider names it', function (?GithubApp $source, ?string $key, ?string $gitType, ?string $fetch) {
    $application = checkoutApplication(['git_repository' => $source ? 'owner/app' : 'git@git.example.com:owner/app.git'], source: $source, key: $key);
    $settings = GitCheckout::for($application)->settings(['pull_request_id' => 7, 'git_type' => $gitType, 'commit' => str_repeat('a', 40)]);

    expect($settings['config']['GC_FETCH_REF'] ?? null)->toBe($fetch)
        ->and($settings['config']['GC_CHECKOUT_REF'] ?? null)->toBe($fetch ? 'pr-7-coolify' : null)
        ->and($settings['config']['GC_COMMIT'])->toBe(str_repeat('a', 40))
        ->and($settings['branch'])->toBe($fetch ?? 'main');
})->with([
    'GitHub App' => [githubSource(true), null, null, 'pull/7/head:pr-7-coolify'],
    'GitLab' => [null, 'key', 'gitlab', 'merge-requests/7/head:pr-7-coolify'],
    'Gitea' => [null, null, 'gitea', 'pull/7/head:pr-7-coolify'],
    'Bitbucket' => [null, 'key', 'bitbucket', null],
]);

it('takes HEAD as the tip of the branch, and anything else as the commit or reference to deploy', function (?string $commit, string $expected) {
    expect(GitCheckout::for(checkoutApplication())->settings(['commit' => $commit])['config']['GC_COMMIT'])->toBe($expected);
})->with([
    'HEAD' => ['HEAD', ''], 'nothing' => [null, ''], 'a commit' => [str_repeat('b', 40), str_repeat('b', 40)], 'a tag' => ['v1.2.0', 'v1.2.0'],
]);

it('reads one file with a shallow, partial checkout without submodules or LFS', function () {
    $config = GitCheckout::for(checkoutApplication())->settings(['sparse' => ['/app/docker-compose.yaml']])['config'];

    expect($config)->toMatchArray(['GC_SPARSE' => '/app/docker-compose.yaml', 'GC_DEPTH' => '1', 'GC_SUBMODULES' => '0', 'GC_LFS' => '0', 'GC_COMMIT' => '']);
});

it('writes settings that bash reads back exactly', function () {
    $values = ['GC_URL' => "https://example.com/o'wner/\$(touch pwned)/`id`.git", 'GC_SPARSE' => "/a b/c.yml\n/d\"e.yml", 'GC_RESOLVE' => "refs/heads/it's;rm -rf /"];
    $file = tempnam(sys_get_temp_dir(), 'gc');
    file_put_contents($file, GitCheckout::configFile($values));
    $process = new Process(['bash', '-c', '. "$1"; printf "%s\0" "$GC_URL" "$GC_SPARSE" "$GC_RESOLVE"', '_', $file]);
    $process->mustRun();
    unlink($file);

    expect(explode("\0", rtrim($process->getOutput(), "\0")))->toBe(array_values($values))
        ->and(file_exists(base_path('pwned')))->toBeFalse();
});

it('quotes every path of the commands run in the container', function () {
    $checkout = commandArguments(GitCheckout::checkoutCommand('helper-1', "/artifacts/it's here"));
    $read = commandArguments(GitCheckout::readCommand('helper-1', '/checkout/$(id)/compose.yml'));

    expect($checkout)->toBe(['helper-1', 'bash', '-c', "rm -rf -- '/artifacts/it'\\''s here' && bash ".GitCheckout::DIR."/git-checkout.sh '/artifacts/it'\\''s here' ".GitCheckout::DIR.'/config'])
        ->and($read)->toBe(['helper-1', 'bash', '-c', "set -o pipefail; base64 < '/checkout/\$(id)/compose.yml' | tr -d \"\\n\""])
        ->and(commandArguments(GitCheckout::resolveCommand('helper-1'))[3])->toBe('bash '.GitCheckout::DIR.'/git-checkout.sh --resolve '.GitCheckout::DIR.'/config');
});

it('gives the container the script, its settings, the pinned keys and only well-formed trusted keys', function () {
    $good = 'git.example.com ssh-ed25519 AAAAC3NzaC1lZDI1NTE5AAAAIOMqqnkVzrm0SdG6UOoqKLsabgH5C9okWi0dh2l9GKJl';
    $application = checkoutApplication(['git_known_hosts' => implode("\n", [
        $good,
        '@cert-authority * ssh-ed25519 AAAAC3NzaC1lZDI1NTE5AAAAIOMqqnkVzrm0SdG6UOoqKLsabgH5C9okWi0dh2l9GKJl',
        '|1|aGFzaA==|aGFzaA== ssh-ed25519 AAAAC3NzaC1lZDI1NTE5AAAAIOMqqnkVzrm0SdG6UOoqKLsabgH5C9okWi0dh2l9GKJl',
        '*.example.com ssh-ed25519 AAAAC3NzaC1lZDI1NTE5AAAAIOMqqnkVzrm0SdG6UOoqKLsabgH5C9okWi0dh2l9GKJl',
        'git.example.com ssh-ed25519 not-base64!',
    ])]);
    $files = GitCheckout::for($application)->files(['config' => ['GC_URL' => 'x'], 'secrets' => ['token' => fn () => 'tok3n']]);

    expect(array_keys($files))->toBe(['git-checkout.sh', 'sync-repository.sh', 'probe-service.sh', 'config', 'pinned_known_hosts', 'known_hosts', 'token'])
        ->and($files['git-checkout.sh'])->toBe([file_get_contents(base_path('resources/scripts/git-checkout.sh')), 0700])
        ->and($files['known_hosts'])->toBe([$good."\n", 0600])
        ->and($files['pinned_known_hosts'][0])->toBe(GitCheckout::PINNED_KNOWN_HOSTS)
        ->and($files['token'])->toBe(['tok3n', 0600])
        ->and($files['config'])->toBe(["GC_URL='x'\n", 0600]);
});

function savedCheckoutApplication(Team $team): Application
{
    $server = Server::forceCreate(['uuid' => (string) new Cuid2, 'name' => 'node', 'ip' => '10.0.0.9', 'team_id' => $team->id, 'private_key_id' => 1]);
    $destination = StandaloneDocker::withoutEvents(fn () => StandaloneDocker::forceCreate(['uuid' => (string) new Cuid2, 'name' => 'd', 'network' => 'n', 'server_id' => $server->id]));
    $project = Project::forceCreate(['uuid' => (string) new Cuid2, 'name' => 'P', 'team_id' => $team->id]);

    return Application::create([
        'name' => 'app', 'git_repository' => 'git@git.example.com:owner/app.git', 'git_branch' => 'main', 'build_pack' => 'nixpacks', 'ports_exposes' => '3000',
        'environment_id' => $project->environments()->first()->id, 'destination_id' => $destination->id, 'destination_type' => StandaloneDocker::class,
    ]);
}

it('remembers the host keys trusted on first use once, and forgets them', function () {
    $application = savedCheckoutApplication(Team::factory()->create());
    $line = '[git.example.com]:2222 ssh-ed25519 AAAAC3NzaC1lZDI1NTE5AAAAIAfuCHKVTjquxvt6CM6tdG4SLp1Btn/nOeHHE5UOzRdf';
    $checkout = GitCheckout::for($application);

    $first = $checkout->remember("$line\n");
    $again = $checkout->remember("$line\nnot a key line\n");

    expect($first)->toBe([['host' => '[git.example.com]:2222', 'type' => 'ssh-ed25519', 'fingerprint' => 'SHA256:eUXGGm1YGsMAS7vkcx6JOJdOGHPem5gQp4taiCfCLB8']])
        ->and($again)->toBe([])
        ->and($application->fresh()->git_known_hosts)->toBe("$line\n")
        ->and(GitCheckout::for($application->fresh())->trusted())->toBe($first);

    GitCheckout::for($application)->forget();

    expect($application->fresh()->git_known_hosts)->toBeNull();
});

it('reads the commit that the resolution printed, among other notes', function () {
    $sha = str_repeat('c', 40);

    expect(GitCheckout::resolvedCommit("Attempt 1 of 3 failed (network); trying again in 5s from a fresh directory.Commit of refs/heads/main: $sha"))->toBe($sha)
        ->and(GitCheckout::resolvedCommit('Repository x: refs/heads/main does not exist there.'))->toBeNull();
});

it('retries an SSH failure, but never a command that ran and failed', function () {
    config(['constants.ssh.max_retries' => 3, 'constants.ssh.retry_base_delay' => 0, 'constants.ssh.retry_max_delay' => 0]);
    $ran = 0;
    $failedCommand = function () use (&$ran) {
        SshRetryHandler::retry(function () use (&$ran) {
            $ran++;
            // What a clone prints when a submodule's host key is unknown: the command ran.
            throw RemoteCommandFailed::unlessSshFailed('Host key verification failed. fatal: clone of submodule failed', 128);
        });
    };
    expect($failedCommand)->toThrow(RemoteCommandFailed::class);
    expect($ran)->toBe(1);

    $ran = 0;
    $sshFailure = function () use (&$ran) {
        SshRetryHandler::retry(function () use (&$ran) {
            $ran++;
            throw new RuntimeException('ssh: connect to host 10.0.0.9 port 22: Connection refused', 255);
        });
    };
    expect($sshFailure)->toThrow(RuntimeException::class);
    expect($ran)->toBe(3);

    expect(RemoteCommandFailed::unlessSshFailed('x', 255))->toBeNull()
        ->and(RemoteCommandFailed::unlessSshFailed('x', 0))->toBeNull()
        ->and(RemoteCommandFailed::unlessSshFailed('x', null))->toBeNull()
        ->and(RemoteCommandFailed::unlessSshFailed('x', 1)?->getCode())->toBe(1);
});

it('shows the trusted host keys on the Source page and forgets them', function () {
    $team = Team::factory()->create();
    $user = User::factory()->create();
    $team->members()->attach($user, ['role' => 'owner']);
    $application = savedCheckoutApplication($team);
    GitCheckout::for($application)->remember("git.example.com ssh-ed25519 AAAAC3NzaC1lZDI1NTE5AAAAIAfuCHKVTjquxvt6CM6tdG4SLp1Btn/nOeHHE5UOzRdf\n");
    $this->actingAs($user);
    session(['currentTeam' => $team]);

    Livewire::test(GitHostKeys::class, ['application' => $application->fresh()])
        ->assertSee('git.example.com')
        ->assertSee('SHA256:eUXGGm1YGsMAS7vkcx6JOJdOGHPem5gQp4taiCfCLB8')
        ->call('forget')
        ->assertDispatched('success')
        ->assertSee('No host trusted yet.');

    expect($application->fresh()->git_known_hosts)->toBeNull();
});

it('trusts host keys pasted before the first connection, but never for a pinned provider', function () {
    $team = Team::factory()->create();
    $user = User::factory()->create();
    $team->members()->attach($user, ['role' => 'owner']);
    $application = savedCheckoutApplication($team);
    $this->actingAs($user);
    session(['currentTeam' => $team]);
    $line = '[git.example.com]:2222 ssh-ed25519 AAAAC3NzaC1lZDI1NTE5AAAAIAfuCHKVTjquxvt6CM6tdG4SLp1Btn/nOeHHE5UOzRdf';

    Livewire::test(GitHostKeys::class, ['application' => $application->fresh()])
        ->set('knownHosts', 'not a key')
        ->call('trust')
        ->assertDispatched('error')
        ->set('knownHosts', 'github.com ssh-ed25519 AAAAC3NzaC1lZDI1NTE5AAAAIAfuCHKVTjquxvt6CM6tdG4SLp1Btn/nOeHHE5UOzRdf')
        ->call('trust')
        ->assertDispatched('error', 'github.com: the key its provider publishes is always checked, nothing else can be trusted for it.');
    expect($application->fresh()->git_known_hosts)->toBeNull();

    Livewire::test(GitHostKeys::class, ['application' => $application->fresh()])
        ->set('knownHosts', "# git.example.com:2222 SSH-2.0-OpenSSH_9.6\n\n{$line}\n")
        ->call('trust')
        ->assertDispatched('success', 'Trusted 1 SSH host key(s): deployments now refuse those hosts if they present another key.')
        ->assertSet('knownHosts', '')
        ->assertSee('SHA256:eUXGGm1YGsMAS7vkcx6JOJdOGHPem5gQp4taiCfCLB8');

    expect($application->fresh()->git_known_hosts)->toBe("{$line}\n")
        ->and(GitCheckout::pinnedHostsIn('[github.com]:443 ssh-ed25519 AAAAC3NzaC1lZDI1NTE5AAAAIAfuCHKVTjquxvt6CM6tdG4SLp1Btn/nOeHHE5UOzRdf'))->toBe(['[github.com]:443']);
});

it('reads several files of a container in one command, and says which are not there', function () {
    $dir = sys_get_temp_dir().'/read-files-'.bin2hex(random_bytes(4));
    mkdir("$dir/sub", 0777, true);
    file_put_contents("$dir/compose.yaml", "services:\n  app: {}\n");
    file_put_contents("$dir/sub/.env", "A=\"line one\nline two\"\n");
    file_put_contents("$dir/it's.env", 'X=1');
    $command = GitCheckout::readFilesCommand('c', ["$dir/compose.yaml", "$dir/sub/.env", "$dir/missing", "$dir/sub", "$dir/it's.env"]);
    // The command inside the container, run here.
    $inner = (new Symfony\Component\Process\Process(['bash', '-c', 'eval "set -- ${1#docker exec }"; printf "%s" "$4"', '_', $command]))->mustRun()->getOutput();

    $files = GitCheckout::parseFiles((new Symfony\Component\Process\Process(['bash', '-c', $inner]))->mustRun()->getOutput());
    array_map('unlink', ["$dir/compose.yaml", "$dir/sub/.env", "$dir/it's.env"]);
    rmdir("$dir/sub");
    rmdir($dir);

    expect($files)->toBe([
        "$dir/compose.yaml" => "services:\n  app: {}\n",
        "$dir/sub/.env" => "A=\"line one\nline two\"\n",
        "$dir/missing" => null,
        "$dir/sub" => null,
        "$dir/it's.env" => 'X=1',
    ]);
});
