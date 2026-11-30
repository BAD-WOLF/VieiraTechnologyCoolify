<?php

use App\Exceptions\PlatformPolicyViolation;
use App\Services\Platform\ComposeRepair;
use App\Services\Platform\HardeningContext;
use App\Services\Platform\TenantContainerPolicy;

function platformContext(array $overrides = []): HardeningContext
{
    $values = array_merge([
        'teamId' => 42,
        'plan' => 'pro',
        'resourceUuid' => 'abc123uuid',
        'resourceKind' => 'service',
        'baseDirectory' => '/data/coolify/services/abc123uuid',
        'bindRoots' => ['/data/coolify/services/abc123uuid'],
        'allowedNetworks' => ['tenant-42', 'abc123uuid'],
        'allowedHosts' => ['app.example.com', 'abc123uuid.apps.example.com'],
        'maxCpus' => 2.0,
        'maxMemoryMb' => 4096,
        'defaultCpus' => 0.5,
        'defaultMemoryMb' => 512,
        'pidsLimit' => 512,
        'resourceIds' => ['coolify.serviceid' => 7],
    ], $overrides);

    return new HardeningContext(...$values);
}

function hardenCompose(array $compose, array $context = []): array
{
    return (new TenantContainerPolicy(platformContext($context)))->apply($compose);
}

function violationsFor(array $compose, array $context = []): array
{
    try {
        hardenCompose($compose, $context);
    } catch (PlatformPolicyViolation $e) {
        return $e->violations;
    }

    return [];
}

beforeEach(function () {
    config([
        'platform.container.cap_add' => ['CHOWN', 'DAC_OVERRIDE', 'FOWNER', 'FSETID', 'KILL', 'SETGID', 'SETUID', 'NET_BIND_SERVICE'],
        'platform.container.oom_score_adj' => 500,
        'platform.container.runtime' => null,
        'platform.container.enforce_storage_opt' => false,
    ]);
});

it('hardens a regular service with limits, dropped capabilities and tenant labels', function () {
    $result = hardenCompose([
        'services' => [
            'web' => [
                'image' => 'nginx:alpine',
                'container_name' => 'web-abc123uuid',
                'volumes' => ['./data:/usr/share/nginx/html', 'abc123uuid_cache:/cache'],
                'networks' => ['abc123uuid'],
                'labels' => ['coolify.managed=true'],
            ],
        ],
        'volumes' => ['abc123uuid_cache' => ['name' => 'abc123uuid_cache']],
        'networks' => ['abc123uuid' => ['name' => 'abc123uuid', 'external' => true]],
    ]);

    $web = $result['compose']['services']['web'];
    expect($web['cap_drop'])->toBe(['ALL'])
        ->and($web['cap_add'])->toContain('CHOWN')->not->toContain('NET_RAW')
        ->and($web['security_opt'])->toBe(['no-new-privileges:true'])
        ->and($web['mem_limit'])->toBe('512m')
        ->and($web['memswap_limit'])->toBe('512m')
        ->and($web['cpus'])->toBe(0.5)
        ->and($web['pids_limit'])->toBe(512)
        ->and($web['oom_score_adj'])->toBe(500)
        ->and($web['logging']['driver'])->toBe('json-file')
        ->and($web['labels'])->toContain('tenant_id=42')
        ->and($web['labels'])->toContain('coolify.tenantId=42');
    expect($result['cpus'])->toBe(0.5)
        ->and($result['memory_mb'])->toBe(512)
        ->and($result['containers'])->toBe(1);
});

it('clamps requested limits to the plan and counts replicas', function () {
    $result = hardenCompose([
        'services' => [
            'worker' => [
                'image' => 'busybox',
                'mem_limit' => '16g',
                'cpus' => 8,
                'pids_limit' => 100000,
                'deploy' => ['replicas' => 2, 'resources' => ['limits' => ['memory' => '16g']]],
            ],
        ],
    ]);

    $worker = $result['compose']['services']['worker'];
    expect($worker['mem_limit'])->toBe('4096m')
        ->and($worker['cpus'])->toBe(2.0)
        ->and($worker['pids_limit'])->toBe(512)
        ->and(data_get($worker, 'deploy.resources'))->toBeNull();
    expect($result['containers'])->toBe(2)
        ->and($result['memory_mb'])->toBe(8192);
});

