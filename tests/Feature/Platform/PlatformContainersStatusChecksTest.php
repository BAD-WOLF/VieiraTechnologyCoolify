<?php

/*
 * The status checks of a server are coalesced on the platform. Every open resource page asks for
 * one every 10 seconds (an SSH call and a docker inspect of every container of the server), and a
 * slow panel sends at once the polls it held back: the checks piled up and kept the panel and the
 * node busy. A check asked for before another one of the server started is dropped, and one queued
 * check of a server runs at a time, with a single one after it for those asked for meanwhile.
 */

use App\Actions\Docker\GetContainersStatus;
use App\Actions\Platform\CoalescedContainersStatus;
use App\Models\Server;
use App\Models\Team;
use App\Services\Platform\ContainersStatusChecks;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Pipeline\Pipeline;
use Illuminate\Queue\Jobs\SyncJob;
use Illuminate\Support\Facades\Queue;
use Lorisleiva\Actions\Decorators\JobDecorator;
use Visus\Cuid2\Cuid2;

uses(RefreshDatabase::class);

beforeEach(function () {
    config(['constants.coolify.self_hosted' => false, 'platform.enabled' => true]);
});

/** A server whose check stops before SSH: it is not reachable yet. Only the operator adds servers on the platform. */
function statusServer(): Server
{
    $platform = config('platform.enabled');
    config(['platform.enabled' => false]);
    try {
        $team = Team::factory()->create();

        return Server::forceCreate(['uuid' => (string) new Cuid2, 'name' => 'node-'.Str::random(6), 'ip' => 'node.internal', 'team_id' => $team->id, 'private_key_id' => 1]);
    } finally {
        config(['platform.enabled' => $platform]);
    }
}

/** A queued status check of $server, asked for at $askedAt (the time the queue writes in its payload). */
function queuedStatusCheck(Server $server, int $askedAt): JobDecorator
{
    $command = GetContainersStatus::makeJob($server);
    $command->setJob(new SyncJob(app(), (string) json_encode(['createdAt' => $askedAt]), 'redis', 'high'));

    return $command;
}

/**
 * Runs a queued check as the worker does, through its middleware; $then runs inside the check.
 */
function runStatusCheck(JobDecorator $command, int &$runs, ?Closure $then = null): void
{
    (new Pipeline(app()))->send($command)->through($command->middleware())->then(function (JobDecorator $command) use (&$runs, $then) {
        $runs++;
        $command->handle();
        $then && $then();
    });
}

it('puts the coalesced check in place of the status check of Coolify', function () {
    $server = statusServer();

    expect(app(GetContainersStatus::class))->toBeInstanceOf(CoalescedContainersStatus::class)
        ->and(GetContainersStatus::makeJob($server)->middleware())->toEqual([new ContainersStatusChecks($server->id)]);

    // Without the platform, the check of Coolify as is.
    config(['platform.enabled' => false]);
    expect(GetContainersStatus::makeJob($server)->middleware())->toBe([]);
});

it('runs once the checks a slow panel asked for at once, and again those asked for later', function () {
    $server = statusServer();
    $runs = 0;

    $askedAt = now()->getTimestamp();
    foreach (range(1, 9) as $poll) {
        runStatusCheck(queuedStatusCheck($server, $askedAt), $runs);
    }
    expect($runs)->toBe(1)
        ->and(ContainersStatusChecks::startedAt($server->id))->toBe($askedAt);

    $this->travel(10)->seconds();
    runStatusCheck(queuedStatusCheck($server, now()->getTimestamp()), $runs);
    expect($runs)->toBe(2);
});

it('drops a queued check asked for before a direct check of the server started', function () {
    $server = statusServer();
    $runs = 0;
    $askedAt = now()->getTimestamp();

    // The check of every minute calls the action itself, out of the queue.
    $this->travel(2)->seconds();
    GetContainersStatus::run($server);

    runStatusCheck(queuedStatusCheck($server, $askedAt), $runs);
    expect($runs)->toBe(0)
        ->and(ContainersStatusChecks::startedAt($server->id))->toBe(now()->getTimestamp());
});

it('runs one check after the running one for all those asked for meanwhile', function () {
    Queue::fake();
    $server = statusServer();
    $runs = 0;

    runStatusCheck(queuedStatusCheck($server, now()->getTimestamp()), $runs, function () use ($server, &$runs) {
        // Asked for while the first one runs: they need a check that starts later.
        $this->travel(3)->seconds();
        foreach (range(1, 3) as $poll) {
            runStatusCheck(queuedStatusCheck($server, now()->getTimestamp()), $runs);
        }
    });

    expect($runs)->toBe(1);
    Queue::assertPushed(JobDecorator::class, 1);
    Queue::assertPushed(JobDecorator::class, fn (JobDecorator $job) => $job->decorates(GetContainersStatus::class) && $job->getParameters()[0]->is($server));

    // Nothing was asked for during the next one: no other follows it.
    $this->travel(1)->seconds();
    runStatusCheck(queuedStatusCheck($server, now()->getTimestamp()), $runs);
    expect($runs)->toBe(2);
    Queue::assertPushed(JobDecorator::class, 1);
});

it('does not coalesce the checks of different servers', function () {
    $first = statusServer();
    $second = statusServer();
    $runs = 0;
    $askedAt = now()->getTimestamp();

    runStatusCheck(queuedStatusCheck($first, $askedAt), $runs);
    runStatusCheck(queuedStatusCheck($second, $askedAt), $runs);

    expect($runs)->toBe(2);
});

it('runs every check as Coolify does without the platform', function () {
    config(['platform.enabled' => false]);
    $server = statusServer();
    $runs = 0;
    $askedAt = now()->getTimestamp();

    foreach (range(1, 3) as $poll) {
        runStatusCheck(queuedStatusCheck($server, $askedAt), $runs);
    }

    expect($runs)->toBe(3)
        ->and(ContainersStatusChecks::startedAt($server->id))->toBe(0);
});
