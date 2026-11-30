<?php

namespace App\Services\Platform;

/**
 * What a Docker Compose file asks that the platform does not give a tenant, turned into what it
 * does give, before TenantContainerPolicy checks the file: names are scoped to the resource, and
 * what would reach outside of it (privileges, host namespaces, devices, host paths, networks of
 * others, proxy labels for domains of others...) is left out. Each change is a notice of the
 * deployment ("Fixed automatically: ..."); what can not be made acceptable this way stays a
 * violation of the policy. A repair only narrows the file: it never grants what the policy
 * refuses.
 *
 * Scoping (names of networks, volumes and containers) changes nothing of what the stack does and
 * always applies. Narrowing (privileges, host paths and namespaces, networks of others, labels of
 * other domains...) leaves out something the stack asked for: it applies to deployments, not to
 * the one-click templates and stacks checked before they are created, which are refused when they
 * need it (ServiceTemplates).
 */
final class ComposeRepair
{
    /** Files of the host a container asks for (the image has its own): left out, never a volume. */
    private const HOST_FILES = ['/etc/localtime', '/etc/timezone', '/etc/hostname', '/etc/hosts', '/etc/resolv.conf', '/etc/machine-id', '/etc/passwd', '/etc/group', '/etc/shadow'];

    /** @var list<string> */
    private array $notices = [];

    public function __construct(private HardeningContext $context, private bool $beforeParsing = false, private bool $narrowing = true) {}

    /**
     * Coolify names the containers of a stack itself: the container_name of the Docker Compose
     * file stays a name of the service on the networks of the stack (never on a network shared
     * with other stacks), so the services that use it as a host still reach it.
     *
     * @param  array<string, mixed>  $raw  the Docker Compose file of the repository
     * @param  array<string, mixed>  $parsed  what the parser of Coolify made of it
     * @return array{0: array<string, mixed>, 1: list<string>} the parsed file and the notices
     */
    public static function keepContainerNames(array $raw, array $parsed, string $uuid, int $pullRequestId = 0): array
    {
        $notices = [];
        $own = [];
        foreach ((array) ($parsed['networks'] ?? []) as $network => $definition) {
            $external = (bool) data_get($definition, 'external', false);
            $name = (string) data_get($definition, 'name', $network);
            if (! $external || ($uuid !== '' && str_contains($name, $uuid))) {
                $own[] = (string) $network;
            }
        }
        foreach ((array) ($raw['services'] ?? []) as $service => $definition) {
            $wanted = (string) data_get($definition, 'container_name', '');
            $deployed = $pullRequestId !== 0 ? addPreviewDeploymentSuffix((string) $service, $pullRequestId) : (string) $service;
            $current = $parsed['services'][$deployed] ?? null;
            if ($wanted === '' || ! is_array($current) || ! preg_match('/^[A-Za-z0-9][A-Za-z0-9_.-]*$/', $wanted)
                || $wanted === ($current['container_name'] ?? null) || $wanted === $deployed || str_starts_with(strtolower($wanted), 'coolify') || isset($current['network_mode'])) {
                continue;
            }
            $networks = [];
            foreach ((array) ($current['networks'] ?? []) as $network => $settings) {
                [$network, $settings] = is_int($network) ? [(string) $settings, null] : [(string) $network, $settings];
                if (in_array($network, $own, true)) {
                    $settings = is_array($settings) ? $settings : [];
                    $settings['aliases'] = array_values(array_unique([...(array) ($settings['aliases'] ?? []), $wanted]));
                }
                $networks[$network] = $settings;
            }
            if ($networks === [] || array_filter($networks, fn ($settings) => in_array($wanted, (array) data_get($settings, 'aliases', []), true)) === []) {
                continue;
            }
            $parsed['services'][$deployed]['networks'] = $networks;
            $notices[] = __('Fixed automatically').": service \"{$deployed}\": its container_name \"{$wanted}\" stays a name of the service on the networks of the stack (Coolify names the containers itself), so the services that use it reach it.";
        }

        return [$parsed, $notices];
    }