/** The notices of the automatic fixes of a hardened compose file, in one line. */
function fixesOf(array $result): string
{
    return implode(' | ', array_filter($result['notices'], fn (string $notice) => str_starts_with($notice, 'Fixed automatically: ')));
}

/** Sources of the bind mounts of a hardened service. */
function hardenedBindSources(array $service): array
{
    return collect((array) ($service['volumes'] ?? []))->map(function ($volume) {
        if (is_array($volume)) {
            return ($volume['type'] ?? 'volume') === 'bind' ? (string) $volume['source'] : null;
        }
        $source = (string) parseDockerVolumeString($volume)['source'];

        return str_starts_with($source, '/') || str_starts_with($source, '.') ? $source : null;
    })->filter()->values()->all();
}

it('leaves out what could escape the sandbox, and says so', function (array $service, string $notice, Closure $confined) {
    $result = hardenCompose(['services' => ['app' => array_merge(['image' => 'alpine'], $service)]]);
    $app = $result['compose']['services']['app'];

    expect(fixesOf($result))->toContain($notice)
        ->and($confined($app, $result['compose']))->toBeTrue()
        // What runs is hardened as any other service.
        ->and($app['cap_drop'])->toBe(['ALL'])
        ->and($app['security_opt'])->toBe(['no-new-privileges:true'])
        ->and($app)->not->toHaveKeys(['privileged', 'devices', 'pid', 'ipc', 'userns_mode', 'uts', 'cgroup', 'gpus', 'use_api_socket', 'provider'])
        ->and(collect(hardenedBindSources($app))->every(fn (string $source) => str_starts_with($source, '/data/coolify/services/abc123uuid')))->toBeTrue();
})->with([
    'privileged' => [['privileged' => true], 'privileged mode is not available', fn ($app) => ! isset($app['privileged'])],
    'host network' => [['network_mode' => 'host'], 'network_mode "host" is not available', fn ($app) => ! isset($app['network_mode'])],
    'other container network' => [['network_mode' => 'container:victim'], 'network_mode "container:victim"', fn ($app) => ! isset($app['network_mode'])],
    'host pid' => [['pid' => 'host'], 'pid "host"', fn ($app) => ! isset($app['pid'])],
    'host ipc' => [['ipc' => 'host'], 'ipc "host"', fn ($app) => ! isset($app['ipc'])],
    'sys admin' => [['cap_add' => ['SYS_ADMIN']], 'capability SYS_ADMIN is not available', fn ($app) => ! in_array('SYS_ADMIN', $app['cap_add'], true)],
    'net raw' => [['cap_add' => ['NET_RAW', 'CHOWN']], 'capability NET_RAW is not available', fn ($app) => ! in_array('NET_RAW', $app['cap_add'], true)],
    'devices' => [['devices' => ['/dev/kvm:/dev/kvm']], 'host devices', fn ($app) => ! isset($app['devices'])],
    'docker socket' => [['volumes' => ['/var/run/docker.sock:/var/run/docker.sock']], 'Docker socket', fn ($app) => ! str_contains(json_encode($app['volumes'] ?? []), 'docker.sock')],
    'host root' => [['volumes' => ['/:/host']], '/ is a path of the server outside of the application', fn ($app, $compose) => ($app['volumes'] ?? []) === ['abc123uuid_host:/host'] && $compose['volumes']['abc123uuid_host'] === ['name' => 'abc123uuid_host']],
    'host etc' => [['volumes' => ['/etc:/etc:ro']], '/etc is a path of the server', fn ($app) => ($app['volumes'] ?? []) === ['abc123uuid_host-etc:/etc:ro']],
    'path traversal' => [['volumes' => ['./../other-tenant:/data']], 'path of the server outside of the application', fn ($app) => hardenedBindSources($app) === [] && $app['volumes'] === ['abc123uuid_host-other-tenant:/data']],
    'absolute traversal' => [['volumes' => ['/data/coolify/services/abc123uuid/../victim:/data']], 'path of the server outside', fn ($app) => hardenedBindSources($app) === []],
    'variable bind' => [['volumes' => ['${HOST_DIR}:/data']], '${HOST_DIR} is a path of the server', fn ($app) => ($app['volumes'] ?? []) === ['abc123uuid_host-host-dir:/data']],
    'long syntax bind' => [['volumes' => [['type' => 'bind', 'source' => '/root', 'target' => '/r']]], '/root is a path of the server', fn ($app) => $app['volumes'] === [['type' => 'volume', 'source' => 'abc123uuid_host-root', 'target' => '/r']]],
    'clock of the host' => [['volumes' => ['/etc/localtime:/etc/localtime:ro']], 'the file /etc/localtime of the server is not available', fn ($app) => ! isset($app['volumes'])],
    'file of the host' => [['volumes' => ['/srv/app/config.yml:/app/config.yml']], 'the file /srv/app/config.yml of the server', fn ($app) => ! isset($app['volumes'])],
    'seccomp off' => [['security_opt' => ['seccomp=unconfined']], 'security option seccomp=unconfined', fn ($app) => $app['security_opt'] === ['no-new-privileges:true']],
    'apparmor off' => [['security_opt' => ['apparmor:unconfined', 'no-new-privileges']], 'security option apparmor:unconfined', fn ($app) => $app['security_opt'] === ['no-new-privileges:true']],
    'kernel sysctl' => [['sysctls' => ['kernel.panic' => 1, 'net.core.somaxconn' => 1024]], 'sysctl kernel.panic=1 is not available', fn ($app) => $app['sysctls'] === ['net.core.somaxconn' => 1024]],
    'kernel sysctl only' => [['sysctls' => ['vm.max_map_count=262144']], 'sysctl vm.max_map_count=262144', fn ($app) => ! isset($app['sysctls'])],
    'api socket' => [['use_api_socket' => true], 'the Docker API socket is not available', fn ($app) => ! isset($app['use_api_socket'])],
    'provider service' => [['provider' => ['type' => 'model']], 'provider services', fn ($app) => ! isset($app['provider'])],
    'unknown option' => [['some_future_option' => true], 'option "some_future_option" is not supported', fn ($app) => ! isset($app['some_future_option'])],
    'gpus' => [['gpus' => 'all'], 'GPUs', fn ($app) => ! isset($app['gpus'])],
    'userns host' => [['userns_mode' => 'host'], 'host user namespace', fn ($app) => ! isset($app['userns_mode'])],
    'cgroup parent' => [['cgroup_parent' => 'system.slice'], 'custom cgroup parent', fn ($app) => ($app['cgroup_parent'] ?? null) !== 'system.slice'],
    'foreign volumes_from' => [['volumes_from' => ['container:victim']], 'volumes_from of containers outside of the stack', fn ($app) => ! isset($app['volumes_from'])],
    'custom runtime' => [['runtime' => 'runc'], 'the runtime "runc" is not available', fn ($app) => ! isset($app['runtime'])],
    'build host network' => [['build' => ['context' => '.', 'network' => 'host']], 'its build uses the network "host"', fn ($app) => ! isset($app['build']['network'])],
    'build privileged' => [['build' => ['context' => '.', 'privileged' => true]], 'the build option "privileged"', fn ($app) => ! isset($app['build']['privileged'])],
    'build ssh' => [['build' => ['context' => '.', 'ssh' => ['default']]], 'the build option "ssh"', fn ($app) => ! isset($app['build']['ssh'])],
    'local build cache' => [['build' => ['context' => '.', 'cache_from' => ['type=local,src=/var/lib/docker', 'type=registry,ref=acme/app']]], 'local build caches (cache_from)', fn ($app) => $app['build']['cache_from'] === ['type=registry,ref=acme/app']],
    'env file from host' => [['env_file' => ['/root/.env']], 'the env_file /root/.env is outside of the project', fn ($app) => ! isset($app['env_file'])],
    'env file traversal' => [['env_file' => ['../../.env', '.env']], 'the env_file ../../.env', fn ($app) => $app['env_file'] === ['.env']],
    'env file from a variable' => [['env_file' => [['path' => '${ENV_FILE}']]], 'the env_file ${ENV_FILE}', fn ($app) => ! isset($app['env_file'])],
    'foreign container name' => [['container_name' => 'coolify-proxy'], 'container_name "coolify-proxy" is "coolify-proxy-abc123uuid"', fn ($app) => $app['container_name'] === 'coolify-proxy-abc123uuid' && ! str_contains(json_encode($app['networks'] ?? []), 'aliases')],
    'gpu reservation' => [['deploy' => ['resources' => ['reservations' => ['devices' => [['capabilities' => ['gpu']]]]]]], 'devices (GPUs)', fn ($app) => data_get($app, 'deploy.resources.reservations.devices') === null],
    'privileged hook' => [['post_start' => [['command' => 'id', 'privileged' => true]]], 'its post_start hook runs without privileges', fn ($app) => $app['post_start'][0]['privileged'] === false],
    'unknown volume type' => [['volumes' => [['type' => 'npipe', 'source' => 'pipe', 'target' => '/pipe']]], 'the mount of type "npipe"', fn ($app) => ! isset($app['volumes'])],
    'undeclared named volume' => [['volumes' => ['shared-data:/data']], '', fn ($app, $compose) => $compose['volumes']['shared-data'] === ['name' => 'abc123uuid_shared-data']],
    'proxy label for a foreign domain' => [['labels' => ['traefik.enable=true', 'traefik.http.routers.https-0-abc123uuid.rule=Host(`victim.com`)', 'traefik.http.routers.https-0-abc123uuid.entrypoints=https']], 'Domain "victim.com" is not one of your domains', fn ($app) => ! str_contains(implode(' ', $app['labels']), 'victim.com') && ! str_contains(implode(' ', $app['labels']), 'https-0-abc123uuid.entrypoints')],
]);

