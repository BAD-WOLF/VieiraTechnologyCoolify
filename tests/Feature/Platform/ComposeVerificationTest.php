<?php

/*
 * What Docker Compose deployments check after the start: whether the containers started
 * (ComposeStart), what the routed ports speak and which Host they serve (ServiceProtocols), and
 * why Composer dependencies are missing (ComposerDiagnosis). Nothing depends on service names.
 */

use App\Models\Application;
use App\Models\StandaloneDocker;
use App\Services\Platform\ComposerDiagnosis;
use App\Services\Platform\ComposeStart;
use App\Services\Platform\ServiceProtocols;
use Illuminate\Foundation\Testing\RefreshDatabase;

// What the deployments keep for an application is stored with it.
uses(RefreshDatabase::class);

it('reads the routes of the proxy from the labels of each service', function () {
    $compose = ['services' => [
        'php' => ['labels' => [
            'traefik.enable=true',
            'traefik.http.routers.http-0-app-php.rule=Host(`php.example.com`) && PathPrefix(`/`)',
            'traefik.http.routers.https-0-app-php.rule=Host(`php.example.com`) && PathPrefix(`/`)',
        ]],
        'web' => ['labels' => [
            'traefik.http.routers.http-0-app-web.rule=Host(`app.example.com`) || Host(`www.example.com`)',
            'traefik.http.services.http-0-app-web.loadbalancer.server.port=8080',
            'caddy_0' => 'https://app.example.com',
            'caddy_0.reverse_proxy' => '{{upstreams 8080}}',
        ]],
        'caddy-only' => ['labels' => ['caddy_0' => 'http://only.example.com, http://other.example.com', 'caddy_0.reverse_proxy' => '{{upstreams 3000}}']],
        'db' => ['image' => 'mysql', 'labels' => ['coolify.managed=true']],
    ]];

    expect(ServiceProtocols::routes($compose))->toBe([
        'php' => ['hosts' => ['php.example.com'], 'port' => null],
        'web' => ['hosts' => ['app.example.com', 'www.example.com'], 'port' => 8080],
        'caddy-only' => ['hosts' => ['only.example.com', 'other.example.com'], 'port' => 3000],
    ]);
});

it('takes the routes of the proxy away from services, and only those labels', function () {
    $compose = ['services' => [
        'php' => ['labels' => ['coolify.managed=true', 'traefik.enable=true', 'traefik.http.routers.x.rule=Host(`a`)', 'caddy_0=http://a', 'caddy_0.reverse_proxy={{upstreams 9000}}']],
        'web' => ['labels' => ['coolify.managed' => 'true', 'traefik.enable' => 'true', 'caddy_ingress_network' => 'app']],
        'other' => ['labels' => ['traefik.enable=true']],
    ]];

    $result = ServiceProtocols::withoutProxyLabels($compose, ['php', 'web']);

    expect($result['services']['php']['labels'])->toBe(['coolify.managed=true'])
        ->and($result['services']['web']['labels'])->toBe(['coolify.managed' => 'true', 'caddy_ingress_network' => 'app'])
        ->and($result['services']['other']['labels'])->toBe(['traefik.enable=true']);
});

it('finds the services that depend on others, in both forms of depends_on', function () {
    $compose = ['services' => [
        'php' => ['build' => '.'],
        'nginx' => ['depends_on' => ['php']],
        'worker' => ['depends_on' => ['php' => ['condition' => 'service_started'], 'db' => ['condition' => 'service_healthy']]],
        'admin' => ['depends_on' => ['db']],
        'db' => ['image' => 'mysql'],
    ]];

    expect(ServiceProtocols::dependents($compose, ['php']))->toBe(['nginx', 'worker'])
        ->and(ServiceProtocols::dependents($compose, ['db']))->toBe(['worker', 'admin'])
        ->and(ServiceProtocols::dependents($compose, ['nginx']))->toBe([]);
});

