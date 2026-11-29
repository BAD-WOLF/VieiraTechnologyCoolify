<?php

/*
 * resources/scripts/probe-service.sh against real servers: an HTTP server with virtual hosts
 * (nginx), a FastCGI server (php-fpm), HTTPS, servers that speak first or answer something else,
 * a server that says nothing and a closed port. What it tells depends only on the answers.
 */

use Illuminate\Support\Facades\File;
use Symfony\Component\Process\Process;

afterEach(function () {
    foreach ($GLOBALS['probeProcesses'] ?? [] as $process) {
        $process->stop(1);
    }
    foreach ($GLOBALS['probePidFiles'] ?? [] as $pidFile) {
        if (is_file($pidFile)) {
            posix_kill((int) trim((string) file_get_contents($pidFile)), SIGTERM);
        }
    }
    foreach ($GLOBALS['probeAreas'] ?? [] as $directory) {
        File::deleteDirectory($directory);
    }
    $GLOBALS['probeProcesses'] = $GLOBALS['probePidFiles'] = $GLOBALS['probeAreas'] = [];
});

function probeArea(): string
{
    $directory = sys_get_temp_dir().'/probe-'.bin2hex(random_bytes(6));
    File::ensureDirectoryExists($directory);
    $GLOBALS['probeAreas'][] = $directory;

    return $directory;
}

function probe(int $port, string ...$hosts): string
{
    $process = new Process(['bash', base_path('resources/scripts/probe-service.sh'), '127.0.0.1', (string) $port, ...$hosts], null, ['PROBE_TIMEOUT' => '3']);
    $process->setTimeout(60)->run();

    return trim($process->getOutput());
}

function probeFreePort(): int
{
    $socket = stream_socket_server('tcp://127.0.0.1:0');
    $port = (int) substr(strrchr(stream_socket_get_name($socket, false), ':'), 1);
    fclose($socket);

    return $port;
}

function waitForPort(int $port): void
{
    for ($attempt = 0; $attempt < 50; $attempt++) {
        if ($socket = @fsockopen('127.0.0.1', $port, $errno, $errstr, 0.2)) {
            fclose($socket);

            return;
        }
        usleep(100_000);
    }
    throw new RuntimeException("Nothing listens on port $port.");
}

it('tells the servers that are not HTTP apart, by what they answer', function () {
    foreach (['python3', 'openssl', 'curl', 'timeout', 'od'] as $binary) {
        if ((new Process(['sh', '-c', "command -v $binary"]))->run() !== 0) {
            $this->markTestSkipped("$binary is not installed.");
        }
    }
    $area = probeArea();
    (new Process(['openssl', 'req', '-x509', '-newkey', 'rsa:2048', '-nodes', '-days', '1', '-subj', '/CN=localhost', '-keyout', "$area/key.pem", '-out', "$area/cert.pem"]))->mustRun();
    $servers = new Process(['python3', '-I', base_path('tests/Fixtures/probe/servers.py'), "$area/ports.json", "$area/cert.pem", "$area/key.pem"]);
    $servers->setTimeout(null)->start();
    $GLOBALS['probeProcesses'][] = $servers;
    for ($attempt = 0; $attempt < 100 && ! is_file("$area/ports.json"); $attempt++) {
        usleep(100_000);
    }
    $ports = json_decode((string) file_get_contents("$area/ports.json"), true);

    expect(probe($ports['https']))->toBe('protocol https')
        ->and(probe($ports['banner']))->toBe('protocol tcp 220 mail.example ESMTP ready..')
        ->and(probe($ports['error']))->toBe("protocol tcp -ERR unknown command 'GET'..")
        ->and(probe($ports['silent']))->toBe('protocol silent')
        ->and(probe($ports['closed']))->toBe('protocol closed');
});

it('tells FastCGI from HTTP, without running any script', function () {
    $fpm = collect(glob('/usr/sbin/php-fpm*'))->first();
    if (! $fpm) {
        $this->markTestSkipped('php-fpm is not installed.');
    }
    $area = probeArea();
    $port = probeFreePort();
    file_put_contents("$area/fpm.conf", implode("\n", [
        '[global]', "pid = $area/fpm.pid", "error_log = $area/fpm.log", 'daemonize = yes',
        '[www]', "listen = 127.0.0.1:$port", 'pm = static', 'pm.max_children = 1', 'catch_workers_output = yes',
    ])."\n");
    (new Process(array_values(array_filter([$fpm, '-n', '-y', "$area/fpm.conf", posix_getuid() === 0 ? '-R' : null]))))->mustRun();
    $GLOBALS['probePidFiles'][] = "$area/fpm.pid";
    waitForPort($port);

    expect(probe($port, 'app.example.com'))->toBe('protocol fastcgi');
});

it('tells which Host names an HTTP server answers for', function () {
    if ((new Process(['sh', '-c', 'command -v nginx']))->run() !== 0) {
        $this->markTestSkipped('nginx is not installed.');
    }
    $area = probeArea();
    $port = probeFreePort();
    $temp = implode(' ', array_map(fn ($name) => "{$name}_temp_path $area/$name;", ['client_body', 'proxy', 'fastcgi', 'uwsgi', 'scgi']));
    // What the repository of the report had: the domain falls on a default server that says 404.
    file_put_contents("$area/nginx.conf", "pid $area/nginx.pid; error_log $area/error.log; events {}\nhttp { access_log off; $temp\n"
        ."  server { listen 127.0.0.1:$port default_server; return 404; }\n"
        ."  server { listen 127.0.0.1:$port; server_name localhost; return 200 'app'; }\n}\n");
    (new Process(['nginx', '-c', "$area/nginx.conf", '-p', $area]))->mustRun();
    $GLOBALS['probePidFiles'][] = "$area/nginx.pid";
    waitForPort($port);

    expect(probe($port, 'app.example.com', 'localhost', 'web'))->toBe(implode("\n", [
        'protocol http', 'status app.example.com 404', 'status localhost 200', 'status web 404',
    ]));
});