it('keeps a name of the stack for a container named by the user, on its networks', function () {
    $result = hardenCompose(['services' => [
        'db' => ['image' => 'postgres', 'container_name' => 'streamvibe_psql_database', 'networks' => ['site']],
        'app' => ['image' => 'alpine', 'container_name' => 'app_${ENV}'],
    ], 'networks' => ['site' => null]]);

    expect($result['compose']['services']['db']['container_name'])->toBe('streamvibe_psql_database-abc123uuid')
        ->and($result['compose']['services']['db']['networks'])->toBe(['site' => ['aliases' => ['streamvibe_psql_database']]])
        ->and($result['compose']['services']['app']['container_name'])->toBe('app_-ENV-abc123uuid')
        ->and($result['compose']['services']['app']['networks'])->toBe(['default' => ['aliases' => ['app_-ENV']]]);
});

it('puts a service that wanted the network of the host on the network of the resource', function () {
    $result = hardenCompose(['services' => [
        'web' => ['image' => 'nginx', 'networks' => ['abc123uuid']],
        'agent' => ['image' => 'agent', 'network_mode' => 'host'],
    ], 'networks' => ['abc123uuid' => ['name' => 'abc123uuid', 'external' => true]]]);

    expect($result['compose']['services']['agent'])->not->toHaveKey('network_mode')
        ->and($result['compose']['services']['agent']['networks'])->toBe(['abc123uuid' => null]);
});