it('removes the domains of services under the name the form keeps them, and nothing else set for them', function () {
    $domains = ['php_fpm' => ['domain' => 'http://php.localhost', 'upstream_host' => 'localhost'], 'nginx' => ['domain' => 'http://web.localhost'], 'api.v2' => ['domain' => '']];

    expect(ServiceProtocols::withoutDomains($domains, ['php-fpm', 'api.v2']))->toBe([
        ['php_fpm' => ['upstream_host' => 'localhost'], 'nginx' => ['domain' => 'http://web.localhost'], 'api.v2' => ['domain' => '']],
        ['php-fpm' => 'http://php.localhost'],
    ])->and(ServiceProtocols::withoutDomains(['db' => ['domain' => 'http://db.localhost', 'upstream_host' => '']], ['db']))->toBe([[], ['db' => 'http://db.localhost']]);
});

it('finds the name an HTTP server serves when it serves none of its domains', function (array $statuses, array $hosts, ?string $name) {
    expect(ServiceProtocols::servedName($statuses, $hosts))->toBe($name);
})->with([
    'the default server says 404, localhost reaches the application (even failing)' => [['app.example.com' => '404', 'localhost' => '500', 'web' => '404'], ['app.example.com'], 'localhost'],
    'only the name of the service' => [['app.example.com' => '404', 'localhost' => '404', 'web' => '200'], ['app.example.com'], 'web'],
    '421 and a redirect' => [['app.example.com' => '421', 'localhost' => '301'], ['app.example.com'], 'localhost'],
    'its domain works' => [['app.example.com' => '200', 'localhost' => '200'], ['app.example.com'], null],
    'one of its domains works: names served on purpose' => [['a.example.com' => '404', 'b.example.com' => '200', 'localhost' => '200'], ['a.example.com', 'b.example.com'], null],
    'its domain did not answer in time' => [['app.example.com' => '000', 'localhost' => '200'], ['app.example.com'], null],
    'no other name works' => [['app.example.com' => '404', 'localhost' => '404', 'web' => '000'], ['app.example.com'], null],
    'no domain' => [['localhost' => '200'], [], null],
]);

it('keeps what the deployments changed for a service across what they find, and gives back a removed domain', function () {
    $application = Application::forceCreate([
        'name' => 'app', 'git_repository' => 'https://github.com/owner/app', 'git_branch' => 'main', 'build_pack' => 'dockercompose', 'ports_exposes' => '80',
        'environment_id' => 1, 'destination_id' => 1, 'destination_type' => StandaloneDocker::class,
    ]);
    $application->forceFill(['compose_analysis' => json_encode(['services' => [], 'other' => ['kept' => true]])])->saveQuietly();

    ServiceProtocols::remember($application, ['php' => ['protocol' => 'tcp', 'port' => 80, 'detail' => '-ERR']], 'abc');
    ServiceProtocols::rememberFix($application, 'removed_domain', ['php' => 'http://php.example.com']);
    ServiceProtocols::remember($application, ['php' => ['protocol' => 'tcp', 'port' => 80, 'detail' => '-ERR']], 'def');

    expect(ServiceProtocols::of($application)['php'])->toMatchArray(['protocol' => 'tcp', 'commit' => 'def', 'removed_domain' => 'http://php.example.com'])
        ->and(ServiceProtocols::notHttp($application, 'php'))->not->toBeNull()
        ->and(ServiceProtocols::routeAgain($application, 'php'))->toBe('http://php.example.com')
        // Once given back, it is not given twice; the user routes the service from then on.
        ->and(ServiceProtocols::routeAgain($application, 'php'))->toBeNull()
        ->and(ServiceProtocols::notHttp($application, 'php'))->toBeNull()
        ->and(ServiceProtocols::routedByUser($application, 'php'))->toBeTrue()
        ->and(ServiceProtocols::routedByUser($application, 'web'))->toBeFalse()
        ->and(json_decode((string) $application->compose_analysis, true)['other'])->toBe(['kept' => true]);
});

it('accepts only a name, maybe with a port, as the Host sent to a service', function (?string $host, bool $valid) {
    expect(ServiceProtocols::validUpstreamHost($host))->toBe($valid);
})->with([
    ['localhost', true], ['app.internal', true], ['web:8080', true], ['a', true],
    [null, false], ['', false], ['local host', false], ["localhost\r\nX-Admin: 1", false], ['-bad', false], ['x:123456', false], ['http://x', false],
]);

