<?php

namespace App\Services\Platform;

use App\Models\Application;

/**
 * What the ports of the services of a Docker Compose application speak, found out after they
 * start (resources/scripts/probe-service.sh) and never from names: a service whose routed port
 * does not speak HTTP (FastCGI, a database, a broker...) cannot have a domain, since a reverse
 * proxy could only answer 502 there; an HTTP server that does not serve the Host of its domain
 * answers 404 where another name works. A deployment fixes what it finds once and says so; what
 * the user sets afterwards (routing a service again, clearing the Host it set) always wins.
 */
final class ServiceProtocols
{
    /** Protocols a reverse proxy cannot route HTTP to. */
    public const NOT_HTTP = ['fastcgi', 'tcp'];

    /** What an HTTP server answers for a name it does not serve. */
    private const UNSERVED = ['400', '404', '421'];

    /**
     * What the last deployment found, by service (by its name in the repository), with what the
     * deployments changed for it: the domain one removed (removed_domain), the Host one set
     * (upstream_host_set), and whether the user routes it anyway (routed_by_user).
     *
     * @return array<string, array{protocol: string, port: int, detail: string, commit: ?string, checked_at: string, removed_domain?: string, upstream_host_set?: string, routed_by_user?: bool}>
     */
    public static function of(Application $application): array
    {
        $analysis = json_decode((string) $application->compose_analysis, true);

        return is_array($analysis['services'] ?? null) ? $analysis['services'] : [];
    }

    /**
     * What a deployment found about a service that does not speak HTTP, unless the user routes
     * it anyway.
     *
     * @return array{protocol: string, port: int, detail: string, commit: ?string, checked_at: string}|null
     */
    public static function notHttp(Application $application, string $service): ?array
    {
        $found = self::of($application)[$service] ?? null;

        return $found !== null && in_array($found['protocol'] ?? null, self::NOT_HTTP, true) && ! ($found['routed_by_user'] ?? false) ? $found : null;
    }

    /** Whether the user routes $service although a deployment found that it does not speak HTTP. */
    public static function routedByUser(Application $application, string $service): bool
    {
        return (bool) (self::of($application)[$service]['routed_by_user'] ?? false);
    }

    /**
     * The user routes $service again (a probe was wrong, or they want its domain anyway): no
     * deployment removes its domain again, they only tell what its port answers.
     *
     * @return ?string the domain a deployment removed, to give it back
     */
    public static function routeAgain(Application $application, string $service): ?string
    {
        $services = self::of($application);
        $domain = $services[$service]['removed_domain'] ?? null;
        $services[$service] = [...($services[$service] ?? []), 'routed_by_user' => true];
        unset($services[$service]['removed_domain']);
        self::store($application, $services);

        return is_string($domain) && $domain !== '' ? $domain : null;
    }

    /**
     * Keeps what a deployment changed by itself, by service: the domain it removed or the Host it
     * set (so the user can undo it, and no deployment sets it again once the user cleared it).
     *
     * @param  array<string, string>  $values
     */
    public static function rememberFix(Application $application, string $key, array $values): void
    {
        $services = self::of($application);
        foreach ($values as $service => $value) {
            $services[$service] = [...($services[$service] ?? []), $key => $value];
        }
        self::store($application, $services);
    }

    /**
     * The name the HTTP server of a service serves when it serves none of the hosts of its
     * domains: another name it was asked for answers something else than 400, 404 or 421 (even an
     * error of the application). Null when one of its domains works, or no other name does.
     *
     * @param  array<string, string>  $statuses  HTTP status by Host header
     * @param  list<string>  $hosts  the hosts of its domains
     */
    public static function servedName(array $statuses, array $hosts): ?string
    {
        if ($hosts === []) {
            return null;
        }
        foreach ($hosts as $host) {
            if (! in_array($statuses[$host] ?? '', self::UNSERVED, true)) {
                return null;
            }
        }
        foreach ($statuses as $host => $status) {
            if (! in_array((string) $host, $hosts, true) && ! in_array($status, [...self::UNSERVED, '000'], true)) {
                return (string) $host;
            }
        }

        return null;
    }