it('resolves the variables of a path with their defaults before checking it', function () {
    $result = hardenCompose(['services' => ['app' => ['image' => 'alpine', 'volumes' => [
        '${DATA:-/data/coolify/services/abc123uuid/data}:/data',
        '${CACHE:-/var/cache/app}:/cache',
    ]]]]);

    // Written without the variable, which Docker Compose would read again from the variables of the application.
    expect($result['compose']['services']['app']['volumes'])->toBe(['/data/coolify/services/abc123uuid/data:/data', 'abc123uuid_host-var-cache-app:/cache'])
        ->and(fixesOf($result))->toContain('/var/cache/app is a path of the server');
});

it('still refuses what it can not make acceptable', function (array $service, string $expected) {
    $violations = violationsFor(['services' => ['app' => array_merge(['image' => 'alpine'], $service)]]);

    expect(implode(' | ', $violations))->toContain($expected);
})->with([
    'build from host root' => [['build' => ['context' => '/']], 'build context'],
    'network from a variable' => [['networks' => ['${NETWORK}']], 'network names can not use variables'],
    'volume that is not a definition' => [['volumes' => [42]], 'invalid volume definition'],
    'build that is not a definition' => [['build' => 42], 'invalid build definition'],
    'build context from a variable' => [['build' => ['context' => '${CONTEXT}']], 'build context can not use variables'],
    'Dockerfile outside of the context' => [['build' => ['context' => '.', 'dockerfile' => '../../Dockerfile']], 'the Dockerfile must be a path inside the build context'],
    'absolute Dockerfile' => [['build' => ['context' => '.', 'dockerfile' => '/etc/Dockerfile']], 'the Dockerfile must be a path inside the build context'],
    'additional build context on the host' => [['build' => ['context' => '.', 'additional_contexts' => ['root' => '/']]], 'additional context root "/" must stay inside the project'],
    'extends of another file' => [['extends' => ['file' => 'common.yml', 'service' => 'base']], 'extends a service of another file (common.yml)'],
    'extends of a service that is not there' => [['extends' => 'base'], 'extends "base", which is not a service of this Docker Compose file'],
]);