it('makes the proxy send another Host to a service, keeping its other routes and middlewares', function () {
    $compose = ['services' => [
        'web' => ['labels' => [
            'traefik.enable=true',
            'traefik.http.routers.http-0-app-web.rule=Host(`app.example.com`) && PathPrefix(`/`)',
            'traefik.http.routers.http-0-app-web.middlewares=redirect-to-https',
            'traefik.http.routers.https-0-app-web.rule=Host(`app.example.com`) && PathPrefix(`/`)',
            'caddy_0=https://app.example.com',
            'caddy_0.reverse_proxy={{upstreams 80}}',
        ]],
        'api' => ['labels' => ['traefik.http.routers.api.rule' => 'Host(`api.example.com`)']],
        'db' => ['image' => 'mysql'],
    ]];

    $result = ServiceProtocols::withUpstreamHosts($compose, ['web' => 'localhost', 'api' => 'api.internal:8080', 'db' => 'x', 'gone' => 'y'], 'App1');

    expect($result['services']['web']['labels'])->toBe([
        'traefik.enable=true',
        'traefik.http.routers.http-0-app-web.rule=Host(`app.example.com`) && PathPrefix(`/`)',
        'traefik.http.routers.http-0-app-web.middlewares=redirect-to-https,hostrema-host-web-app1',
        'traefik.http.routers.https-0-app-web.rule=Host(`app.example.com`) && PathPrefix(`/`)',
        'caddy_0=https://app.example.com',
        'caddy_0.reverse_proxy={{upstreams 80}}',
        'traefik.http.middlewares.hostrema-host-web-app1.headers.customrequestheaders.Host=localhost',
        'traefik.http.routers.https-0-app-web.middlewares=hostrema-host-web-app1',
        'caddy_0.reverse_proxy.header_up=Host localhost',
    ])->and($result['services']['api']['labels'])->toBe([
        'traefik.http.routers.api.rule' => 'Host(`api.example.com`)',
        'traefik.http.middlewares.hostrema-host-api-app1.headers.customrequestheaders.Host' => 'api.internal:8080',
        'traefik.http.routers.api.middlewares' => 'hostrema-host-api-app1',
    ])->and($result['services']['db'])->toBe(['image' => 'mysql', 'labels' => []])
        ->and(ServiceProtocols::withUpstreamHosts($compose, ['web' => 'bad host'], 'x'))->toBe($compose);
});

it('reads what the probe found', function () {
    expect(ServiceProtocols::parse("protocol http\nstatus app.example.com 404\nstatus localhost 200\n"))->toBe(['protocol' => 'http', 'detail' => '', 'statuses' => ['app.example.com' => '404', 'localhost' => '200']])
        ->and(ServiceProtocols::parse('protocol tcp -ERR unknown'))->toBe(['protocol' => 'tcp', 'detail' => '-ERR unknown', 'statuses' => []])
        ->and(ServiceProtocols::parse(''))->toBe(['protocol' => 'unknown', 'detail' => '', 'statuses' => []]);
});

it('tells what each kind of answer means for a domain', function (array $result, string $level, string $message) {
    $diagnosis = ServiceProtocols::diagnose('svc', 9000, $result, ['svc.example.com']);

    expect($diagnosis)->toHaveCount(1)->and($diagnosis[0][0])->toBe($level)->and($diagnosis[0][1])->toContain($message);
})->with([
    'FastCGI' => [['protocol' => 'fastcgi', 'detail' => '', 'statuses' => []], 'error', 'speaks FastCGI on port 9000, not HTTP: a domain there can only answer 502. Its domain (svc.example.com) was removed; the HTTP server of the application reaches it at svc:9000.'],
    'TCP' => [['protocol' => 'tcp', 'detail' => '-ERR x', 'statuses' => []], 'error', 'does not speak HTTP on port 9000 (it answered "-ERR x")'],
    'HTTPS' => [['protocol' => 'https', 'detail' => '', 'statuses' => []], 'warning', 'speaks HTTPS on port 9000'],
    'silent' => [['protocol' => 'silent', 'detail' => '', 'statuses' => []], 'warning', 'did not answer an HTTP request'],
    'closed' => [['protocol' => 'closed', 'detail' => '', 'statuses' => []], 'warning', 'does not listen on port 9000, where the proxy sends svc.example.com: set the port in the domain'],
    'virtual host' => [['protocol' => 'http', 'detail' => '', 'statuses' => ['svc.example.com' => '404', 'localhost' => '200', 'svc' => '404']], 'warning', 'answers 404 for svc.example.com but 200 for localhost on port 9000: its HTTP server does not serve the domain'],
]);

