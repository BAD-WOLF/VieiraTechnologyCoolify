<?php

namespace App\Services\Platform;

use App\Models\Server;
use Spatie\Url\Url;

/**
 * The address people and applications use for a domain. In Coolify the port of a domain is the
 * port of the container the proxy sends to, never where browsers connect: they connect to the
 * proxy of the server, on 80 and 443, or on the ports the server publishes it on instead
 * (public_http_port, public_https_port).
 */
final class PublicUrl
{
    /** The port of $scheme where the proxy of $server is reached, when it is not the default one. */
    public static function port(?string $scheme, ?Server $server): ?int
    {
        if ($server === null) {
            return null;
        }
        $https = strtolower((string) $scheme) === 'https';
        $port = (int) ($https ? $server->public_https_port : $server->public_http_port);

        return $port > 0 && $port !== ($https ? 443 : 80) ? $port : null;
    }

    /** "scheme://host[:public port]/path" for a domain of $server, as links show it (getFqdnWithoutPort). */
    public static function of(string $domain, ?Server $server): string
    {
        try {
            $url = Url::fromString(trim($domain));
            $port = self::port($url->getScheme(), $server);

            return $url->getScheme().'://'.$url->getHost().($port !== null ? ":{$port}" : '').$url->getPath();
        } catch (\Throwable) {
            return $domain;
        }
    }

    /** Every address of a comma-separated list of domains, as environment variables have them (COOLIFY_URL). */
    public static function list(string $domains, ?Server $server): string
    {
        return collect(explode(',', $domains))->map(fn (string $domain) => trim($domain))->filter()
            ->map(function (string $domain) use ($server) {
                try {
                    $url = Url::fromString($domain);

                    return (string) $url->withPort(self::port($url->getScheme(), $server));
                } catch (\Throwable) {
                    return $domain;
                }
            })->implode(',');
    }
}