it('accepts a service that extends another of the same file', function () {
    $result = hardenCompose(['services' => [
        'base' => ['image' => 'php:8.3-fpm', 'environment' => ['APP_ENV' => 'prod']],
        'worker' => ['extends' => ['service' => 'base'], 'command' => 'php worker.php'],
        'cron' => ['extends' => 'base', 'command' => 'crond -f'],
    ]]);

    expect($result['compose']['services']['worker']['extends'])->toBe(['service' => 'base'])
        ->and($result['compose']['services']['cron']['cap_drop'])->toBe(['ALL']);
});

it('scopes the networks and volumes of the stack to the resource, and leaves out foreign ones', function (array $compose, string $notice, Closure $scoped) {
    $result = hardenCompose(array_merge(['services' => ['app' => ['image' => 'alpine']]], $compose));

    expect(fixesOf($result))->toContain($notice)
        ->and($scoped($result['compose']))->toBeTrue();
})->with([
    'coolify network' => [['networks' => ['coolify' => ['external' => true]]], 'network "coolify" is external and is not one of yours', fn ($compose) => $compose['networks']['coolify'] === ['name' => 'abc123uuid_coolify']],
    'other tenant network' => [['networks' => ['net' => ['external' => true, 'name' => 'tenant-7']]], 'network "tenant-7" is external', fn ($compose) => $compose['networks']['net'] === ['name' => 'abc123uuid_net']],
    'external network named inside external' => [['networks' => ['net' => ['external' => ['name' => 'tenant-7']]]], 'network "tenant-7" is external', fn ($compose) => $compose['networks']['net'] === ['name' => 'abc123uuid_net']],
    'named network' => [['networks' => ['streamvibe' => ['name' => 'streamvibe_network']]], 'network "streamvibe" is named "streamvibe_network"', fn ($compose) => $compose['networks']['streamvibe'] === ['name' => 'abc123uuid_streamvibe']],
    'macvlan' => [['networks' => ['lan' => ['driver' => 'macvlan', 'driver_opts' => ['parent' => 'eth0']]]], 'uses the driver "macvlan"', fn ($compose) => $compose['networks']['lan'] === []],
    'ipam subnet' => [['networks' => ['own' => ['ipam' => ['config' => [['subnet' => '10.0.0.0/16']]]]], 'services' => ['app' => ['image' => 'alpine', 'networks' => ['own' => ['ipv4_address' => '10.0.0.5']]]]], 'its addresses (ipam)', fn ($compose) => $compose['networks']['own'] === [] && $compose['services']['app']['networks']['own'] === []],
    'bind volume driver' => [['volumes' => ['data' => ['driver_opts' => ['type' => 'none', 'o' => 'bind', 'device' => '/']]]], 'its driver options (a path of the host', fn ($compose) => $compose['volumes']['data'] === []],
    'nfs volume driver' => [['volumes' => ['data' => ['driver' => 'nfs']]], 'uses the driver "nfs"', fn ($compose) => $compose['volumes']['data'] === []],
    'declared volume with a foreign name' => [['services' => ['app' => ['image' => 'alpine', 'volumes' => ['data:/data']]], 'volumes' => ['data' => ['name' => 'victim-data']]], 'volume "data" is named "victim-data"', fn ($compose) => $compose['volumes']['data'] === ['name' => 'abc123uuid_data']],
    'external volume in use' => [['services' => ['app' => ['image' => 'alpine', 'volumes' => ['data:/data']]], 'volumes' => ['data' => ['external' => ['name' => 'victim-data']]]], 'volume "data" is external', fn ($compose) => $compose['volumes']['data'] === ['name' => 'abc123uuid_data']],
]);

it('drops a foreign volume no service mounts, as the parser leaves it', function () {
    $result = hardenCompose([
        'services' => ['db' => ['image' => 'postgres', 'volumes' => ['abc123uuid_database-volume:/var/lib/postgresql/data']]],
        'volumes' => [
            'database_volume' => ['name' => 'streamvibe_database_volume'],
            'abc123uuid_database-volume' => ['name' => 'abc123uuid_database-volume'],
            'victim' => ['external' => true, 'name' => 'postgres-data-victim'],
        ],
    ]);

    expect(array_keys($result['compose']['volumes']))->toBe(['abc123uuid_database-volume'])
        ->and(fixesOf($result))->toBe('');
});