it('says that a port its container exposes was not listening yet, not that the domain names the wrong one', function () {
    expect(ServiceProtocols::diagnose('svc', 8000, ['protocol' => 'closed', 'detail' => '', 'statuses' => []], ['svc.example.com'], waited: 30))->toBe([[
        'warning', 'Service svc was not listening yet on port 8000, the port its container exposes, where the proxy sends svc.example.com, 30 seconds after it started: if it is still starting (caches, migrations...), the domain answers once it listens; if it never does, its logs tell why.',
    ]]);
});

it('says nothing about an HTTP server that serves its domain, or that answers every name alike', function (array $statuses) {
    expect(ServiceProtocols::diagnose('svc', 80, ['protocol' => 'http', 'detail' => '', 'statuses' => $statuses], ['svc.example.com']))->toBe([]);
})->with([
    'serves the domain' => [['svc.example.com' => '200', 'localhost' => '404']],
    'same for all' => [['svc.example.com' => '404', 'localhost' => '404', 'svc' => '404']],
    'no answer' => [['svc.example.com' => '404', 'localhost' => '000']],
    'redirects' => [['svc.example.com' => '302', 'localhost' => '302']],
]);

it('tells an HTTP server that is up from an application that fails behind it', function () {
    $diagnosis = ServiceProtocols::diagnose('web', 80, ['protocol' => 'http', 'detail' => '', 'statuses' => ['app.example.com' => '502', 'localhost' => '502']], ['app.example.com']);

    expect($diagnosis)->toBe([['warning', 'Service web answers 502 for app.example.com on port 80: its HTTP server is up, but the application behind it fails. Its log says why.']]);
});

it('counts an error of the application as another server answering', function () {
    // The repository of the report: a default server says 404, the application (without its
    // dependencies) says 500 for localhost.
    $diagnosis = ServiceProtocols::diagnose('nginx', 80, ['protocol' => 'http', 'detail' => '', 'statuses' => ['app.example.com' => '404', 'localhost' => '500', 'nginx' => '404']], ['app.example.com']);

    expect($diagnosis[0][1])->toContain('answers 404 for app.example.com but 500 for localhost');
});

it('tells whether a port of a service answered what it speaks', function (array $protocols, bool $answered) {
    expect(ServiceProtocols::answered(array_map(fn (string $protocol) => ['protocol' => $protocol], $protocols)))->toBe($answered);
})->with([
    'HTTP' => [['http'], true],
    'FastCGI on one port, nothing on another' => [['closed', 'fastcgi'], true],
    'TCP' => [['tcp'], true],
    'HTTPS' => [['https'], true],
    'closed' => [['closed'], false],
    'silent' => [['silent', 'closed'], false],
    'the probe failed' => [['unknown'], false],
    'no port' => [[], false],
]);

it('keeps the most conclusive probe of a service that exposes several ports', function () {
    $fastcgi = ['protocol' => 'fastcgi', 'detail' => '', 'statuses' => []];
    $closed = ['protocol' => 'closed', 'detail' => '', 'statuses' => []];
    $silent = ['protocol' => 'silent', 'detail' => '', 'statuses' => []];

    expect(ServiceProtocols::conclusive([9000 => $closed, 9001 => $fastcgi]))->toBe([9001 => $fastcgi])
        ->and(ServiceProtocols::conclusive([80 => $closed, 81 => $silent]))->toBe([81 => $silent, 80 => $closed])
        ->and(ServiceProtocols::conclusive([]))->toBe([]);
});

it('tells the user to remove the domain when the deployment cannot', function () {
    $diagnosis = ServiceProtocols::diagnose('svc', 9000, ['protocol' => 'fastcgi', 'detail' => '', 'statuses' => []], ['svc.example.com'], unrouted: false);

    expect($diagnosis[0][1])->toContain('Remove its domain (svc.example.com)');
});

