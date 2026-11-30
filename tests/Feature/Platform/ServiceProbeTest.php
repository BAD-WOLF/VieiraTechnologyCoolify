<?php

/*
 * resources/scripts/probe-service.sh against real servers: an HTTP server with virtual hosts
 * (nginx), a FastCGI server (php-fpm), HTTPS, servers that speak first or answer something else,
 * slow HTTP servers, a server that says nothing and a closed port. What it tells depends only on
 * the answers, with the commands of the system and with those of BusyBox (the helper image).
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

/** @param  ?string  $tools  a directory of commands that come first (BusyBox, as in the helper image) */
function probeWith(?string $tools, int $port, string ...$hosts): string
{
    $environment = ['PROBE_TIMEOUT' => '2', 'PROBE_HTTP_TIMEOUT' => '3'];
    if ($tools !== null) {
        $environment['PATH'] = $tools.':'.getenv('PATH');
    }
    $process = new Process(['bash', base_path('resources/scripts/probe-service.sh'), '127.0.0.1', (string) $port, ...$hosts], null, $environment);
    $process->setTimeout(90)->run();

    return trim($process->getOutput());
}

/**
 * The commands of BusyBox in place of those of the system, as on Alpine (the helper image): bash
 * and curl stay, as the image installs them.
 */
function busyboxTools(): ?string
{
    if ((new Process(['sh', '-c', 'command -v busybox']))->run() !== 0) {
        return null;
    }
    $directory = probeArea().'/bin';
    File::ensureDirectoryExists($directory);
    (new Process(['busybox', '--install', '-s', $directory]))->mustRun();

    return $directory;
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

it('tells the servers that are not HTTP apart, by what they answer', function (string $toolset) {
    foreach (['python3', 'openssl', 'curl', 'timeout', 'od', 'dd'] as $binary) {
        if ((new Process(['sh', '-c', "command -v $binary"]))->run() !== 0) {
            $this->markTestSkipped("$binary is not installed.");
        }
    }
    $tools = null;
    if ($toolset === 'busybox') {
        $tools = busyboxTools() ?? $this->markTestSkipped('busybox is not installed.');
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

    expect(probeWith($tools, $ports['https']))->toBe('protocol https')
        ->and(probeWith($tools, $ports['banner']))->toBe('protocol tcp 220 mail.example ESMTP ready..')
        ->and(probeWith($tools, $ports['error']))->toBe("protocol tcp -ERR unknown command 'GET'..")
        ->and(probeWith($tools, $ports['binary']))->toBe('protocol tcp '.str_repeat('.', 48))
        // A TLS server that turns away the HTTP request with an alert.
        ->and(probeWith($tools, $ports['tls']))->toBe('protocol https')
        ->and(probeWith($tools, $ports['silent']))->toBe('protocol silent')
        ->and(probeWith($tools, $ports['closed']))->toBe('protocol closed')
        // An HTTP server is HTTP however slowly it answers: slower than curl waits on its first
        // request (an application warming up), it still answers the HTTP request sent after.
        ->and(probeWith($tools, $ports['slow'], 'app.example.com'))->toBe("protocol http\nstatus app.example.com 200")
        ->and(probeWith($tools, $ports['warming'], 'app.example.com'))->toBe("protocol http\nstatus app.example.com 200");
})->with([
    'the commands of the system' => 'system',
    // Its tr has no [:print:] and its timeout only stops the process it started.
    'the commands of BusyBox, as in the helper image' => 'busybox',
]);

it('tells FastCGI from HTTP, without running any script', function (string $toolset) {
    $fpm = collect(glob('/usr/sbin/php-fpm*'))->first();
    if (! $fpm) {
        $this->markTestSkipped('php-fpm is not installed.');
    }
    $tools = $toolset === 'busybox' ? (busyboxTools() ?? $this->markTestSkipped('busybox is not installed.')) : null;
    $area = probeArea();
    $port = probeFreePort();
    file_put_contents("$area/fpm.conf", implode("\n", [
        '[global]', "pid = $area/fpm.pid", "error_log = $area/fpm.log", 'daemonize = yes',
        '[www]', "listen = 127.0.0.1:$port", 'pm = static', 'pm.max_children = 1', 'catch_workers_output = yes',
    ])."\n");
    (new Process(array_values(array_filter([$fpm, '-n', '-y', "$area/fpm.conf", posix_getuid() === 0 ? '-R' : null]))))->mustRun();
    $GLOBALS['probePidFiles'][] = "$area/fpm.pid";
    waitForPort($port);

    expect(probeWith($tools, $port, 'app.example.com'))->toBe('protocol fastcgi');
})->with(['the commands of the system' => 'system', 'the commands of BusyBox' => 'busybox']);

it('tells which Host names an HTTP server answers for', function (string $toolset) {
    if ((new Process(['sh', '-c', 'command -v nginx']))->run() !== 0) {
        $this->markTestSkipped('nginx is not installed.');
    }
    $tools = $toolset === 'busybox' ? (busyboxTools() ?? $this->markTestSkipped('busybox is not installed.')) : null;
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

    expect(probeWith($tools, $port, 'app.example.com', 'localhost', 'web'))->toBe(implode("\n", [
        'protocol http', 'status app.example.com 404', 'status localhost 200', 'status web 404',
    ]));
})->with(['the commands of the system' => 'system', 'the commands of BusyBox' => 'busybox']);