    /**
     * Services the proxy routes: the hosts of their routers and the port it sends to (null when
     * the labels leave it to the port the container exposes).
     *
     * @return array<string, array{hosts: list<string>, port: ?int}>
     */
    public static function routes(array $compose): array
    {
        $routes = [];
        foreach ((array) ($compose['services'] ?? []) as $service => $definition) {
            $hosts = [];
            $port = null;
            foreach (LabelPolicy::toPairs((array) data_get($definition, 'labels', [])) as [$key, $value]) {
                if (preg_match('/^traefik\.http\.routers\.[^.]+\.rule$/', $key)) {
                    preg_match_all('/Host\(`([^`]+)`\)/', $value, $matches);
                    $hosts = [...$hosts, ...$matches[1]];
                } elseif (preg_match('/^traefik\.http\.services\.[^.]+\.loadbalancer\.server\.port$/', $key) && ctype_digit($value)) {
                    $port = (int) $value;
                } elseif (preg_match('/^caddy_\d+$/', $key)) {
                    foreach (preg_split('/[\s,]+/', $value) as $address) {
                        $host = parse_url(str_contains($address, '://') ? $address : "http://$address", PHP_URL_HOST);
                        if (is_string($host) && $host !== '') {
                            $hosts[] = $host;
                        }
                    }
                } elseif (self::isCaddyUpstream($key) && preg_match('/\{\{upstreams (\d+)\}\}/', $value, $match)) {
                    $port ??= (int) $match[1];
                }
            }
            if ($hosts !== []) {
                $routes[(string) $service] = ['hosts' => array_values(array_unique($hosts)), 'port' => $port];
            }
        }

        return $routes;
    }

    /** The compose without the labels of the reverse proxy on $services. */
    public static function withoutProxyLabels(array $compose, array $services): array
    {
        foreach ($services as $service) {
            if (! isset($compose['services'][$service]['labels'])) {
                continue;
            }
            $kept = [];
            foreach ((array) $compose['services'][$service]['labels'] as $key => $value) {
                $name = is_int($key) ? trim(str((string) $value)->before('=')->value()) : (string) $key;
                if (str_starts_with($name, 'traefik.') || preg_match('/^caddy(_\d+)?(\.|$)/', $name)) {
                    continue;
                }
                is_int($key) ? $kept[] = $value : $kept[$key] = $value;
            }
            $compose['services'][$service]['labels'] = $kept;
        }

        return $compose;
    }

    /**
     * Services that declare depends_on one of $services: started before them, they may still
     * reach the containers that $services had (their address was resolved at their start).
     *
     * @return list<string>
     */
    public static function dependents(array $compose, array $services): array
    {
        $dependents = [];
        foreach ((array) ($compose['services'] ?? []) as $name => $definition) {
            $dependsOn = (array) data_get($definition, 'depends_on', []);
            $names = array_map('strval', array_is_list($dependsOn) ? $dependsOn : array_keys($dependsOn));
            if (! in_array((string) $name, $services, true) && array_intersect($services, $names) !== []) {
                $dependents[] = (string) $name;
            }
        }

        return $dependents;
    }

    /** A Host header the proxy may send instead of the browser's: a name, maybe with a port. */
    public static function validUpstreamHost(?string $host): bool
    {
        return is_string($host) && strlen($host) <= 255 && preg_match('/^[A-Za-z0-9]([A-Za-z0-9.-]*[A-Za-z0-9])?(:\d{1,5})?$/', $host) === 1;
    }

    /**
     * The proxy sends $hosts[service] as the Host of the requests to each service (its web server
     * answers a fixed name), and the browser's in X-Forwarded-Host, as both proxies do.
     *
     * @param  array<string, string>  $hosts  by service
     */
    public static function withUpstreamHosts(array $compose, array $hosts, string $suffix): array
    {
        foreach ($hosts as $service => $host) {
            if (! isset($compose['services'][$service]) || ! self::validUpstreamHost($host)) {
                continue;
            }
            $labels = (array) ($compose['services'][$service]['labels'] ?? []);
            $map = [];
            foreach (LabelPolicy::toPairs($labels) as [$key, $value]) {
                $map[$key] = $value;
            }
            $middleware = 'hostrema-host-'.trim(preg_replace('/[^a-z0-9]+/', '-', strtolower("{$service}-{$suffix}")), '-');
            foreach (array_keys($map) as $key) {
                if (preg_match('/^traefik\.http\.routers\.([^.]+)\.rule$/', $key, $match)) {
                    $map["traefik.http.middlewares.{$middleware}.headers.customrequestheaders.Host"] = $host;
                    $chain = "traefik.http.routers.{$match[1]}.middlewares";
                    $map[$chain] = implode(',', [...array_filter(explode(',', (string) ($map[$chain] ?? ''))), $middleware]);
                } elseif (self::isCaddyUpstream($key)) {
                    $map["{$key}.header_up"] = "Host {$host}";
                }
            }
            $compose['services'][$service]['labels'] = array_is_list($labels)
                ? array_map(fn (string $key, string $value) => "{$key}={$value}", array_keys($map), array_values($map))
                : $map;
        }

        return $compose;
    }