it('tells started containers from containers that did not start', function () {
    $output = implode("\n", [
        "web\tweb-app\trunning\tUp 10 seconds (healthy)",
        "php\tphp-app\trunning\tUp 9 seconds",
        "migrate\tmigrate-app\texited\tExited (0) 3 seconds ago",
        "worker\tworker-app\texited\tExited (1) 2 seconds ago",
        "loop\tloop-app\trestarting\tRestarting (137) 1 second ago",
        "db\tdb-app\trunning\tUp 30 seconds (unhealthy)",
        "cache\tcache-app\trunning\tUp 2 seconds (health: starting)",
    ]);
    $containers = ComposeStart::parse($output);

    expect($containers[0])->toBe(['service' => 'web', 'name' => 'web-app', 'state' => 'running', 'status' => 'Up 10 seconds (healthy)', 'exit' => null, 'health' => 'healthy'])
        ->and(ComposeStart::pending($containers))->toBeTrue()
        ->and(ComposeStart::pending(array_slice($containers, 0, 4)))->toBeFalse()
        ->and(ComposeStart::problems($containers))->toBe([
            ['service' => 'worker', 'name' => 'worker-app', 'reason' => 'exited with code 1'],
            ['service' => 'loop', 'name' => 'loop-app', 'reason' => 'restarts in a loop (it exits with code 137)'],
            ['service' => 'db', 'name' => 'db-app', 'reason' => 'runs, but fails its health check'],
        ]);
});

it('lists the containers of the project with the fields it reads', function () {
    expect(ComposeStart::containersCommand('app-uuid'))->toBe("docker ps -a --filter 'label=com.docker.compose.project=app-uuid' --format '{{.Label \"com.docker.compose.service\"}}\t{{.Names}}\t{{.State}}\t{{.Status}}'");
});

it('reads Composer version constraints', function (string $constraint, int $major, bool $allows) {
    expect(ComposerDiagnosis::allowsMajor($constraint, $major))->toBe($allows);
})->with([
    ['^1.0', 2, false], ['^1.0', 1, true], ['^1.1', 1, true], ['~1.0', 2, false], ['1.*', 2, false],
    ['^1.0 || ^2.0', 2, true], ['^1.0|^2.0', 2, true], ['^2.0', 1, false], ['>=1.0', 2, true],
    ['>= 1.0 < 2.0', 2, false], ['>=1.0,<2.0', 2, false], ['*', 2, true], ['1.0 - 1.9', 2, false],
    ['^2.0@dev', 2, true], ['2.*', 2, true],
]);

it('finds the packages of composer.lock that the Composer of the container cannot install', function () {
    $lock = [
        'packages' => [
            ['name' => 'ocramius/package-versions', 'version' => '1.4.2', 'require' => ['php' => '^7.1.0', 'composer-plugin-api' => '^1.0.0']],
            ['name' => 'symfony/flex', 'version' => 'v1.5.3', 'require' => ['composer-plugin-api' => '^1.0', 'php' => '^7.0']],
            ['name' => 'symfony/console', 'version' => 'v5.0.0', 'require' => ['php' => '^7.2']],
            ['name' => 'composer/package-versions-deprecated', 'version' => '1.11.99', 'require' => ['composer-plugin-api' => '^1.1.0 || ^2.0']],
        ],
        'packages-dev' => [['name' => 'old/plugin', 'version' => '0.1', 'require' => ['composer-plugin-api' => '~1.0']]],
    ];

    expect(ComposerDiagnosis::incompatiblePackages($lock, 2))->toBe([
        ['name' => 'ocramius/package-versions', 'version' => '1.4.2', 'constraint' => '^1.0.0'],
        ['name' => 'symfony/flex', 'version' => 'v1.5.3', 'constraint' => '^1.0'],
        ['name' => 'old/plugin', 'version' => '0.1', 'constraint' => '~1.0'],
    ])->and(ComposerDiagnosis::incompatiblePackages($lock, 1))->toBe([])
        ->and(ComposerDiagnosis::composerMajor('Composer version 2.11.2 2025-05-01 10:00:00'))->toBe(2)
        ->and(ComposerDiagnosis::composerMajor('Composer 1.10.27 2023-09-29'))->toBe(1)
        ->and(ComposerDiagnosis::composerMajor('sh: composer: not found'))->toBeNull();
});

