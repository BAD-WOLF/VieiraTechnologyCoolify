<?php

namespace App\Services\Platform;

use App\Actions\Docker\GetContainersStatus;
use App\Models\Server;
use Closure;
use Illuminate\Contracts\Queue\Job;
use Illuminate\Support\Facades\Cache;

/**
 * The status checks of a server (GetContainersStatus: an SSH call and a docker inspect of every
 * container of the server) are coalesced on the platform. Every open resource page asks for one
 * every 10 seconds, and a panel that is slow sends at once the polls it held back: the checks
 * piled up, kept the panel and the node busy and made the next requests slower still.
 *
 * Used as the middleware of the queued checks:
 * - a check asked for before another check of the same server started is dropped, as that one
 *   already reads the containers as they were;
 * - one queued check of a server runs at a time: one asked for meanwhile is dropped, and a single
 *   check runs after the one running.
 */
class ContainersStatusChecks
{
    public function __construct(public int $serverId) {}

    public function handle(object $command, Closure $next): mixed
    {
        if (self::startedAt($this->serverId) >= self::askedAt($command)) {
            return null;
        }
        if (! Cache::add(self::key($this->serverId, 'running'), true, 600)) {
            Cache::put(self::key($this->serverId, 'wanted'), true, 600);

            return null;
        }
        try {
            return $next($command);
        } finally {
            Cache::forget(self::key($this->serverId, 'running'));
            if (Cache::pull(self::key($this->serverId, 'wanted')) && ($server = Server::query()->find($this->serverId))) {
                GetContainersStatus::dispatch($server);
            }
        }
    }

    /**
     * A check of the server starts reading its containers (queued or called directly, like the
     * server check of every minute).
     */
    public static function started(int $serverId): void
    {
        Cache::put(self::key($serverId, 'started'), now()->getTimestamp(), now()->addHour());
    }

    public static function startedAt(int $serverId): int
    {
        return (int) Cache::get(self::key($serverId, 'started'), 0);
    }

    /**
     * When the queued check was asked for (the time the queue wrote in its payload).
     */
    private static function askedAt(object $command): int
    {
        $job = property_exists($command, 'job') ? $command->job : null;
        $createdAt = $job instanceof Job ? ($job->payload()['createdAt'] ?? null) : null;

        return is_numeric($createdAt) ? (int) $createdAt : now()->getTimestamp();
    }

    private static function key(int $serverId, string $what): string
    {
        return "platform:containers-status:{$serverId}:{$what}";
    }
}
