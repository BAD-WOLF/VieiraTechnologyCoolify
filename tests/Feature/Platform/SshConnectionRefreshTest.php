<?php

/*
 * The commands to a server share one SSH connection, whose master Coolify replaces when it is 30
 * minutes old or slower than its health check (5 seconds), as on a server busy with a build. The
 * master was told to exit, which ended the sessions running on it: a build died in the middle,
 * with no error in the deployment log. It is told to stop instead: no new sessions, and it exits
 * when the running ones end.
 */

use App\Helpers\SshMultiplexingHelper;
use App\Models\PrivateKey;
use App\Models\Server;
use App\Models\Team;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Process\PendingProcess;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Storage;
use Visus\Cuid2\Cuid2;

uses(RefreshDatabase::class);

beforeEach(function () {
    Storage::fake('ssh-keys');
    Storage::fake('ssh-mux');
    config(['constants.ssh.mux_enabled' => true, 'constants.coolify.is_windows_docker_desktop' => false, 'constants.ssh.mux_health_check_enabled' => true]);
    $team = Team::factory()->create();
    $key = PrivateKey::query()->create(['name' => 'node', 'team_id' => $team->id, 'private_key' => PrivateKey::generateNewKeyPair('ed25519')['private_key']]);
    $this->server = Server::forceCreate(['uuid' => (string) new Cuid2, 'name' => 'node', 'ip' => '10.0.0.9', 'team_id' => $team->id, 'private_key_id' => $key->id]);
});

function sshCommand(string $needle): Closure
{
    return fn (PendingProcess $process) => str_contains((string) $process->command, $needle);
}

it('stops the master of a connection, which ends when the sessions running on it end', function () {
    Process::fake();

    SshMultiplexingHelper::removeMuxFile($this->server);

    Process::assertRan(fn (PendingProcess $process) => str_starts_with((string) $process->command, 'ssh -O stop ')
        && str_contains((string) $process->command, "mux_{$this->server->uuid}"));
    Process::assertDidntRun(sshCommand('-O exit'));
});

it('replaces a connection past its age without ending the sessions running on it', function () {
    Process::fake();
    Cache::put("ssh_mux_connection_time_{$this->server->uuid}", time() - 4000, 7200);

    expect(SshMultiplexingHelper::ensureMultiplexedConnection($this->server))->toBeTrue();
    Process::assertRanTimes(sshCommand('-O stop'), 1);
    Process::assertRanTimes(sshCommand('ssh -fNM'), 1);
    Process::assertDidntRun(sshCommand('-O exit'));
});

it('replaces a connection slower than its health check without ending the sessions running on it', function () {
    Process::fake([
        '*health_check_ok*' => Process::result(exitCode: 124),
        '*' => Process::result(),
    ]);

    expect(SshMultiplexingHelper::ensureMultiplexedConnection($this->server))->toBeTrue();
    Process::assertRanTimes(sshCommand('-O stop'), 1);
    Process::assertRanTimes(sshCommand('ssh -fNM'), 1);
    Process::assertDidntRun(sshCommand('-O exit'));
});

it('keeps a healthy connection that is not past its age', function () {
    Process::fake([
        '*health_check_ok*' => Process::result(output: 'health_check_ok'),
        '*' => Process::result(),
    ]);
    Cache::put("ssh_mux_connection_time_{$this->server->uuid}", time() - 60, 7200);

    expect(SshMultiplexingHelper::ensureMultiplexedConnection($this->server))->toBeTrue();
    Process::assertDidntRun(sshCommand('-O stop'));
    Process::assertDidntRun(sshCommand('ssh -fNM'));
});
