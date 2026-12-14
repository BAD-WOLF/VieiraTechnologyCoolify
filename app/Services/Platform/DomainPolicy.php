<?php

namespace App\Services\Platform;

use App\Exceptions\PlatformPolicyViolation;
use App\Models\Application;
use App\Models\ApplicationPreview;
use App\Models\EnvironmentVariable;
use App\Models\Service;
use App\Models\ServiceApplication;
use App\Models\Team;

/**
 * Domains are a global namespace on the shared proxies: a host claimed by one team can not be
 * used by any other team (any scheme, port or path), nor a name inside it or above it (they would
 * share cookies and the browser site), and platform hosts are reserved.
 */
class DomainPolicy
{
    /**
     * Variables Coolify turns into the domains of some one-click services (the MinIO console and
     * API, the Logto endpoints): they are domains of the tenant like any FQDN.
     */
    public const SERVICE_DOMAIN_VARIABLES = ['MINIO_BROWSER_REDIRECT_URL', 'MINIO_SERVER_URL', 'LOGTO_ENDPOINT', 'LOGTO_ADMIN_ENDPOINT'];

    /**
     * @return array<int, string>
     */
    public static function hostsFromFqdnList(?string $fqdns): array
    {
        if (blank($fqdns)) {
            return [];
        }
        $hosts = [];
        foreach (preg_split('/[\s,]+/', (string) $fqdns) ?: [] as $fqdn) {
            $host = self::hostOf($fqdn);
            if ($host) {
                $hosts[] = $host;
            }
        }

        return array_values(array_unique($hosts));
    }

    /**
     * Hosts configured for the services of a docker compose based application.
     *
     * @return array<int, string>
     */
    public static function hostsFromComposeDomains(mixed $composeDomains): array
    {
        if (blank($composeDomains)) {
            return [];
        }
        $decoded = is_string($composeDomains) ? json_decode($composeDomains, true) : $composeDomains;
        if (! is_array($decoded)) {
            return [];
        }
        $hosts = [];
        foreach ($decoded as $service) {
            $hosts = array_merge($hosts, self::hostsFromFqdnList((string) data_get($service, 'domain', '')));
        }

        return array_values(array_unique($hosts));
    }

    public static function hostOf(?string $fqdn): ?string
    {
        $fqdn = trim((string) $fqdn);
        if ($fqdn === '') {
            return null;
        }
        if (! str_contains($fqdn, '://')) {
            $fqdn = 'http://'.$fqdn;
        }
        $host = parse_url($fqdn, PHP_URL_HOST);
        if (! is_string($host) || $host === '') {
            return null;
        }

        return rtrim(strtolower($host), '.');
    }

    /**
     * @return array<int, string>
     */
    public static function hostsOwnedBy(Team|int $team): array
    {
        $teamId = $team instanceof Team ? $team->id : $team;
        $hosts = [];
        $applications = Application::query()
            ->whereHas('environment.project', fn ($query) => $query->where('team_id', $teamId))
            ->get(['id', 'fqdn', 'docker_compose_domains']);
        foreach ($applications as $application) {
            $hosts = array_merge($hosts, self::hostsFromFqdnList($application->fqdn), self::hostsFromComposeDomains($application->docker_compose_domains));
        }
        $previews = ApplicationPreview::query()
            ->whereIn('application_id', $applications->pluck('id'))
            ->get(['fqdn', 'docker_compose_domains']);
        foreach ($previews as $preview) {
            $hosts = array_merge($hosts, self::hostsFromFqdnList($preview->fqdn), self::hostsFromComposeDomains($preview->docker_compose_domains));
        }
        $serviceApplications = ServiceApplication::query()
            ->whereHas('service.environment.project', fn ($query) => $query->where('team_id', $teamId))
            ->get(['fqdn']);
        foreach ($serviceApplications as $serviceApplication) {
            $hosts = array_merge($hosts, self::hostsFromFqdnList($serviceApplication->fqdn));
        }
        $serviceIds = Service::query()->whereHas('environment.project', fn ($query) => $query->where('team_id', $teamId))->pluck('id');
        foreach (self::serviceDomainVariables($serviceIds->all()) as $variable) {
            $hosts = array_merge($hosts, self::hostsFromFqdnList((string) $variable->value));
        }

        return array_values(array_unique($hosts));
    }

    /**
     * @param  array<int, int>|null  $serviceIds  null for every service
     * @return \Illuminate\Support\Collection<int, EnvironmentVariable>
     */
    private static function serviceDomainVariables(?array $serviceIds = null): \Illuminate\Support\Collection
    {
        if (is_array($serviceIds) && count($serviceIds) === 0) {
            return collect();
        }

        return EnvironmentVariable::query()
            ->where('resourceable_type', Service::class)
            ->when(is_array($serviceIds), fn ($query) => $query->whereIn('resourceable_id', $serviceIds))
            ->whereIn('key', self::SERVICE_DOMAIN_VARIABLES)
            ->get(['id', 'key', 'value', 'resourceable_id', 'resourceable_type']);
    }

