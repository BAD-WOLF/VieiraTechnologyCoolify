<?php

namespace App\Services\Platform;

/**
 * Whether the containers of a Docker Compose deployment started: "docker compose up -d" returns
 * once they are created, not once they work. A container that exits with an error, restarts in
 * a loop or fails its health check is a failed start; one that exits 0 did its job (a one-off
 * task). That the application answers is checked apart (ServiceProtocols): a container can run
 * while its application fails.
 */
final class ComposeStart
{
    /** Command (on the server) that lists the containers of a Compose project. */
    public static function containersCommand(string $project): string
    {
        return 'docker ps -a --filter '.escapeshellarg("label=com.docker.compose.project={$project}")
            ." --format '{{.Label \"com.docker.compose.service\"}}\t{{.Names}}\t{{.State}}\t{{.Status}}'";
    }

    /**
     * @return list<array{service: string, name: string, state: string, status: string, exit: ?int, health: ?string}>
     */
    public static function parse(string $output): array
    {
        $containers = [];
        foreach (preg_split('/\R/', trim($output)) as $line) {
            $fields = explode("\t", $line);
            if (count($fields) < 4) {
                continue;
            }
            [$service, $name, $state, $status] = $fields;
            preg_match('/^(?:Exited|Restarting) \((-?\d+)\)/', $status, $exit);
            preg_match('/\((healthy|unhealthy|health: starting)\)/', $status, $health);
            $containers[] = [
                'service' => $service, 'name' => $name, 'state' => $state, 'status' => $status,
                'exit' => isset($exit[1]) ? (int) $exit[1] : null, 'health' => $health[1] ?? null,
            ];
        }

        return $containers;
    }

    /** Whether some container may still become healthy or settle. */
    public static function pending(array $containers): bool
    {
        foreach ($containers as $container) {
            if (in_array($container['state'], ['created', 'restarting'], true) || $container['health'] === 'health: starting') {
                return true;
            }
        }

        return false;
    }

    /**
     * The containers that did not start, with why.
     *
     * @return list<array{service: string, name: string, reason: string}>
     */
    public static function problems(array $containers): array
    {
        $problems = [];
        foreach ($containers as $container) {
            $reason = match (true) {
                $container['state'] === 'restarting' => 'restarts in a loop'.($container['exit'] !== null ? " (it exits with code {$container['exit']})" : ''),
                $container['state'] === 'exited' && $container['exit'] !== 0 => 'exited with code '.($container['exit'] ?? '?'),
                $container['state'] === 'dead' => 'is dead',
                $container['state'] === 'created' => 'was created but never started',
                $container['health'] === 'unhealthy' => 'runs, but fails its health check',
                default => null,
            };
            if ($reason !== null) {
                $problems[] = ['service' => $container['service'], 'name' => $container['name'], 'reason' => $reason];
            }
        }

        return $problems;
    }
}