    /**
     * The compose with the proxy of $services sending to a port of their container: their domain
     * had none, and the lowest port the container exposes, where a proxy goes then, does not speak
     * HTTP.
     *
     * @param  array<string, int>  $ports  by service
     */
    public static function withPorts(array $compose, array $ports): array
    {
        foreach ($ports as $service => $port) {
            if (! isset($compose['services'][$service])) {
                continue;
            }
            $labels = (array) ($compose['services'][$service]['labels'] ?? []);
            $map = [];
            foreach (LabelPolicy::toPairs($labels) as [$key, $value]) {
                $map[$key] = $value;
            }
            foreach (array_keys($map) as $key) {
                if (preg_match('/^traefik\.http\.routers\.([^.]+)\.rule$/', $key, $match)) {
                    $name = (string) ($map["traefik.http.routers.{$match[1]}.service"] ?? $match[1]);
                    $map["traefik.http.routers.{$match[1]}.service"] = $name;
                    $map["traefik.http.services.{$name}.loadbalancer.server.port"] = (string) $port;
                } elseif (self::isCaddyUpstream($key)) {
                    $map[$key] = "{{upstreams {$port}}}";
                }
            }
            $compose['services'][$service]['labels'] = array_is_list($labels)
                ? array_map(fn (string $key, string $value) => "{$key}={$value}", array_keys($map), array_values($map))
                : $map;
        }

        return $compose;
    }

    /** The domains of a service (URLs separated by commas) with $port where they have none. */
    public static function withPort(string $domains, int $port): string
    {
        return collect(explode(',', $domains))
            ->map(fn (string $domain) => trim($domain))
            ->filter()
            ->map(fn (string $domain) => preg_replace('#^(https?://[^/:?\#]+)(?=$|[/?\#])#i', '${1}:'.$port, $domain) ?? $domain)
            ->implode(',');
    }

    /**
     * The port a domain without one should go to: the lowest port of the container that speaks
     * HTTP. A proxy sends such a domain to the lowest port the container exposes; when that one
     * does not speak HTTP (the SMTP port of a mail server, next to its web interface), the domain
     * gets this port. The other ports are other protocols of the service, reached directly.
     *
     * @param  array<int, array{protocol: string}>  $results  by port, every port the container exposes
     */
    public static function httpPort(array $results): ?int
    {
        ksort($results);
        foreach ($results as $port => $result) {
            if (($result['protocol'] ?? null) === 'http') {
                return (int) $port;
            }
        }

        return null;
    }

    /** What a port answered, in words: "speaks FastCGI", "refuses connections"... */
    public static function describe(array $result): string
    {
        $detail = filled($result['detail'] ?? null) ? " (it answered \"{$result['detail']}\")" : '';

        return match ($result['protocol'] ?? null) {
            'http' => 'speaks HTTP',
            'https' => 'speaks HTTPS (TLS)',
            'fastcgi' => 'speaks FastCGI',
            'tcp' => "speaks another protocol{$detail}",
            'silent' => 'accepts connections and says nothing',
            'closed' => 'refuses connections',
            default => 'did not answer',
        };
    }

    /** A label of Caddy with the upstream of a domain: caddy_0.handle_path.0_reverse_proxy, as Coolify writes it. */
    private static function isCaddyUpstream(string $key): bool
    {
        return (bool) preg_match('/^caddy_\d+(\.handle(_path)?\.\d+_reverse_proxy|\.reverse_proxy)$/', $key);
    }