it('accepts bind mounts inside the resource directory and own networks', function () {
    $result = hardenCompose([
        'services' => [
            'db' => [
                'image' => 'postgres:16',
                'volumes' => [
                    '/data/coolify/services/abc123uuid/init:/docker-entrypoint-initdb.d',
                    ['type' => 'bind', 'source' => './conf', 'target' => '/etc/conf', 'read_only' => true],
                    ['type' => 'tmpfs', 'target' => '/tmp'],
                ],
                'networks' => ['tenant-42' => null, 'internal' => null],
                'network_mode' => null,
            ],
            'sidecar' => ['image' => 'alpine', 'network_mode' => 'service:db'],
        ],
        'networks' => [
            'tenant-42' => ['external' => true],
            'internal' => ['internal' => true],
        ],
    ]);

    expect($result['containers'])->toBe(2);
});

it('escapes compose interpolation in labels so tenant variables can not change proxy rules', function () {
    $result = hardenCompose([
        'services' => [
            'web' => [
                'image' => 'nginx',
                'labels' => [
                    'traefik.http.middlewares.0-abc123uuid-to-www.redirectregex.replacement=${1}://www.${2}',
                ],
            ],
        ],
    ]);

    expect($result['compose']['services']['web']['labels'])
        ->toContain('traefik.http.middlewares.0-abc123uuid-to-www.redirectregex.replacement=$${1}://www.$${2}');
});

it('exposes the container ports instead of publishing host ports', function () {
    $result = hardenCompose(['services' => [
        'web' => ['image' => 'nginx', 'ports' => ['8000:80', '127.0.0.1:8443:443/tcp', '5353:53/udp', '9000-9002:9000-9002'], 'expose' => ['3000']],
        'api' => ['image' => 'api', 'ports' => [['target' => 8080, 'published' => 18080, 'protocol' => 'tcp'], '${PORT}:${PORT}']],
        'plain' => ['image' => 'plain', 'ports' => [80]],
    ]]);

    expect($result['compose']['services']['web'])->not->toHaveKey('ports')
        ->and($result['compose']['services']['web']['expose'])->toBe(['3000', '80', '443', '53/udp', '9000-9002'])
        ->and($result['compose']['services']['api']['expose'])->toBe(['8080'])
        ->and($result['compose']['services']['plain']['expose'])->toBe(['80'])
        ->and($result['notices'])->toHaveCount(3)
        ->and($result['notices'][0])->toContain('host ports (8000:80, 127.0.0.1:8443:443/tcp, 5353:53/udp, 9000-9002:9000-9002) are not published');
});

it('pins the proxy to the network of the resource for routed services with more networks', function () {
    $compose = [
        'services' => [
            'web' => [
                'image' => 'nginx:alpine',
                'networks' => ['site', 'abc123uuid'],
                'labels' => ['traefik.enable=true', 'traefik.http.routers.http-0-abc123uuid-web.rule=Host(`app.example.com`)'],
            ],
            'worker' => ['image' => 'busybox', 'networks' => ['site', 'abc123uuid']],
            'pinned' => [
                'image' => 'nginx:alpine',
                'networks' => ['site' => null, 'tenant-42' => null],
                'labels' => ['traefik.enable' => 'true', 'traefik.docker.network' => 'tenant-42'],
            ],
        ],
        'networks' => [
            'site' => null,
            'abc123uuid' => ['name' => 'abc123uuid', 'external' => true],
            'tenant-42' => ['name' => 'tenant-42', 'external' => true],
        ],
    ];
    $networkLabels = fn (array $services, string $service) => array_values(array_filter($services[$service]['labels'], fn ($label) => str_starts_with($label, 'traefik.docker.network=')));
    $services = hardenCompose($compose)['compose']['services'];

    expect($networkLabels($services, 'web'))->toBe(['traefik.docker.network=abc123uuid'])
        ->and($networkLabels($services, 'worker'))->toBe([])
        ->and($networkLabels($services, 'pinned'))->toBe(['traefik.docker.network=tenant-42']);

    // A preview joins the network of its pull request.
    $compose['services']['web']['networks'] = ['site', 'abc123uuid-7'];
    $compose['networks']['abc123uuid-7'] = ['name' => 'abc123uuid-7', 'external' => true];
    $services = hardenCompose($compose, ['allowedNetworks' => ['tenant-42', 'abc123uuid', 'abc123uuid-7']])['compose']['services'];
    expect($networkLabels($services, 'web'))->toBe(['traefik.docker.network=abc123uuid-7']);
});