it('explains missing dependencies without proposing to change the files of the repository', function () {
    $lock = ['packages' => [['name' => 'symfony/flex', 'version' => 'v1.5.3', 'require' => ['composer-plugin-api' => '^1.0']]]];
    $mount = ['source' => '.', 'target' => '/app'];

    $conflict = ComposerDiagnosis::missingDependencies('php', $mount, '/app/vendor/autoload.php', 'Composer version 2.11.2 2025-05-01', $lock);
    $noComposer = ComposerDiagnosis::missingDependencies('php', $mount, '/app/vendor/autoload.php', null, $lock);
    $compatible = ComposerDiagnosis::missingDependencies('php', $mount, '/app/vendor/autoload.php', 'Composer version 2.8.0', ['packages' => []]);

    expect($conflict)->toContain('Service php: /app/vendor/autoload.php does not exist in the container')
        ->toContain('The repository is mounted at /app (.), over whatever the image installed in that directory')
        ->toContain('Composer 2 cannot install: symfony/flex v1.5.3 (composer-plugin-api ^1.0), and the container has Composer version 2.11.2 2025-05-01')
        ->toContain('composer update symfony/flex --with-all-dependencies')
        ->toContain('The platform never changes composer.json or composer.lock.')
        ->and($noComposer)->toContain('The container has no composer command.')
        ->and($compatible)->not->toContain('cannot install');
});

it('finds what composer.lock needs that the PHP of the container lacks', function () {
    $lock = [
        'platform' => ['php' => '>=7.2.5', 'ext-ctype' => '*'],
        'packages' => [
            ['name' => 'symfony/console', 'version' => 'v6.4.0', 'require' => ['php' => '>=8.1', 'symfony/polyfill-mbstring' => '~1.0']],
            ['name' => 'symfony/string', 'version' => 'v6.4.0', 'require' => ['php' => '>=8.1']],
            ['name' => 'symfony/intl', 'version' => 'v6.4.0', 'require' => ['ext-intl' => '*']],
            ['name' => 'composer/semver', 'version' => '3.4.0', 'require' => ['composer-runtime-api' => '^2.0']],
        ],
    ];

    $old = ComposerDiagnosis::platformProblems($lock, '7.3.11', ['core', 'ctype', 'Zend OPcache'], 1);
    $new = ComposerDiagnosis::platformProblems($lock, '8.3.6-1+ubuntu', ['core', 'ctype', 'intl'], 2);

    expect($old)->toBe([
        'php >=8.1 for symfony/console v6.4.0, symfony/string v6.4.0',
        'the ext-intl extension for symfony/intl v6.4.0',
        'Composer ^2.0 (composer-runtime-api) for composer/semver 3.4.0',
    ])->and($new)->toBe([])
        ->and(ComposerDiagnosis::platformMessage('php', $old, '7.3.11'))->toContain('Service php: composer.lock needs what the container does not have (it runs PHP 7.3.11): php >=8.1 for symfony/console')
        ->toContain('The platform never changes composer.json or composer.lock.')
        ->and(ComposerDiagnosis::platformMessage('php', [], '8.3.6'))->toBeNull()
        // Unknown extensions (php-fpm without -m) are not reported as missing.
        ->and(ComposerDiagnosis::platformProblems($lock, '8.3.0', [], 2))->toBe([]);
});

it('reads what the check of the container printed', function () {
    expect(ComposerDiagnosis::parseContainerCheck("runs-php\nphpversion=7.3.11\nextensions=core,ctype,zend opcache\ncomposer=Composer version 2.11.2 2025-05-01\n"))->toBe([
        'runs_php' => true, 'php_version' => '7.3.11', 'extensions' => ['core', 'ctype', 'zend opcache'], 'installed' => false, 'composer' => 'Composer version 2.11.2 2025-05-01',
    ])->and(ComposerDiagnosis::parseContainerCheck("installed\n"))->toBe([
        'runs_php' => false, 'php_version' => null, 'extensions' => [], 'installed' => true, 'composer' => null,
    ]);
});