    /**
     * The domains of an application (docker_compose_domains) without those of $services, which
     * are kept under the name the form uses (php-fpm is php_fpm), as the parser reads them; what
     * else is set for a service (the Host sent to it) stays.
     *
     * @return array{0: array, 1: array<string, string>} the domains left, and the domain removed by service
     */
    public static function withoutDomains(array $domains, array $services): array
    {
        $removed = [];
        foreach ($services as $service) {
            foreach (array_unique([str($service)->replace('-', '_')->replace('.', '_')->value(), $service]) as $key) {
                if (filled(data_get($domains, "{$key}.domain"))) {
                    $removed[$service] = (string) $domains[$key]['domain'];
                    unset($domains[$key]['domain']);
                    if (array_filter((array) $domains[$key], 'filled') === []) {
                        unset($domains[$key]);
                    }
                }
            }
        }

        return [$domains, $removed];
    }

    /** Command (on the server) that probes $host:$port from $helper. */
    public static function probeCommand(string $helper, string $host, int $port, array $hosts): string
    {
        $arguments = implode(' ', array_map('escapeshellarg', [$host, (string) $port, ...$hosts]));

        return 'docker exec '.escapeshellarg($helper).' bash -c '.escapeshellarg('bash '.GitCheckout::DIR."/probe-service.sh $arguments");
    }

    /** @return array{protocol: string, detail: string, statuses: array<string, string>} */
    public static function parse(string $output): array
    {
        $result = ['protocol' => 'unknown', 'detail' => '', 'statuses' => []];
        foreach (preg_split('/\R/', trim($output)) as $line) {
            if (preg_match('/^protocol (\S+) ?(.*)$/', $line, $match)) {
                $result['protocol'] = $match[1];
                $result['detail'] = $match[2];
            } elseif (preg_match('/^status (\S+) (\d{3})$/', $line, $match)) {
                $result['statuses'][$match[1]] = $match[2];
            }
        }

        return $result;
    }

    /**
     * What to tell about a probed port: [level, message], level "error" when the proxy cannot
     * route the domain there.
     *
     * @param  array{protocol: string, detail: string, statuses: array<string, string>}  $result
     * @param  list<string>  $hosts  the hosts of its domains
     * @param  bool  $unrouted  whether the deployment removes the route (else the user must)
     * @param  ?string  $field  the name of the service in the settings of the application (a
     *                          preview deploys it as <name>-pr-N)
     * @param  bool  $routedByUser  whether the user routes it anyway (it keeps its domain)
     * @param  ?int  $waited  for a port the container exposes: how long the deployment waited for
     *                        it to listen (an application can take longer to start)
     * @return list<array{0: string, 1: string}>
     */
    public static function diagnose(string $service, int $port, array $result, array $hosts, bool $unrouted = true, ?string $field = null, bool $routedByUser = false, ?int $waited = null): array
    {
        $domains = implode(', ', $hosts);
        $route = match (true) {
            $routedByUser => "It keeps its domain ({$domains}), as you route it again: remove the domain if the probe is right",
            $unrouted => "Its domain ({$domains}) was removed",
            default => "Remove its domain ({$domains})",
        };

        return match ($result['protocol']) {
            'http' => [...self::virtualHosts($service, $port, $result['statuses'], $hosts, $field ?? $service), ...self::applicationErrors($service, $port, $result['statuses'], $hosts)],
            'https' => [['warning', "Service {$service} speaks HTTPS on port {$port}: the proxy sends it plain HTTP, so {$domains} fails. Make it listen with plain HTTP on that port (the proxy handles TLS)."]],
            'fastcgi' => [['error', "Service {$service} speaks FastCGI on port {$port}, not HTTP: a domain there can only answer 502. {$route}; the HTTP server of the application reaches it at {$service}:{$port}."]],
            'tcp' => [['error', "Service {$service} does not speak HTTP on port {$port} (it answered \"{$result['detail']}\"): a domain there can only answer 502. {$route}; the other services reach it at {$service}:{$port}."]],
            'silent' => [['warning', "Service {$service} accepts connections on port {$port} but did not answer an HTTP request: check that its HTTP server listens on that port."]],
            'closed' => [['warning', $waited !== null
                ? "Service {$service} was not listening yet on port {$port}, the port its container exposes, where the proxy sends {$domains}, {$waited} seconds after it started: if it is still starting (caches, migrations...), the domain answers once it listens; if it never does, its logs tell why."
                : "Service {$service} does not listen on port {$port}, where the proxy sends {$domains}: set the port in the domain (http://domain:PORT) or make it listen there."]],
            default => [['warning', "Service {$service} could not be probed on port {$port}."]],
        };
    }