    /**
     * @param  array<string, mixed>  $compose
     * @return array{compose: array<string, mixed>, notices: list<string>}
     */
    public function repair(array $compose): array
    {
        $this->notices = [];
        $services = is_array($compose['services'] ?? null) ? $compose['services'] : [];
        $serviceNames = array_map('strval', array_keys($services));
        $volumes = is_array($compose['volumes'] ?? null) ? $compose['volumes'] : [];
        [$networks, $withoutAddresses] = $this->networks(is_array($compose['networks'] ?? null) ? $compose['networks'] : []);
        $resourceNetwork = $this->resourceNetwork($networks);
        foreach ($services as $name => $service) {
            if (is_array($service)) {
                $services[$name] = $this->service((string) $name, $service, $serviceNames, $volumes, $withoutAddresses, $resourceNetwork);
            }
        }
        $volumes = $this->volumes($volumes, $this->namedVolumesUsed($services));
        foreach (['services' => $services, 'networks' => $networks, 'volumes' => $volumes] as $key => $value) {
            if (array_key_exists($key, $compose) || $value !== []) {
                $compose[$key] = $value;
            }
        }

        return ['compose' => $compose, 'notices' => $this->notices];
    }

    private function fixed(string $what): void
    {
        $this->notices[] = __('Fixed automatically').': '.$what;
    }

    private function containsUuid(string $value): bool
    {
        return $this->context->resourceUuid !== '' && str_contains(strtolower($value), strtolower($this->context->resourceUuid));
    }

    /** A name of the resource for $name: "<uuid>_<name>". */
    private function scoped(string $name): string
    {
        return $this->containsUuid($name) ? $name : $this->context->resourceUuid.'_'.$name;
    }

    /**
     * @param  array<string, mixed>  $networks
     * @return array{0: array<string, mixed>, 1: list<string>} the networks, and those that lost their addresses
     */
    private function networks(array $networks): array
    {
        $withoutAddresses = [];
        foreach ($networks as $name => $definition) {
            $name = (string) $name;
            if (! is_array($definition)) {
                continue;
            }
            $external = data_get($definition, 'external', false);
            $explicit = data_get($definition, 'name');
            if (is_array($external)) {
                $explicit = data_get($external, 'name', $explicit);
                $external = true;
            }
            if ((bool) $external) {
                $networkName = (string) ($explicit ?? $name);
                if ($this->narrowing && ! in_array($networkName, $this->context->allowedNetworks, true)) {
                    $networks[$name] = ['name' => $this->scoped($name)];
                    $this->fixed("network \"{$networkName}\" is external and is not one of yours: the stack gets a network of its own in its place, \"{$this->scoped($name)}\", where its services reach each other.");
                }

                continue;
            }
            if (filled($explicit) && ! $this->containsUuid((string) $explicit) && ! in_array($explicit, $this->context->allowedNetworks, true)) {
                $networks[$name]['name'] = $this->scoped($name);
                $this->fixed("network \"{$name}\" is named \"{$explicit}\" in the Docker Compose file; on the platform it is named after the application, \"{$this->scoped($name)}\", and the services reach each other on it as before.");
            }
            if (! $this->narrowing) {
                continue;
            }
            $driver = data_get($definition, 'driver');
            if (! is_null($driver) && $driver !== 'bridge') {
                unset($networks[$name]['driver']);
                $this->fixed("network \"{$name}\" uses the driver \"{$driver}\", which the platform does not offer: it is a bridge network of the application.");
            }
            if (! empty(data_get($definition, 'driver_opts'))) {
                unset($networks[$name]['driver_opts']);
                $this->fixed("network \"{$name}\": its driver options are not available on the platform and were left out.");
            }
            if (! empty(data_get($definition, 'ipam'))) {
                unset($networks[$name]['ipam']);
                $withoutAddresses[] = $name;
                $this->fixed("network \"{$name}\": its addresses (ipam) are not available on the platform and were left out; Docker chooses them, and the services reach each other by name.");
            }
        }

        return [$networks, $withoutAddresses];
    }