it('checks the PHP of a container with a real shell and PHP', function () {
    if (! is_executable(PHP_BINARY) || (new Symfony\Component\Process\Process(['sh', '-c', 'command -v php']))->run() !== 0) {
        $this->markTestSkipped('No php command here.');
    }
    $autoload = tempnam(sys_get_temp_dir(), 'autoload');
    $process = new Symfony\Component\Process\Process(['sh', '-c', ComposerDiagnosis::containerCheckScript(), 'sh', $autoload]);
    $process->mustRun();
    unlink($autoload);
    $found = ComposerDiagnosis::parseContainerCheck($process->getOutput());

    expect($found['runs_php'])->toBeTrue()
        ->and($found['php_version'])->toMatch('/^\d+\.\d+\.\d+/')
        ->and($found['extensions'])->toContain('core')
        ->and($found['installed'])->toBeTrue();
});

it('finds the port a domain without one should go to: the lowest that speaks HTTP', function (array $results, ?int $port) {
    expect(ServiceProtocols::httpPort($results))->toBe($port);
})->with([
    'SMTP below the web interface' => [[8025 => ['protocol' => 'http'], 1025 => ['protocol' => 'tcp'], 1110 => ['protocol' => 'tcp']], 8025],
    'a closed port below' => [[80 => ['protocol' => 'closed'], 3000 => ['protocol' => 'http'], 4000 => ['protocol' => 'http']], 3000],
    'TLS below' => [[443 => ['protocol' => 'https'], 8080 => ['protocol' => 'http']], 8080],
    'the lowest speaks HTTP' => [[1025 => ['protocol' => 'tcp'], 80 => ['protocol' => 'http']], 80],
    'one HTTP port' => [[3000 => ['protocol' => 'http']], 3000],
    'none speaks HTTP' => [[1025 => ['protocol' => 'tcp'], 1110 => ['protocol' => 'tcp']], null],
    'one port' => [[9000 => ['protocol' => 'fastcgi']], null],
]);

it('puts a port in the domains of a service that have none', function (string $domains, string $expected) {
    expect(ServiceProtocols::withPort($domains, 8025))->toBe($expected);
})->with([
    ['http://mail.example.com', 'http://mail.example.com:8025'],
    ['https://mail.example.com/inbox?x=1', 'https://mail.example.com:8025/inbox?x=1'],
    ['http://a.example.com, http://b.example.com:9000', 'http://a.example.com:8025,http://b.example.com:9000'],
    ['', ''],
]);

it('sends the proxy to a port of the container, with Traefik and with Caddy', function () {
    $compose = ['services' => [
        'mailer' => ['labels' => [
            'traefik.http.routers.http-0-app-mailer.rule=Host(`mail.example.com`)',
            'traefik.http.routers.https-0-app-mailer.rule=Host(`mail.example.com`)',
            'traefik.http.routers.https-0-app-mailer.service=shared',
        ]],
        'web' => ['labels' => [
            'caddy_0' => 'http://web.example.com',
            'caddy_0.handle_path.0_reverse_proxy' => '{{upstreams}}',
            'caddy_0.handle_path' => '/*',
        ]],
        'other' => ['labels' => ['traefik.http.routers.x.rule=Host(`x.example.com`)']],
    ]];

    $routed = ServiceProtocols::withPorts($compose, ['mailer' => 8025, 'web' => 3000, 'missing' => 1]);

    expect($routed['services']['mailer']['labels'])->toBe([
        'traefik.http.routers.http-0-app-mailer.rule=Host(`mail.example.com`)',
        'traefik.http.routers.https-0-app-mailer.rule=Host(`mail.example.com`)',
        'traefik.http.routers.https-0-app-mailer.service=shared',
        'traefik.http.routers.http-0-app-mailer.service=http-0-app-mailer',
        'traefik.http.services.http-0-app-mailer.loadbalancer.server.port=8025',
        'traefik.http.services.shared.loadbalancer.server.port=8025',
    ])->and($routed['services']['web']['labels']['caddy_0.handle_path.0_reverse_proxy'])->toBe('{{upstreams 3000}}')
        ->and($routed['services']['other'])->toBe($compose['services']['other'])
        // As Coolify writes Caddy labels: the port and the Host are read and sent where they belong.
        ->and(ServiceProtocols::routes($routed)['web'])->toBe(['hosts' => ['web.example.com'], 'port' => 3000])
        ->and(ServiceProtocols::withUpstreamHosts($compose, ['web' => 'localhost'], 'abc')['services']['web']['labels'])->toHaveKey('caddy_0.handle_path.0_reverse_proxy.header_up', 'Host localhost');
});

