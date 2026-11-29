<?php

namespace App\Console\Commands;

use App\Models\Server;
use Illuminate\Console\Command;

/**
 * Where browsers reach the proxy of a node, when it is not on 80 and 443: the local environment
 * publishes it elsewhere when those ports are in use, and the addresses of the applications
 * (links, SERVICE_URL_*, COOLIFY_URL) must carry the ports it really uses.
 */
class PlatformNodePorts extends Command
{
    protected $signature = 'platform:node-ports {server : name or uuid of the node} {--http= : public HTTP port} {--https= : public HTTPS port} {--show : print the ports and change nothing}';

    protected $description = 'Set (or show) the ports where browsers reach the proxy of a node';

    public function handle(): int
    {
        $server = Server::query()->where('uuid', $this->argument('server'))->orWhere('name', $this->argument('server'))->first();
        if (! $server) {
            $this->error("No server is called {$this->argument('server')}.");

            return self::FAILURE;
        }
        if (! $this->option('show')) {
            $ports = [];
            foreach (['http' => 'public_http_port', 'https' => 'public_https_port'] as $option => $column) {
                $value = $this->option($option);
                if ($value === null) {
                    continue;
                }
                if (! ctype_digit((string) $value) || (int) $value < 1 || (int) $value > 65535) {
                    $this->error("--{$option} must be a port (1-65535), not {$value}.");

                    return self::FAILURE;
                }
                $ports[$column] = in_array((int) $value, [80, 443], true) && (int) $value === ($option === 'http' ? 80 : 443) ? null : (int) $value;
            }
            $server->forceFill($ports)->save();
        }
        $this->line('http='.($server->public_http_port ?? 80).' https='.($server->public_https_port ?? 443));

        return self::SUCCESS;
    }
}