    /**
     * @return array<int, string>
     */
    public static function reservedHosts(): array
    {
        $reserved = [];
        $instanceHost = self::hostOf(data_get(instanceSettings(), 'fqdn'));
        if ($instanceHost) {
            $reserved[] = $instanceHost;
        }
        $baseDomain = self::baseDomain();
        if ($baseDomain) {
            $reserved[] = $baseDomain;
        }
        foreach ((array) config('platform.reserved_hosts', []) as $entry) {
            $entry = strtolower(trim((string) $entry));
            if ($entry === '') {
                continue;
            }
            if (str_contains($entry, '.')) {
                $reserved[] = $entry;
            } elseif ($baseDomain) {
                $reserved[] = "{$entry}.{$baseDomain}";
            }
        }

        return array_values(array_unique($reserved));
    }

    public static function baseDomain(): ?string
    {
        return self::hostOf((string) config('platform.base_domain'));
    }

    /**
     * Hosts outside the platform base domain (customer domains).
     */
    public static function isCustomHost(string $host): bool
    {
        $baseDomain = self::baseDomain();
        if (! $baseDomain) {
            return true;
        }

        return $host !== $baseDomain && ! str_ends_with($host, '.'.$baseDomain);
    }

    /**
     * Ensure every host is valid, not reserved and not used by another team.
     *
     * @param  array<int, string>  $hosts
     */
    public static function assertAvailable(array $hosts, int $teamId): void
    {
        $violations = [];
        $reserved = self::reservedHosts();
        foreach ($hosts as $host) {
            if (! preg_match('/^(?=.{1,253}$)([a-z0-9]([a-z0-9\-]{0,61}[a-z0-9])?)(\.[a-z0-9]([a-z0-9\-]{0,61}[a-z0-9])?)*$/', $host)) {
                $violations[] = "\"{$host}\" is not a valid domain.";

                continue;
            }
            if (in_array($host, $reserved, true)) {
                $violations[] = "The domain \"{$host}\" is reserved by the platform.";

                continue;
            }
            $owner = self::ownerOf($host);
            if (! is_null($owner) && $owner !== $teamId) {
                $violations[] = "The domain \"{$host}\" is already used by another account.";

                continue;
            }
            $related = self::relatedHostOfOtherTeam($host, $teamId);
            if (! is_null($related)) {
                $violations[] = "The domain \"{$host}\" is ".(str_ends_with($host, '.'.$related) ? 'inside' : 'above')." \"{$related}\", which another account uses: a name inside another shares its cookies and its site in the browser.";
            }
        }
        if (count($violations) > 0) {
            throw new PlatformPolicyViolation($violations, 'Domain not allowed');
        }
    }

    /**
     * A host of another team that $host is inside of (shop.example.com for api.shop.example.com) or
     * that is inside $host, or null. Such names share cookies (one can set them for the other) and
     * the browser counts them as one site (SameSite cookies, CSRF checks), so they stay with one
     * team, which may nest its own names as it likes.
     */
    public static function relatedHostOfOtherTeam(string $host, int $teamId): ?string
    {
        $labels = explode('.', $host);
        for ($i = 1; $i < count($labels) - 1; $i++) {
            $parent = implode('.', array_slice($labels, $i));
            $owner = self::ownerOf($parent);
            if (! is_null($owner) && $owner !== $teamId) {
                return $parent;
            }
        }
        foreach (self::hostsInside($host) as $child => $owner) {
            if ($owner !== $teamId) {
                return $child;
            }
        }

        return null;
    }