    /**
     * Whether a port of the service answered something that tells what it speaks: a container can
     * run before its server listens, so a port that is closed or silent may still be starting.
     *
     * @param  array<int, array{protocol: string}>  $results
     */
    public static function answered(array $results): bool
    {
        foreach ($results as $result) {
            if (in_array($result['protocol'] ?? null, ['http', 'https', 'fastcgi', 'tcp'], true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * The probes of the ports of one service worth telling, most conclusive first: when one port
     * answered (HTTP, FastCGI...), the others that said nothing are only other exposed ports.
     *
     * @param  array<int, array{protocol: string, detail: string, statuses: array<string, string>}>  $results  by port
     * @return array<int, array{protocol: string, detail: string, statuses: array<string, string>}>
     */
    public static function conclusive(array $results): array
    {
        $rank = fn (array $result) => match ($result['protocol']) {
            'http', 'https', 'fastcgi', 'tcp' => 3, 'silent' => 2, 'closed' => 1, default => 0,
        };
        uasort($results, fn (array $a, array $b) => $rank($b) <=> $rank($a));
        $best = $results === [] ? 0 : $rank(reset($results));

        return $best === 3 ? array_filter($results, fn (array $result) => $rank($result) === 3) : $results;
    }

    /**
     * Keeps what this deployment found.
     *
     * @param  array<string, array{protocol: string, port: int, detail: string}>  $found
     */
    public static function remember(Application $application, array $found, ?string $commit): void
    {
        $services = self::of($application);
        foreach ($found as $service => $result) {
            $services[$service] = [...($services[$service] ?? []), ...$result, 'commit' => $commit, 'checked_at' => now()->toIso8601String()];
        }
        self::store($application, $services);
    }

    /** @param  array<string, array<string, mixed>>  $services */
    private static function store(Application $application, array $services): void
    {
        ComposeAnalysis::put($application, 'services', $services);
    }

    /**
     * The HTTP server answers, but what runs behind it fails: the container works, the
     * application does not.
     *
     * @param  array<string, string>  $statuses  HTTP status by Host header
     * @param  list<string>  $hosts
     * @return list<array{0: string, 1: string}>
     */
    private static function applicationErrors(string $service, int $port, array $statuses, array $hosts): array
    {
        $failing = array_values(array_filter($hosts, fn (string $host) => ($statuses[$host][0] ?? '') === '5'));
        if ($failing === []) {
            return [];
        }

        return [['warning', "Service {$service} answers {$statuses[$failing[0]]} for ".implode(', ', $failing)." on port {$port}: its HTTP server is up, but the application behind it fails. Its log says why."]];
    }

    /**
     * @param  array<string, string>  $statuses  HTTP status by Host header
     * @param  list<string>  $hosts
     * @return list<array{0: string, 1: string}>
     */
    private static function virtualHosts(string $service, int $port, array $statuses, array $hosts, string $field): array
    {
        $failing = array_filter($hosts, fn (string $host) => in_array($statuses[$host] ?? '', self::UNSERVED, true));
        // Another name answered something else (even an error of the application): another server serves it.
        $working = array_keys(array_filter($statuses, fn (string $status, string|int $host) => ! in_array((string) $host, $hosts, true) && ! in_array($status, [...self::UNSERVED, '000'], true), ARRAY_FILTER_USE_BOTH));
        if ($failing === [] || $working === []) {
            return [];
        }
        $failing = array_values($failing);

        return [['warning', "Service {$service} answers {$statuses[$failing[0]]} for ".implode(', ', $failing)." but {$statuses[$working[0]]} for {$working[0]} on port {$port}: its HTTP server does not serve the domain (it serves other names, and what answers the rest says {$statuses[$failing[0]]}). The proxy keeps the Host the browser sends. Add the domain to the names its configuration serves, make the server that serves the application the default one, or set \"Host sent to {$field}\" to {$working[0]} next to its domain."]];
    }
}