    /** The network of the resource the proxy joins ("<uuid>", "<uuid>-<pull request>"), if the file has it. */
    private function resourceNetwork(array $networks): ?string
    {
        $pattern = '/^'.preg_quote($this->context->resourceUuid, '/').'(-\d+)?$/';
        foreach (array_keys($networks) as $name) {
            if ($this->context->resourceUuid !== '' && preg_match($pattern, (string) $name)) {
                return (string) $name;
            }
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $volumes
     * @param  list<string>  $used  named volumes the services mount
     * @return array<string, mixed>
     */
    private function volumes(array $volumes, array $used): array
    {
        foreach ($volumes as $name => $definition) {
            $name = (string) $name;
            if (! is_array($definition)) {
                continue;
            }
            $driver = data_get($definition, 'driver');
            if (! $this->narrowing) {
                // Checked as it is.
            } elseif (! is_null($driver) && $driver !== 'local') {
                unset($volumes[$name]['driver'], $volumes[$name]['driver_opts']);
                $this->fixed("volume \"{$name}\" uses the driver \"{$driver}\", which the platform does not offer: it is a volume of the application on its server.");
            } elseif (! empty(data_get($definition, 'driver_opts'))) {
                unset($volumes[$name]['driver_opts']);
                $this->fixed("volume \"{$name}\": its driver options (a path of the host or a network filesystem) are not available on the platform: it is a plain volume of the application.");
            }
            $external = data_get($definition, 'external', false);
            $explicit = data_get($definition, 'name');
            if (is_array($external)) {
                $explicit = data_get($external, 'name', $explicit);
                $external = true;
            }
            if (! (bool) $external && ! filled($explicit)) {
                continue;
            }
            if ($this->containsUuid((string) ($explicit ?? $name)) || ((bool) $external && ! $this->narrowing)) {
                continue;
            }
            // Left by the parser of Coolify, which mounts its own volume of the resource instead.
            if (! $this->beforeParsing && ! in_array($name, $used, true)) {
                unset($volumes[$name]);

                continue;
            }
            unset($volumes[$name]['external']);
            $volumes[$name]['name'] = $this->scoped($name);
            $this->fixed((bool) $external
                ? "volume \"{$name}\" is external, which the platform does not offer: the application gets a volume of its own, \"{$this->scoped($name)}\" (empty on its first deployment)."
                : "volume \"{$name}\" is named \"{$explicit}\" in the Docker Compose file; on the platform it is named after the application, \"{$this->scoped($name)}\", and its data stays from one deployment to the next.");
        }

        return $volumes;
    }

    /**
     * @param  array<string, mixed>  $services
     * @return list<string>
     */
    private function namedVolumesUsed(array $services): array
    {
        $used = [];
        foreach ($services as $service) {
            foreach ((array) data_get($service, 'volumes', []) as $volume) {
                [$type, $source] = $this->mount($volume);
                if ($type === 'volume' && $source !== '') {
                    $used[] = $source;
                }
            }
        }

        return array_values(array_unique($used));
    }

    /** @return array{0: ?string, 1: string, 2: string, 3: string} type, source, target and mode of a mount */
    private function mount(mixed $volume): array
    {
        if (is_string($volume)) {
            $parsed = parseDockerVolumeString($volume);
            $source = (string) ($parsed['source'] ?? '');

            return [$this->looksLikePath($source) ? 'bind' : 'volume', $source, (string) ($parsed['target'] ?? ''), (string) ($parsed['mode'] ?? '')];
        }
        if (is_array($volume)) {
            return [(string) data_get($volume, 'type', 'volume'), (string) data_get($volume, 'source', ''), (string) data_get($volume, 'target', ''), data_get($volume, 'read_only') ? 'ro' : ''];
        }

        return [null, '', '', ''];
    }

    private function looksLikePath(string $source): bool
    {
        return str_starts_with($source, '/') || str_starts_with($source, '.') || str_starts_with($source, '~');
    }

    /**
     * @param  array<string, mixed>  $service
     * @param  list<string>  $serviceNames
     * @param  array<string, mixed>  $volumes  top-level volumes (a mount may add one)
     * @param  list<string>  $withoutAddresses
     * @return array<string, mixed>
     */
    private function service(string $name, array $service, array $serviceNames, array &$volumes, array $withoutAddresses, ?string $resourceNetwork): array
    {
        if (! $this->narrowing) {
            return $this->beforeParsing ? $service : $this->containerName($name, $service);
        }
        // Hardened before (the saved compose file of a service): its own slice stays.
        if (($service['cgroup_parent'] ?? null) === TenantLimits::sliceName($this->context->teamId)) {
            unset($service['cgroup_parent']);
        }
        foreach (TenantContainerPolicy::FORBIDDEN_SERVICE_KEYS as $key => $description) {
            $value = $service[$key] ?? null;
            if (array_key_exists($key, $service) && ! ($value === false || $value === null || $value === [] || $value === 'false')) {
                unset($service[$key]);
                $this->fixed("service \"{$name}\": {$description} is not available on the platform; the service runs without it.");
            }
        }
        foreach (array_keys($service) as $key) {
            $key = (string) $key;
            if (! str_starts_with($key, 'x-') && ! in_array($key, TenantContainerPolicy::ALLOWED_SERVICE_KEYS, true)) {
                unset($service[$key]);
                $this->fixed("service \"{$name}\": option \"{$key}\" is not supported on the platform and was left out.");
            }
        }
        $service = $this->namespaces($name, $service, $serviceNames, $resourceNetwork);
        $service = $this->privileges($name, $service);
        $service = $this->mounts($name, $service, $volumes);
        $service = $this->build($name, $service);
        $service = $this->envFiles($name, $service);
        if (array_key_exists('runtime', $service) && $service['runtime'] !== $this->runtime()) {
            $this->fixed("service \"{$name}\": the runtime \"{$service['runtime']}\" is not available; the platform runs it with its own.");
            unset($service['runtime']);
        }
        foreach (['post_start', 'pre_stop'] as $hookKey) {
            foreach ((array) data_get($service, $hookKey, []) as $index => $hook) {
                if (is_array($hook) && (bool) data_get($hook, 'privileged', false)) {
                    $service[$hookKey][$index]['privileged'] = false;
                    $this->fixed("service \"{$name}\": its {$hookKey} hook runs without privileges.");
                }
            }
        }
        if (! empty(data_get($service, 'deploy.resources.reservations.devices'))) {
            data_forget($service, 'deploy.resources.reservations.devices');
            $this->fixed("service \"{$name}\": devices (GPUs) are not available on the platform; the service runs without them.");
        }
        foreach ((array) data_get($service, 'networks', []) as $network => $settings) {
            if (is_string($network) && in_array($network, $withoutAddresses, true) && is_array($settings)) {
                unset($service['networks'][$network]['ipv4_address'], $service['networks'][$network]['ipv6_address']);
            }
        }
        if (! $this->beforeParsing) {
            $service = $this->containerName($name, $service);
        }

        return $this->labels($name, $service);
    }

    /**
     * Host namespaces and containers outside of the stack.
     *
     * @param  array<string, mixed>  $service
     * @param  list<string>  $serviceNames
     * @return array<string, mixed>
     */
    private function namespaces(string $name, array $service, array $serviceNames, ?string $resourceNetwork): array
    {
        $ofStack = fn (string $value) => str_starts_with($value, 'service:') && in_array(substr($value, 8), $serviceNames, true);
        if (array_key_exists('network_mode', $service) && ! is_null($service['network_mode'])) {
            $mode = (string) $service['network_mode'];
            if ($mode !== 'none' && ! $ofStack($mode)) {
                unset($service['network_mode']);
                if ($resourceNetwork !== null && ! array_key_exists('networks', $service)) {
                    $service['networks'] = [$resourceNetwork => null];
                }
                $this->fixed("service \"{$name}\": network_mode \"{$mode}\" is not available on the platform; it joins the network of the stack, where the other services reach it by its name (\"{$name}\").");
            }
        }
        foreach (['ipc', 'pid'] as $namespace) {
            if (! isset($service[$namespace])) {
                continue;
            }
            $value = (string) $service[$namespace];
            if (! in_array($value, ['private', 'shareable'], true) && ! $ofStack($value)) {
                unset($service[$namespace]);
                $this->fixed("service \"{$name}\": {$namespace} \"{$value}\" is not available on the platform; the service has its own.");
            }
        }
        if (isset($service['volumes_from'])) {
            $kept = array_values(array_filter((array) $service['volumes_from'], function ($source) use ($serviceNames) {
                $source = (string) $source;

                return ! str_starts_with($source, 'container:') && in_array(str($source)->before(':')->value(), $serviceNames, true);
            }));
            if (count($kept) !== count((array) $service['volumes_from'])) {
                $this->fixed("service \"{$name}\": volumes_from of containers outside of the stack were left out.");
            }
            if ($kept === []) {
                unset($service['volumes_from']);
            } else {
                $service['volumes_from'] = $kept;
            }
        }

        return $service;
    }

    /**
     * Capabilities, security options and sysctls the platform does not give.
     *
     * @param  array<string, mixed>  $service
     * @return array<string, mixed>
     */
    private function privileges(string $name, array $service): array
    {
        $allowed = array_map('strtoupper', (array) config('platform.container.cap_add', []));
        $filter = function (string $key, callable $keep, string $what) use (&$service, $name) {
            if (! isset($service[$key]) || ! is_array($service[$key])) {
                return;
            }
            $removed = [];
            foreach ($service[$key] as $index => $value) {
                if (! $keep($index, $value)) {
                    $removed[] = is_int($index) ? (string) $value : "{$index}={$value}";
                    unset($service[$key][$index]);
                }
            }
            if ($removed !== []) {
                $this->fixed("service \"{$name}\": {$what} ".implode(', ', $removed).(count($removed) > 1 ? ' are not available on the platform and were left out.' : ' is not available on the platform and was left out.'));
                if ($service[$key] === []) {
                    unset($service[$key]);
                } elseif (array_filter(array_keys($service[$key]), 'is_string') === []) {
                    $service[$key] = array_values($service[$key]);
                }
            }
        };
        $filter('cap_add', fn ($index, $capability) => in_array(strtoupper(str((string) $capability)->after('CAP_')->value()), $allowed, true), 'capability');
        $filter('security_opt', fn ($index, $option) => in_array(strtolower(str_replace(' ', '', (string) $option)), TenantContainerPolicy::ALLOWED_SECURITY_OPTIONS, true), 'security option');
        $filter('sysctls', function ($index, $value) {
            $sysctl = is_int($index) ? str((string) $value)->before('=')->value() : (string) $index;
            foreach (TenantContainerPolicy::NAMESPACED_SYSCTL_PREFIXES as $prefix) {
                if (str_starts_with($sysctl, $prefix)) {
                    return true;
                }
            }

            return false;
        }, 'sysctl');

        return $service;
    }

    /**
     * Mounts: the Docker socket goes, a path of the host outside of the resource becomes a volume
     * of the application (a file of the host goes: the image has its own), an undeclared volume
     * is declared.
     *
     * @param  array<string, mixed>  $service
     * @param  array<string, mixed>  $volumes
     * @return array<string, mixed>
     */
    private function mounts(string $name, array $service, array &$volumes): array
    {
        if (! isset($service['volumes']) || ! is_array($service['volumes'])) {
            return $service;
        }
        $mounts = [];
        foreach ($service['volumes'] as $volume) {
            [$type, $source, $target, $mode] = $this->mount($volume);
            if (! in_array($type, ['bind', 'volume'], true)) {
                // tmpfs, or not a definition (the policy says so).
                if (in_array($type, ['tmpfs', null], true)) {
                    $mounts[] = $volume;
                } else {
                    $this->fixed("service \"{$name}\": the mount of type \"{$type}\" ({$target}) is not available on the platform and was left out.");
                }

                continue;
            }
            // Variables keep their defaults (${DATA:-./data}); null when one has none. A mount
            // written with a variable is written again without it: what runs is what was checked.
            $resolved = $this->withDefaults($source);
            $interpolated = is_string($volume) && str_contains($volume, '$');
            if (str_contains($source, 'docker.sock') || str_contains((string) $resolved, 'docker.sock')) {
                $this->fixed("service \"{$name}\": the Docker socket ({$source}) is not available on the platform; the service runs without it.");

                continue;
            }
            if ($resolved !== null && ($type === 'bind' || $this->looksLikePath($resolved))) {
                if ($this->bindable($resolved)) {
                    $mounts[] = $resolved === $source && ! $interpolated ? $volume : $this->rebuild($volume, $resolved, $target, $mode, 'bind');

                    continue;
                }
            } elseif ($resolved !== null) {
                if ($resolved !== $source || $interpolated) {
                    $volume = $this->rebuild($volume, $resolved, $target, $mode, 'volume');
                }
                if (! $this->beforeParsing && $resolved !== '' && ! str_contains($resolved, '/') && ! array_key_exists($resolved, $volumes)) {
                    $volumes[$resolved] = ['name' => $this->scoped($resolved)];
                }
                $mounts[] = $volume;

                continue;
            }
            // A path of the server outside of the application, or one of a variable without a value.
            if ($this->isHostFile($resolved ?? $source, $target)) {
                $this->fixed("service \"{$name}\": the file {$source} of the server is not available on the platform; the container uses its own {$target}.");

                continue;
            }
            $slug = trim((string) preg_replace('/[^a-z0-9]+/', '-', strtolower($resolved ?? $source)), '-');
            $key = $this->scoped($slug === '' ? 'host' : "host-{$slug}");
            $volumes[$key] ??= ['name' => $key];
            $mounts[] = $this->rebuild($volume, $key, $target, $mode, 'volume');
            $this->fixed("service \"{$name}\": {$source} is a path of the server outside of the application, not available on the platform: {$target} is a volume of the application instead, \"{$key}\" (it starts with what the image has there and keeps its data from one deployment to the next).");
        }
        if ($mounts === []) {
            unset($service['volumes']);
        } else {
            $service['volumes'] = $mounts;
        }

        return $service;
    }

    /** $path with the defaults of its variables (${NAME:-default}); null when a variable has none. */
    private function withDefaults(string $path): ?string
    {
        $resolved = (string) preg_replace_callback('/\$\{[A-Za-z_][A-Za-z0-9_]*:?-([^}]*)\}/', fn (array $match) => $match[1], $path);

        return str_contains($resolved, '$') ? null : $resolved;
    }

    private function bindable(string $source): bool
    {
        $resolved = PathPolicy::resolve($source, $this->context->baseDirectory);

        return ! is_null($resolved) && PathPolicy::isWithin($resolved, $this->context->bindRoots);
    }

    private function isHostFile(string $source, string $target): bool
    {
        if (in_array(rtrim($source, '/'), self::HOST_FILES, true) || in_array(rtrim($target, '/'), self::HOST_FILES, true)) {
            return true;
        }
        foreach ([$source, $target] as $path) {
            $base = basename(rtrim($path, '/'));
            if ($base !== '' && ! str_starts_with($base, '.') && str_contains($base, '.')) {
                return true;
            }
        }

        return false;
    }

    /** The mount with another source (and type), in the form it had. */
    private function rebuild(mixed $volume, string $source, string $target, string $mode, string $type): mixed
    {
        if (is_array($volume)) {
            $volume['source'] = $source;
            $volume['type'] = $type;
            if ($type === 'volume') {
                unset($volume['bind']);
            }

            return $volume;
        }
        $mode = $type === 'volume' ? implode(',', array_intersect(explode(',', $mode), ['ro', 'rw'])) : $mode;

        return $source.':'.$target.($mode !== '' ? ':'.$mode : '');
    }

    /**
     * @param  array<string, mixed>  $service
     * @return array<string, mixed>
     */
    private function build(string $name, array $service): array
    {
        if (! isset($service['build']) || ! is_array($service['build'])) {
            return $service;
        }
        foreach (array_keys($service['build']) as $key) {
            $key = (string) $key;
            if (! str_starts_with($key, 'x-') && ! in_array($key, TenantContainerPolicy::ALLOWED_BUILD_KEYS, true)) {
                unset($service['build'][$key]);
                $this->fixed("service \"{$name}\": the build option \"{$key}\" is not available on the platform and was left out.");
            }
        }
        $network = $service['build']['network'] ?? null;
        if (! is_null($network) && ! in_array((string) $network, ['default', 'none'], true)) {
            unset($service['build']['network']);
            $this->fixed("service \"{$name}\": its build uses the network \"{$network}\", not available on the platform; it builds on the default network.");
        }
        foreach (['cache_from', 'cache_to'] as $cacheKey) {
            if (! isset($service['build'][$cacheKey])) {
                continue;
            }
            $kept = array_values(array_filter((array) $service['build'][$cacheKey], fn ($cache) => ! str_contains(strtolower((string) $cache), 'type=local')));
            if (count($kept) !== count((array) $service['build'][$cacheKey])) {
                $this->fixed("service \"{$name}\": local build caches ({$cacheKey}) are not available on the platform and were left out.");
            }
            if ($kept === []) {
                unset($service['build'][$cacheKey]);
            } else {
                $service['build'][$cacheKey] = $kept;
            }
        }

        return $service;
    }

    /**
     * @param  array<string, mixed>  $service
     * @return array<string, mixed>
     */
    private function envFiles(string $name, array $service): array
    {
        if (! isset($service['env_file'])) {
            return $service;
        }
        $kept = [];
        foreach ((array) $service['env_file'] as $envFile) {
            $path = is_array($envFile) ? (string) data_get($envFile, 'path', '') : (string) $envFile;
            $resolved = PathPolicy::resolve($path, $this->context->baseDirectory);
            $inside = ! str_contains($path, '$') && ! is_null($resolved)
                && PathPolicy::isWithin($resolved, str_starts_with($path, '/') ? $this->context->bindRoots : [$this->context->baseDirectory]);
            if ($inside) {
                $kept[] = $envFile;

                continue;
            }
            $this->fixed("service \"{$name}\": the env_file {$path} is outside of the project, not available on the platform, and was left out (set its variables in the application).");
        }
        if ($kept === []) {
            unset($service['env_file']);
        } else {
            $service['env_file'] = is_array($service['env_file']) ? $kept : $kept[0];
        }

        return $service;
    }

    private function runtime(): ?string
    {
        $runtime = $this->context->dedicatedNode ? config('platform.container.dedicated_runtime') : config('platform.container.runtime');

        return filled($runtime) ? (string) $runtime : null;
    }

    /**
     * Container names are shared by every customer of a server: one that is not of the resource
     * gets its UUID, and keeps its name on the networks of the stack, where the other services
     * may use it.
     *
     * @param  array<string, mixed>  $service
     * @return array<string, mixed>
     */
    private function containerName(string $name, array $service): array
    {
        if (! array_key_exists('container_name', $service) || $this->context->resourceUuid === '') {
            return $service;
        }
        $containerName = (string) $service['container_name'];
        if ($this->containsUuid($containerName) && ! str_contains($containerName, '$')) {
            return $service;
        }
        $original = trim((string) preg_replace('/[^A-Za-z0-9_.-]+/', '-', $containerName), '-');
        $service['container_name'] = ($original !== '' ? "{$original}-" : '').$this->context->resourceUuid;
        // Never the name of a container of the platform itself.
        $aliased = preg_match('/^[A-Za-z0-9][A-Za-z0-9_.-]*$/', $original) && ! str_starts_with(strtolower($original), 'coolify') && ! isset($service['network_mode']);
        if ($aliased) {
            $networks = $service['networks'] ?? ['default' => null];
            $withAliases = [];
            foreach ((array) $networks as $network => $settings) {
                [$network, $settings] = is_int($network) ? [(string) $settings, []] : [(string) $network, is_array($settings) ? $settings : []];
                $settings['aliases'] = array_values(array_unique([...(array) ($settings['aliases'] ?? []), $original]));
                $withAliases[$network] = $settings;
            }
            $service['networks'] = $withAliases;
        }
        $this->fixed("service \"{$name}\": container_name \"{$containerName}\" is \"{$service['container_name']}\" on the platform (container names are shared by every customer of a server)".($aliased ? "; the other services of the stack still reach it as \"{$original}\"." : '.'));

        return $service;
    }

    /**
     * Proxy labels the platform does not accept (domains that are not of the customer, routers of
     * other names...) go, each router, service or middleware whole: the platform routes the
     * domains of the application.
     *
     * @param  array<string, mixed>  $service
     * @return array<string, mixed>
     */
    private function labels(string $name, array $service): array
    {
        if (! isset($service['labels']) || ! is_array($service['labels'])) {
            return $service;
        }
        $policy = new LabelPolicy($this->context->resourceUuid, $this->context->allowedHosts, $this->context->allowedNetworks, $this->context->resourceIds);
        $groups = [];
        foreach ($service['labels'] as $index => $value) {
            [[$key]] = LabelPolicy::toPairs([$index => $value]);
            $lower = strtolower($key);
            $group = match (true) {
                (bool) preg_match('/^traefik\.(\w+)\.(routers|services|middlewares)\.([^.]+)\./', $lower, $match) => "traefik {$match[2]} {$match[3]}",
                (bool) preg_match('/^(caddy(_\d+)?)(\.|$)/', $lower, $match) => $match[1],
                default => $lower,
            };
            $groups[$group][$index] = $value;
        }
        $removed = [];
        foreach ($groups as $group => $labels) {
            $violations = $policy->check($labels)['violations'];
            if ($violations === []) {
                continue;
            }
            foreach (array_keys($labels) as $index) {
                unset($service['labels'][$index]);
            }
            $removed[] = "{$group} ({$violations[0]})";
        }
        if ($removed !== []) {
            if (array_filter(array_keys($service['labels']), 'is_string') === []) {
                $service['labels'] = array_values($service['labels']);
            }
            $this->fixed("service \"{$name}\": labels of a proxy that the platform does not accept were left out: ".implode('; ', $removed).'. The platform routes the domains set in the application.');
        }

        return $service;
    }
}