it('refuses a plan without CPU or memory', function () {
    $violations = violationsFor(['services' => ['app' => ['image' => 'alpine']]], ['maxCpus' => 0.0, 'maxMemoryMb' => 0, 'defaultCpus' => 0.0, 'defaultMemoryMb' => 0]);

    expect(implode(' ', $violations))->toContain('does not include CPU/memory');
});

it('parses memory units', function () {
    $policy = new TenantContainerPolicy(platformContext());

    expect($policy->memoryToMb('512m'))->toBe(512)
        ->and($policy->memoryToMb('1g'))->toBe(1024)
        ->and($policy->memoryToMb('1.5GB'))->toBe(1536)
        ->and($policy->memoryToMb(1073741824))->toBe(1024)
        ->and($policy->memoryToMb('0'))->toBe(0)
        ->and($policy->memoryToMb('garbage'))->toBe(0);
});

it('still refuses top-level definitions it can not make acceptable', function (array $compose, string $expected) {
    $violations = violationsFor(array_merge(['services' => ['app' => ['image' => 'alpine']]], $compose));

    expect(implode(' | ', $violations))->toContain($expected);
})->with([
    'include' => [['include' => ['/etc/compose.yml']], 'Top-level compose key "include"'],
    'host secret' => [['secrets' => ['key' => ['file' => '/root/.ssh/id_rsa']]], 'outside of this resource'],
    'host config' => [['configs' => ['cfg' => ['file' => '/etc/shadow']]], 'outside of this resource'],
    'external config' => [['configs' => ['cfg' => ['external' => true]]], 'External or driver based configs ("cfg") are not allowed.'],
    'secret from a driver' => [['secrets' => ['key' => ['driver' => 'vault']]], 'External or driver based secrets ("key") are not allowed.'],
    'service that is not a definition' => [['services' => ['app' => 'alpine']], 'Service "app" is not a valid definition.'],
]);

it('accepts extension keys, disabled options, remote builds and keeps only a coherent memory reservation', function () {
    $services = hardenCompose(['services' => [
        'web' => [
            'image' => 'nginx', 'x-coolify' => ['note' => 'mine'],
            'privileged' => false, 'devices' => [], 'gpus' => null, 'oom_kill_disable' => 'false',
            'mem_limit' => '1g', 'mem_reservation' => '8g',
            'build' => ['context' => 'https://github.com/acme/web.git#main', 'additional_contexts' => [
                'base' => 'docker-image://alpine:3', 'deps' => 'service:worker', 'assets' => './assets',
            ]],
        ],
        'worker' => ['image' => 'busybox', 'mem_limit' => '1g', 'mem_reservation' => '256m', 'build' => 'git@github.com:acme/worker.git'],
    ]])['compose']['services'];

    expect($services['web'])->not->toHaveKeys(['privileged', 'devices', 'gpus', 'oom_kill_disable', 'mem_reservation'])
        ->and($services['web']['x-coolify'])->toBe(['note' => 'mine'])
        ->and($services['web']['mem_limit'])->toBe('1024m')
        ->and($services['worker']['mem_reservation'])->toBe('256m');
});

it('keeps the log drain of the platform and bounds every other logging driver', function () {
    $services = hardenCompose(['services' => [
        'drained' => ['image' => 'nginx', 'logging' => generate_fluentd_configuration()],
        'elsewhere' => ['image' => 'nginx', 'logging' => ['driver' => 'fluentd', 'options' => ['fluentd-address' => 'tcp://10.0.0.5:24224']]],
        'syslog' => ['image' => 'nginx', 'logging' => ['driver' => 'syslog', 'options' => ['syslog-address' => 'udp://10.0.0.5:514']]],
    ]])['compose']['services'];

    expect($services['drained']['logging'])->toBe(generate_fluentd_configuration())
        ->and($services['elsewhere']['logging']['driver'])->toBe('json-file')
        ->and($services['syslog']['logging'])->toBe(['driver' => 'json-file', 'options' => ['max-size' => '10m', 'max-file' => '3']]);
});