it('says in words what a port answered', function (array $result, string $words) {
    expect(ServiceProtocols::describe($result))->toBe($words);
})->with([
    [['protocol' => 'tcp', 'detail' => '220 ready..'], 'speaks another protocol (it answered "220 ready..")'],
    [['protocol' => 'tcp', 'detail' => ''], 'speaks another protocol'],
    [['protocol' => 'fastcgi', 'detail' => ''], 'speaks FastCGI'],
    [['protocol' => 'https', 'detail' => ''], 'speaks HTTPS (TLS)'],
    [['protocol' => 'silent', 'detail' => ''], 'accepts connections and says nothing'],
    [['protocol' => 'closed', 'detail' => ''], 'refuses connections'],
    [['protocol' => 'unknown', 'detail' => ''], 'did not answer'],
]);

it('tells how many times each container restarted, and which container it is', function () {
    expect(ComposeStart::restartsCommand(['app-1', 'db-1']))->toBe("docker inspect -f '{{.Id}}\t{{.Name}}\t{{.RestartCount}}' 'app-1' 'db-1' 2>/dev/null")
        ->and(ComposeStart::parseRestarts("abc\t/app-1\t3\ndef\t/db-1\t0\nnot a line\n"))->toBe([
            'app-1' => ['id' => 'abc', 'restarts' => 3], 'db-1' => ['id' => 'def', 'restarts' => 0],
        ]);
});

it('finds the containers that restarted while the deployment checked them, even running now', function () {
    $containers = [
        ['service' => 'app', 'name' => 'app-1', 'state' => 'running'],
        ['service' => 'worker', 'name' => 'worker-1', 'state' => 'running'],
        ['service' => 'cron', 'name' => 'cron-1', 'state' => 'exited'],
        ['service' => 'web', 'name' => 'web-1', 'state' => 'running'],
        ['service' => 'new', 'name' => 'new-1', 'state' => 'running'],
        ['service' => 'db', 'name' => 'db-1', 'state' => 'running'],
    ];
    $before = [
        'app-1' => ['id' => 'a', 'restarts' => 0], 'worker-1' => ['id' => 'w', 'restarts' => 0], 'cron-1' => ['id' => 'c', 'restarts' => 0],
        'web-1' => ['id' => 'old', 'restarts' => 5], 'db-1' => ['id' => 'd', 'restarts' => 7],
    ];
    $after = [
        // A loop: running again at every look.
        'app-1' => ['id' => 'a', 'restarts' => 4],
        // Once, and it runs: a dependency that was late.
        'worker-1' => ['id' => 'w', 'restarts' => 1],
        // Once, and it is down.
        'cron-1' => ['id' => 'c', 'restarts' => 1],
        // Created again by the deployment: its restarts are all from now.
        'web-1' => ['id' => 'new', 'restarts' => 2],
        'new-1' => ['id' => 'n', 'restarts' => 0],
        // Restarts from before the deployment are not its doing.
        'db-1' => ['id' => 'd', 'restarts' => 7],
    ];

    expect(ComposeStart::restarted($containers, $before, $after))->toBe([
        ['service' => 'app', 'name' => 'app-1', 'reason' => 'restarts in a loop (it restarted 4 times while the deployment checked it)'],
        ['service' => 'cron', 'name' => 'cron-1', 'reason' => 'restarts in a loop (it restarted 1 time while the deployment checked it)'],
        ['service' => 'web', 'name' => 'web-1', 'reason' => 'restarts in a loop (it restarted 2 times while the deployment checked it)'],
    ])->and(ComposeStart::restarted($containers, $before, []))->toBe([]);
});
