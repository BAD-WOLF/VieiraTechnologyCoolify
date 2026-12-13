<?php

namespace App\Actions\Platform;

use App\Actions\Docker\GetContainersStatus;
use App\Models\Server;
use App\Services\Platform\ContainersStatusChecks;
use Illuminate\Support\Collection;

/**
 * GetContainersStatus, bound in its place by PlatformServiceProvider: the same check, whose queued
 * runs are coalesced per server on the platform by ContainersStatusChecks. Without the platform it
 * is the check of Coolify as is.
 */
class CoalescedContainersStatus extends GetContainersStatus
{
    public function handle(Server $server, ?Collection $containers = null, ?Collection $containerReplicates = null)
    {
        if (isPlatform()) {
            ContainersStatusChecks::started($server->id);
        }

        return parent::handle($server, $containers, $containerReplicates);
    }

    /**
     * @return array<int, object>
     */
    public function getJobMiddleware(Server $server): array
    {
        return isPlatform() ? [new ContainersStatusChecks($server->id)] : [];
    }
}