it('drops host ports it can not read, and pins the proxy only to a network of the resource', function () {
    $result = hardenCompose(['services' => [
        'web' => ['image' => 'nginx', 'ports' => [['target' => '${PORT}'], null]],
        'site' => ['image' => 'nginx', 'networks' => ['site'], 'labels' => ['traefik.enable=true']],
    ], 'networks' => ['site' => null]]);

    expect($result['compose']['services']['web'])->not->toHaveKeys(['ports', 'expose'])
        ->and($result['notices'])->toHaveCount(1)
        ->and(collect($result['compose']['services']['site']['labels'])->filter(fn ($label) => str_starts_with($label, 'traefik.docker.network=')))->toHaveCount(0);
});

it('parses memory units up to terabytes', function () {
    $policy = new TenantContainerPolicy(platformContext());

    expect($policy->memoryToMb('1t'))->toBe(1048576)
        ->and($policy->memoryToMb('2048k'))->toBe(2)
        ->and($policy->memoryToMb('1048576b'))->toBe(1);
});

it('keeps the container names of the file as names of the services, only on the networks of the stack', function () {
    $raw = ['services' => [
        'db' => ['image' => 'postgres', 'container_name' => 'app_db'],
        'api' => ['image' => 'api', 'container_name' => 'api'],
        'proxy' => ['image' => 'nginx', 'container_name' => 'coolify-proxy'],
        'agent' => ['image' => 'agent', 'container_name' => 'agent_x', 'network_mode' => 'service:db'],
        'odd' => ['image' => 'odd', 'container_name' => 'odd name!'],
    ]];
    $parsed = [
        'services' => [
            'db-pr-7' => ['container_name' => 'db-pr-7-abc123uuid', 'networks' => ['site-pr-7', 'abc123uuid-7', 'tenant-42']],
            'api-pr-7' => ['container_name' => 'api-pr-7-abc123uuid', 'networks' => ['abc123uuid-7' => null]],
            'proxy-pr-7' => ['container_name' => 'proxy-pr-7-abc123uuid', 'networks' => ['abc123uuid-7' => null]],
            'agent-pr-7' => ['container_name' => 'agent-pr-7-abc123uuid', 'network_mode' => 'service:db-pr-7'],
            'odd-pr-7' => ['container_name' => 'odd-pr-7-abc123uuid', 'networks' => ['abc123uuid-7' => null]],
        ],
        'networks' => [
            'site-pr-7' => null,
            'abc123uuid-7' => ['name' => 'abc123uuid-7', 'external' => true],
            'tenant-42' => ['name' => 'tenant-42', 'external' => true],
        ],
    ];

    [$kept, $notices] = ComposeRepair::keepContainerNames($raw, $parsed, 'abc123uuid', 7);

    // Never on the network of the tenant, which its other stacks share.
    expect($kept['services']['db-pr-7']['networks'])->toBe([
        'site-pr-7' => ['aliases' => ['app_db']], 'abc123uuid-7' => ['aliases' => ['app_db']], 'tenant-42' => null,
    ])
        ->and($kept['services']['api-pr-7']['networks'])->toBe(['abc123uuid-7' => ['aliases' => ['api']]])
        // The name of a container of the platform, a service on the network of another and a name Docker does not take stay as they were.
        ->and($kept['services']['proxy-pr-7'])->toBe($parsed['services']['proxy-pr-7'])
        ->and($kept['services']['agent-pr-7'])->toBe($parsed['services']['agent-pr-7'])
        ->and($kept['services']['odd-pr-7'])->toBe($parsed['services']['odd-pr-7'])
        ->and($notices)->toHaveCount(2)
        ->and($notices[0])->toContain('service "db-pr-7": its container_name "app_db" stays a name of the service');
});

it('keeps nothing when the file names no container or the parser kept the name', function () {
    $parsed = ['services' => ['web' => ['container_name' => 'web', 'networks' => ['abc123uuid' => null]]], 'networks' => ['abc123uuid' => ['name' => 'abc123uuid', 'external' => true]]];

    expect(ComposeRepair::keepContainerNames(['services' => ['web' => ['image' => 'nginx', 'container_name' => 'web']]], $parsed, 'abc123uuid'))->toBe([$parsed, []])
        ->and(ComposeRepair::keepContainerNames([], $parsed, 'abc123uuid'))->toBe([$parsed, []]);
});