    /**
     * Hosts in use inside $host (api.shop.example.com for shop.example.com), with the team of each.
     *
     * @return array<string, int>
     */
    private static function hostsInside(string $host): array
    {
        $suffix = '.'.$host;
        $like = '%'.str_replace(['%', '_'], ['\%', '\_'], $suffix).'%';
        $inside = fn (array $hosts) => array_filter($hosts, fn (string $candidate) => str_ends_with($candidate, $suffix));
        $found = [];
        $applications = Application::query()->withoutGlobalScopes()
            ->where(fn ($query) => $query->where('fqdn', 'like', $like)->orWhere('docker_compose_domains', 'like', $like))
            ->with('environment.project:id,team_id')
            ->get(['id', 'fqdn', 'docker_compose_domains', 'environment_id']);
        foreach ($applications as $application) {
            foreach ($inside(array_merge(self::hostsFromFqdnList($application->fqdn), self::hostsFromComposeDomains($application->docker_compose_domains))) as $child) {
                $found[$child] = (int) data_get($application, 'environment.project.team_id');
            }
        }
        $previews = ApplicationPreview::query()
            ->where(fn ($query) => $query->where('fqdn', 'like', $like)->orWhere('docker_compose_domains', 'like', $like))
            ->get(['id', 'fqdn', 'docker_compose_domains', 'application_id']);
        foreach ($previews as $preview) {
            $children = $inside(array_merge(self::hostsFromFqdnList($preview->fqdn), self::hostsFromComposeDomains($preview->docker_compose_domains)));
            $application = $children === [] ? null : Application::query()->withoutGlobalScopes()->with('environment.project:id,team_id')->find($preview->application_id);
            foreach ($children as $child) {
                $found[$child] = (int) data_get($application, 'environment.project.team_id');
            }
        }
        $serviceApplications = ServiceApplication::query()
            ->where('fqdn', 'like', $like)
            ->with('service.environment.project:id,team_id')
            ->get(['id', 'fqdn', 'service_id']);
        foreach ($serviceApplications as $serviceApplication) {
            foreach ($inside(self::hostsFromFqdnList($serviceApplication->fqdn)) as $child) {
                $found[$child] = (int) data_get($serviceApplication, 'service.environment.project.team_id');
            }
        }
        foreach (self::serviceDomainVariables() as $variable) {
            foreach ($inside(self::hostsFromFqdnList((string) $variable->value)) as $child) {
                $found[$child] = (int) Service::query()
                    ->whereKey($variable->resourceable_id)
                    ->join('environments', 'environments.id', '=', 'services.environment_id')
                    ->join('projects', 'projects.id', '=', 'environments.project_id')
                    ->value('projects.team_id');
            }
        }

        return $found;
    }

    /**
     * Team id that currently uses a host, or null.
     */
    public static function ownerOf(string $host): ?int
    {
        $like = '%'.str_replace(['%', '_'], ['\%', '\_'], $host).'%';
        $candidates = Application::query()
            ->withoutGlobalScopes()
            ->where(fn ($query) => $query->where('fqdn', 'like', $like)->orWhere('docker_compose_domains', 'like', $like))
            ->with('environment.project:id,team_id')
            ->get(['id', 'fqdn', 'docker_compose_domains', 'environment_id']);
        foreach ($candidates as $application) {
            $applicationHosts = array_merge(self::hostsFromFqdnList($application->fqdn), self::hostsFromComposeDomains($application->docker_compose_domains));
            if (in_array($host, $applicationHosts, true)) {
                return (int) data_get($application, 'environment.project.team_id');
            }
        }
        $previews = ApplicationPreview::query()
            ->where(fn ($query) => $query->where('fqdn', 'like', $like)->orWhere('docker_compose_domains', 'like', $like))
            ->get(['id', 'fqdn', 'docker_compose_domains', 'application_id']);
        foreach ($previews as $preview) {
            $previewHosts = array_merge(self::hostsFromFqdnList($preview->fqdn), self::hostsFromComposeDomains($preview->docker_compose_domains));
            if (in_array($host, $previewHosts, true)) {
                $application = Application::query()->withoutGlobalScopes()->with('environment.project:id,team_id')->find($preview->application_id);

                return $application ? (int) data_get($application, 'environment.project.team_id') : null;
            }
        }
        $serviceApplications = ServiceApplication::query()
            ->where('fqdn', 'like', $like)
            ->with('service.environment.project:id,team_id')
            ->get(['id', 'fqdn', 'service_id']);
        foreach ($serviceApplications as $serviceApplication) {
            if (in_array($host, self::hostsFromFqdnList($serviceApplication->fqdn), true)) {
                return (int) data_get($serviceApplication, 'service.environment.project.team_id');
            }
        }
        // Encrypted values: the few variables that hold domains are compared one by one.
        foreach (self::serviceDomainVariables() as $variable) {
            if (in_array($host, self::hostsFromFqdnList((string) $variable->value), true)) {
                $teamId = Service::query()
                    ->whereKey($variable->resourceable_id)
                    ->join('environments', 'environments.id', '=', 'services.environment_id')
                    ->join('projects', 'projects.id', '=', 'environments.project_id')
                    ->value('projects.team_id');

                return is_null($teamId) ? null : (int) $teamId;
            }
        }

        return null;
    }

    /**
     * Number of customer (non-platform) domains used by a team, including the given extra hosts.
     *
     * @param  array<int, string>  $extraHosts
     */
    public static function customHostCount(int $teamId, array $extraHosts = []): int
    {
        $hosts = array_unique(array_merge(self::hostsOwnedBy($teamId), $extraHosts));

        return count(array_filter($hosts, fn ($host) => self::isCustomHost($host)));
    }
}
