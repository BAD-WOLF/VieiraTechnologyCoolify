<?php

namespace App\Services\Platform;

use App\Models\Application;
use App\Models\GithubApp;
use App\Models\Server;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use PharData;
use RuntimeException;
use Visus\Cuid2\Cuid2;

/**
 * Checks out the Git repository of an application with resources/scripts/git-checkout.sh, inside
 * a container on the server: the helper of a deployment, or a short-lived helper that only reads
 * a file (the Docker Compose file).
 *
 * The script, its settings, the trusted SSH host keys and the credentials reach the container in
 * an archive sent over SCP and unpacked by `docker cp -`: they are never part of a command, so
 * never part of a deployment log. The credentials are deleted right after each run.
 *
 * SSH host keys: the published keys of GitHub, GitLab and Bitbucket are pinned; any other host is
 * trusted on first use and remembered per application (and refused when its key changes, until
 * the application forgets it).
 */
final class GitCheckout
{
    /** Where the script, its settings and the credentials are, inside the container. */
    public const DIR = '/root/.hostrema-git';

    /**
     * The Ed25519 host keys the providers publish (fingerprints in GitCheckoutSettingsTest), also
     * for the other names they serve Git over SSH with the same keys: ssh.github.com on port 443
     * (GitHub docs, using SSH over the HTTPS port), ssh.bitbucket.org and altssh.bitbucket.org on
     * port 443 (Atlassian: the keys of bitbucket.org under these names).
     */
    public const PINNED_KNOWN_HOSTS = "github.com ssh-ed25519 AAAAC3NzaC1lZDI1NTE5AAAAIOMqqnkVzrm0SdG6UOoqKLsabgH5C9okWi0dh2l9GKJl\n"
        ."[ssh.github.com]:443 ssh-ed25519 AAAAC3NzaC1lZDI1NTE5AAAAIOMqqnkVzrm0SdG6UOoqKLsabgH5C9okWi0dh2l9GKJl\n"
        ."gitlab.com ssh-ed25519 AAAAC3NzaC1lZDI1NTE5AAAAIAfuCHKVTjquxvt6CM6tdG4SLp1Btn/nOeHHE5UOzRdf\n"
        ."bitbucket.org ssh-ed25519 AAAAC3NzaC1lZDI1NTE5AAAAIIazEu89wgQZ4bqs3d63QSMzYVa0MuJ2e2gKTKqu+UUO\n"
        ."ssh.bitbucket.org ssh-ed25519 AAAAC3NzaC1lZDI1NTE5AAAAIIazEu89wgQZ4bqs3d63QSMzYVa0MuJ2e2gKTKqu+UUO\n"
        ."[altssh.bitbucket.org]:443 ssh-ed25519 AAAAC3NzaC1lZDI1NTE5AAAAIIazEu89wgQZ4bqs3d63QSMzYVa0MuJ2e2gKTKqu+UUO\n";

    private const KEY_TYPES = 'ssh-ed25519|ssh-rsa|ecdsa-sha2-nistp256|ecdsa-sha2-nistp384|ecdsa-sha2-nistp521|sk-ssh-ed25519@openssh\.com|sk-ecdsa-sha2-nistp256@openssh\.com';

    public function __construct(private readonly Application $application) {}

    public static function for(Application $application): self
    {
        return new self($application);
    }

    /**
     * What the script needs. The branch is the one Coolify reports for the deployment (for pull
     * requests, the reference fetched).
     *
     * @param  array{commit?: ?string, pull_request_id?: int, git_type?: ?string, sparse?: list<string>, resolve?: string}  $options
     * @return array{config: array<string, string>, secrets: array<string, string|\Closure(): string>, branch: string}
     */
    public function settings(array $options = []): array
    {
        $application = $this->application;
        $settings = $application->settings;
        $sparse = array_values(array_filter($options['sparse'] ?? [], fn ($path) => $path !== ''));
        // Of a partial checkout, only these submodules (with every file), when the application checks submodules out.
        $submodules = $sparse === [] ? [] : array_values(array_filter($options['submodules'] ?? [], fn ($path) => $path !== ''));
        $config = [
            'GC_BRANCH' => (string) $application->git_branch,
            'GC_COMMIT' => self::commit($options['commit'] ?? null),
            'GC_DEPTH' => ($settings?->is_git_shallow_clone_enabled || $sparse !== []) ? '1' : '',
            'GC_SPARSE' => implode("\n", $sparse),
            'GC_SUBMODULES' => (($sparse === [] || $submodules !== []) && $settings?->is_git_submodules_enabled) ? '1' : '0',
            'GC_LFS' => ($sparse === [] && $settings?->is_git_lfs_enabled) ? '1' : '0',
            'GC_MODE' => 'public',
            'GC_KNOWN_HOSTS' => self::DIR.'/known_hosts',
            'GC_PINNED_HOSTS' => self::DIR.'/pinned_known_hosts',
            'GC_HOST_KEYS_HINT' => 'If the host really changed its key (confirm it with whoever runs it), forget the trusted SSH host keys on the Source page of the application and deploy again. The keys GitHub, GitLab and Bitbucket publish are pinned.',
        ];
        if ($submodules !== []) {
            $config['GC_SUBMODULE_PATHS'] = implode("\n", $submodules);
        }
        if (isset($options['resolve'])) {
            $config['GC_RESOLVE'] = $options['resolve'];
        }
        $secrets = [];
        $type = $application->deploymentType();
        if ($type === 'source') {
            $source = $application->source;
            if (! $source instanceof GithubApp) {
                throw new RuntimeException('Deployments from this Git source are not supported.');
            }
            ['repository' => $repository] = $application->customRepository();
            $base = rtrim((string) $source->html_url, '/');
            if ($source->is_public) {
                $config['GC_URL'] = "{$base}/{$repository}";
            } else {
                $url = parse_url($base);
                $config['GC_URL'] = "{$base}/{$repository}.git";
                $config['GC_MODE'] = 'token';
                $config['GC_TOKEN_FILE'] = self::DIR.'/token';
                $config['GC_TOKEN_BASE'] = ($url['scheme'] ?? 'https').'://'.($url['host'] ?? '').(isset($url['port']) ? ":{$url['port']}" : '').'/';
                // Asked for only when the files are put in the container.
                $secrets['token'] = fn (): string => generateGithubInstallationToken($source);
            }
        } else {
            [$config['GC_URL'], $config['GC_SSH_PORTS']] = $this->repositoryUrl();
            if ($type === 'deploy_key') {
                $key = (string) data_get($application, 'private_key.private_key');
                if (trim($key) === '') {
                    throw new RuntimeException('Private key not found. Please add a private key to the application and try again.');
                }
                $config['GC_MODE'] = 'key';
                $config['GC_KEY_FILE'] = self::DIR.'/key';
                // OpenSSH refuses a key file without its final newline.
                $secrets['key'] = rtrim($key)."\n";
            }
        }

        $branch = (string) $application->git_branch;
        $pullRequest = (int) ($options['pull_request_id'] ?? 0);
        if ($pullRequest !== 0) {
            $gitType = $options['git_type'] ?? null;
            $remote = match (true) {
                $type === 'source', in_array($gitType, ['github', 'gitea'], true) => "pull/{$pullRequest}/head",
                $gitType === 'gitlab' => "merge-requests/{$pullRequest}/head",
                // Bitbucket: the commit of the pull request, on its branch.
                default => null,
            };
            if ($remote !== null) {
                $local = "pr-{$pullRequest}-coolify";
                $branch = $config['GC_FETCH_REF'] = "{$remote}:{$local}";
                $config['GC_CHECKOUT_REF'] = $local;
            }
        }

        return ['config' => $config, 'secrets' => $secrets, 'branch' => $branch];
    }

    /** The settings as the file the script sources. */
    public static function configFile(array $config): string
    {
        return collect($config)
            ->map(fn ($value, string $key) => $key.'='.escapeshellarg((string) $value))
            ->implode("\n")."\n";
    }

    /**
     * The files of the checkout, by name in DIR: [content, mode].
     *
     * @param  array{config: array<string, string>, secrets: array<string, string|\Closure(): string>}  $settings
     * @return array<string, array{0: string, 1: int}>
     */
    public function files(array $settings): array
    {
        $files = [
            'git-checkout.sh' => [File::get(base_path('resources/scripts/git-checkout.sh')), 0700],
            'sync-repository.sh' => [File::get(base_path('resources/scripts/sync-repository.sh')), 0700],
            'probe-service.sh' => [File::get(base_path('resources/scripts/probe-service.sh')), 0700],
            'config' => [self::configFile($settings['config']), 0600],
            'pinned_known_hosts' => [self::PINNED_KNOWN_HOSTS, 0644],
            'known_hosts' => [self::knownHostsFile((string) $this->application->git_known_hosts), 0600],
        ];
        foreach ($settings['secrets'] as $name => $content) {
            $files[$name] = [$content instanceof \Closure ? $content() : $content, 0600];
        }

        return $files;
    }

    /**
     * Puts the files of the checkout in $container on $server. $run runs a command on the server
     * (by default, without logging it). $before runs first and $then after, in the same trip to
     * the server: each trip opens a connection, seconds on a slow server. Returns what $run did.
     *
     * @param  array{config: array<string, string>, secrets: array<string, string>}  $settings
     */
    public function install(Server $server, string $container, array $settings, ?callable $run = null, string $before = '', string $then = ''): mixed
    {
        $run ??= fn (string $command) => instant_remote_process([$command], $server);
        $directory = sys_get_temp_dir().'/hostrema-git-'.Str::lower(Str::random(32));
        File::ensureDirectoryExists($directory, 0700);
        $remote = '/tmp/hostrema-git-'.Str::lower(Str::random(40)).'.tar';
        $removed = false;
        try {
            $archive = self::archive("{$directory}/checkout.tar", $this->files($settings));
            instant_scp($archive, $remote, $server);
            // The archive (credentials) goes away in the same trip, whatever docker cp did.
            $output = $run(($before !== '' ? "{$before} && " : '').'docker cp - '.escapeshellarg($container).':/root < '.$remote
                .'; status=$?; rm -f '.$remote.'; [ "$status" -eq 0 ]'.($then !== '' ? " && {$then}" : ''));
            $removed = true;

            return $output;
        } finally {
            File::deleteDirectory($directory);
            if (! $removed) {
                instant_remote_process(['rm -f '.$remote], $server, false);
            }
        }
    }

    /** Command (on the server) that checks out the repository into $destination in $container. */
    public static function checkoutCommand(string $container, string $destination): string
    {
        $destination = escapeshellarg($destination);

        return self::exec($container, "rm -rf -- {$destination} && bash ".self::DIR.'/git-checkout.sh '.$destination.' '.self::DIR.'/config');
    }

    /** Command that prints "Commit of <GC_RESOLVE>: <commit>". */
    public static function resolveCommand(string $container): string
    {
        return self::exec($container, 'bash '.self::DIR.'/git-checkout.sh --resolve '.self::DIR.'/config');
    }

    /** Command that deletes the credentials of the checkout in $container. */
    public static function forgetCredentialsCommand(string $container): string
    {
        return self::exec($container, 'rm -f '.self::DIR.'/token '.self::DIR.'/key '.self::DIR.'/config');
    }

    /** Command that prints a file of $container in base64, on one line (or fails without it). */
    public static function readCommand(string $container, string $path): string
    {
        return self::exec($container, 'set -o pipefail; base64 < '.escapeshellarg($path).' | tr -d "\n"');
    }

    /**
     * Command that prints each of the files $paths of $container on a line: its path, a tab and
     * its content in base64 (nothing after the tab when it is not a file).
     *
     * @param  list<string>  $paths
     */
    public static function readFilesCommand(string $container, array $paths): string
    {
        $script = 'for file in "$@"; do printf "%s\t" "$file"; if [ -f "$file" ]; then base64 < "$file" | tr -d "\n"; fi; printf "\n"; done';

        return self::exec($container, 'bash -c '.escapeshellarg($script).' read-files '.implode(' ', array_map('escapeshellarg', $paths)));
    }

    /**
     * The files printed by readFilesCommand(), by path (null when it is not a file).
     *
     * @return array<string, ?string>
     */
    public static function parseFiles(string $output): array
    {
        $files = [];
        foreach (preg_split('/\R/', $output) as $line) {
            if (! str_contains($line, "\t")) {
                continue;
            }
            [$path, $encoded] = explode("\t", $line, 2);
            $content = $encoded === '' ? false : base64_decode($encoded, true);
            $files[$path] = $content === false ? null : $content;
        }

        return $files;
    }

    /** Separate the parts of the output of readComposeContext()'s trips to the server. */
    private const HOSTS_MARK = '--- known hosts ---';

    private const MERGE_MARK = '--- merged compose file ---';

    /** The commit printed by the --resolve command, if any. */
    public static function resolvedCommit(string $output): ?string
    {
        return preg_match('/Commit of .*?: ([0-9a-f]{40}(?:[0-9a-f]{24})?)/', $output, $match) ? $match[1] : null;
    }

    /**
     * Reads $path of the repository (at the tip of its branch) in a short-lived helper container
     * on $server: what "Load Compose file" shows.
     */
    public function readFile(Server $server, string $path): ?string
    {
        $path = '/'.ltrim($path, '/');
        $container = 'hostrema-git-'.new Cuid2;
        $helper = config('constants.coolify.helper_image').':'.instanceSettings()->helper_version;
        // At most fifteen minutes: the container goes away even if this request dies.
        instant_remote_process(['docker run -d --rm --name '.escapeshellarg($container).' --entrypoint sleep '.escapeshellarg($helper).' 900'], $server);
        try {
            $this->install($server, $container, $this->settings(['sparse' => [$path]]));
            try {
                instant_remote_process([self::checkoutCommand($container, '/artifacts/compose')], $server);
            } finally {
                $this->rememberFrom($server, $container);
            }
            $content = instant_remote_process([self::readCommand($container, "/artifacts/compose{$path}")], $server, false);

            return $content === null || $content === '' ? null : base64_decode($content, true);
        } finally {
            instant_remote_process(['docker rm -f '.escapeshellarg($container).' >/dev/null 2>&1 || true'], $server, false);
        }
    }

    /**
     * What "Load Compose file" reads, at the tip of the branch, in a short-lived helper container
     * on $server: the compose file of the application, merged by Docker Compose with the files
     * the user chose next to it; the files of the repository (the other compose files, the
     * projects of other roots); the .env files of the base directory, its root. Only those files
     * are fetched, with the submodule that holds the application, if any: the files of the other
     * submodules are seen by the deployments, which check them out.
     *
     * @param  list<string>  $extra  the files chosen to merge over $location, from the base directory
     * @return array{content: ?string, paths: list<string>, submodules: list<string>, merged: list<string>, env: array<string, string>, populated: list<string>}
     */
    public function readComposeContext(Server $server, string $baseDirectory, string $location, array $extra, array $holders = []): array
    {
        $compose = ComposeFiles::fromRoot($baseDirectory, $location);
        $root = trim($baseDirectory, '/');
        $repository = '/artifacts/compose';
        $container = 'hostrema-git-'.new Cuid2;
        $helper = config('constants.coolify.helper_image').':'.instanceSettings()->helper_version;
        $started = false;
        $removed = false;
        try {
            $checkout = function (array $paths, array $submodules) use ($server, $container, $repository, $helper, &$started): array {
                // The first trip starts the helper container: at most fifteen minutes, it goes away even if this request dies.
                $before = $started ? '' : 'docker run -d --rm --name '.escapeshellarg($container).' --entrypoint sleep '.escapeshellarg($helper).' 900 >/dev/null';
                $started = true;
                $hosts = self::DIR.'/known_hosts';
                try {
                    // The checkout, its listing and the host keys it met, in the trip that installs it.
                    $output = (string) $this->install($server, $container, $this->settings(['sparse' => array_map(fn (string $path) => "/{$path}", $paths), 'submodules' => $submodules]), null, $before,
                        self::checkoutCommand($container, $repository).' && '.self::exec($container, ComposeFiles::listCommand($repository))
                        .' && echo '.escapeshellarg(self::HOSTS_MARK).' && '.self::exec($container, 'if [ -f '.escapeshellarg($hosts).' ]; then base64 < '.escapeshellarg($hosts).' | tr -d "\n"; fi'));
                } catch (\Throwable $error) {
                    // The host keys met before it failed stay trusted.
                    $this->rememberFrom($server, $container);
                    throw $error;
                }
                [$listing, $known] = array_pad(explode(self::HOSTS_MARK, $output, 2), 2, '');
                if (trim($known) !== '') {
                    $this->remember((string) base64_decode(trim($known), true));
                }

                return ComposeFiles::parseListing($listing);
            };
            // The listing comes without the contents of the files: the files chosen, the usual .env
            // files of the root and the submodules that held the application last time come in
            // the first checkout; another one only for what the listing shows beyond them.
            $modules = array_values(array_filter($holders, fn ($holder) => is_string($holder) && trim($holder, '/') !== ''));
            $sparse = array_values(array_unique([
                $compose, '.gitmodules',
                ...array_map(fn (string $file) => ComposeFiles::fromRoot($baseDirectory, $file), $extra),
                ...array_map(fn (string $name) => ltrim("{$root}/{$name}", '/'), RepositoryEnvironment::USUAL_FILES),
                ...array_merge([], ...array_map(fn (string $holder) => ComposeFiles::prefixes($holder), $modules)),
            ]));
            $tree = $checkout($sparse, $modules);
            // The application lives in a submodule (a project of its own): that one, level by level.
            while (($holder = ComposeFiles::holder($compose, $tree['submodules'])) !== null && ! in_array($holder, $modules, true)
                && $this->application->settings?->is_git_submodules_enabled && count($modules) < 8) {
                $modules[] = $holder;
                $sparse = array_values(array_unique([...$sparse, ...ComposeFiles::prefixes($holder)]));
                $tree = $checkout($sparse, $modules);
            }
            $discovered = ComposeFiles::discover($tree['paths'], $compose, $tree['submodules']);
            $merged = ComposeFiles::chosen($extra, $discovered['next'], $baseDirectory);
            $envFiles = array_values(array_filter($tree['paths'], fn (string $path) => RepositoryEnvironment::isEnvFile($path) && ComposeFiles::directoryOf($path) === $root));
            $missing = array_values(array_filter([...$merged, ...$envFiles], fn (string $path) => ! in_array($path, $sparse, true) && ComposeFiles::holder($path, $modules) === null));
            if ($missing !== []) {
                $sparse = [...$sparse, ...$missing];
                $checkout($sparse, $modules);
            }
            // The files, the merge and the end of the helper container in one trip.
            $wanted = array_values(array_unique([...($merged === [] ? [$compose] : []), ...$envFiles]));
            $command = ($wanted === [] ? 'true' : self::readFilesCommand($container, array_map(fn (string $path) => "{$repository}/{$path}", $wanted)));
            if ($merged !== []) {
                $files = array_map(fn (string $path) => "{$repository}/{$path}", [$compose, ...$merged]);
                $command .= ' && echo '.escapeshellarg(self::MERGE_MARK).' && '.self::exec($container, ComposeFiles::mergeCommand(rtrim("{$repository}/{$root}", '/'), $files));
            }
            try {
                $output = (string) instant_remote_process([$command.'; status=$?; docker rm -f '.escapeshellarg($container).' >/dev/null 2>&1; exit $status'], $server);
            } catch (\Throwable $error) {
                throw $merged === [] ? $error : new RuntimeException('Docker Compose could not merge '.implode(', ', $merged).' over '.$compose.': '.$error->getMessage(), 0, $error);
            }
            $removed = true;
            [$listed, $content] = $merged === [] ? [$output, null] : array_pad(explode(self::MERGE_MARK, $output, 2), 2, '');
            $read = self::parseFiles($listed);
            if ($merged === []) {
                $content = $read["{$repository}/{$compose}"] ?? null;
            } else {
                $content = trim((string) $content);
            }
            $env = [];
            foreach ($envFiles as $path) {
                $env[basename($path)] = (string) ($read["{$repository}/{$path}"] ?? '');
            }

            return ['content' => $content, 'paths' => $tree['paths'], 'submodules' => $tree['submodules'], 'merged' => $merged, 'env' => $env, 'populated' => $tree['populated']];
        } finally {
            if (! $removed) {
                instant_remote_process(['docker rm -f '.escapeshellarg($container).' >/dev/null 2>&1 || true'], $server, false);
            }
        }
    }

    /**
     * Keeps the host keys the checkout in $container trusted on first use.
     *
     * @return list<array{host: string, type: string, fingerprint: string}>
     */
    public function rememberFrom(Server $server, string $container): array
    {
        $encoded = instant_remote_process([self::readCommand($container, self::DIR.'/known_hosts')], $server, false);

        return $encoded ? $this->remember((string) base64_decode($encoded, true)) : [];
    }

    /**
     * Keeps the host keys of $knownHosts that the application did not trust yet. Only plain lines
     * of hosts and keys are kept: no markers, options, wildcards or hashed names.
     *
     * @return list<array{host: string, type: string, fingerprint: string}> the keys trusted now
     */
    public function remember(string $knownHosts): array
    {
        $trusted = self::entries((string) $this->application->git_known_hosts);
        $new = array_diff_key(self::entries($knownHosts), $trusted);
        if ($new === []) {
            return [];
        }
        $this->application->forceFill(['git_known_hosts' => implode("\n", array_keys($trusted + $new))."\n"])->saveQuietly();

        return array_values($new);
    }

    /**
     * The host keys the application trusts.
     *
     * @return list<array{host: string, type: string, fingerprint: string}>
     */
    public function trusted(): array
    {
        return array_values(self::entries((string) $this->application->git_known_hosts));
    }

    /**
     * The hosts of $knownHosts whose keys are pinned (the published keys of the providers):
     * nothing else may be trusted for them.
     *
     * @return list<string>
     */
    public static function pinnedHostsIn(string $knownHosts): array
    {
        $pinned = array_column(self::entries(self::PINNED_KNOWN_HOSTS), 'host');
        $hosts = [];
        foreach (self::entries($knownHosts) as $entry) {
            foreach (explode(',', $entry['host']) as $host) {
                $name = preg_replace('/^\[(.*)\]:\d+$/', '$1', $host);
                if (in_array($name, $pinned, true)) {
                    $hosts[] = $host;
                }
            }
        }

        return array_values(array_unique($hosts));
    }

    /** Forgets every host key the application trusted on first use. */
    public function forget(): void
    {
        $this->application->forceFill(['git_known_hosts' => null])->save();
    }

    /**
     * Well-formed lines of a known_hosts file, with what they say.
     *
     * @return array<string, array{host: string, type: string, fingerprint: string}>
     */
    public static function entries(string $knownHosts): array
    {
        $entries = [];
        foreach (preg_split('/\R/', $knownHosts) as $line) {
            $line = trim($line);
            if (! preg_match('/^([A-Za-z0-9._\-\[\]:,]+) ('.self::KEY_TYPES.') ([A-Za-z0-9+\/]+={0,2})$/', $line, $match)) {
                continue;
            }
            $blob = base64_decode($match[3], true);
            if ($blob === false || $blob === '') {
                continue;
            }
            $entries[$line] = [
                'host' => $match[1],
                'type' => $match[2],
                'fingerprint' => 'SHA256:'.rtrim(base64_encode(hash('sha256', $blob, true)), '='),
            ];
        }

        return $entries;
    }

    private static function knownHostsFile(string $knownHosts): string
    {
        $lines = array_keys(self::entries($knownHosts));

        return $lines === [] ? '' : implode("\n", $lines)."\n";
    }

    private static function commit(?string $commit): string
    {
        $commit = trim((string) $commit);

        return ($commit === '' || strtoupper($commit) === 'HEAD') ? '' : $commit;
    }

    /**
     * The URL of a repository that is not on a Git source, and the SSH port of its host when the
     * URL cannot carry it (user@host:path). A URL with a scheme is used as it is: convertGitUrl()
     * reads the port of http://host:3000/owner/app.git as an SSH port and breaks the URL.
     *
     * @return array{0: string, 1: string}
     */
    private function repositoryUrl(): array
    {
        $raw = trim((string) $this->application->git_repository);
        if (preg_match('#^[a-z][a-z0-9+.-]*://#i', $raw)) {
            return [$raw, ''];
        }
        ['repository' => $repository, 'port' => $port] = $this->application->customRepository();
        $ports = '';
        if ((int) $port !== 22 && (int) $port > 0 && ! str_contains($repository, '://')
            && preg_match('/^(?:[^@\/]+@)?([A-Za-z0-9._-]+):/', $repository, $match)) {
            $ports = $match[1].'='.(int) $port;
        }

        return [$repository, $ports];
    }

    /** @param  array<string, array{0: string, 1: int}>  $files */
    private static function archive(string $path, array $files): string
    {
        $tar = new PharData($path);
        $tar->addEmptyDir('.hostrema-git');
        $tar['.hostrema-git']->chmod(0700);
        foreach ($files as $name => [$content, $mode]) {
            $tar->addFromString(".hostrema-git/{$name}", $content);
            $tar[".hostrema-git/{$name}"]->chmod($mode);
        }
        unset($tar);
        chmod($path, 0600);

        return $path;
    }

    /** $command run by bash in $container, quoted for the shell of the server (any quotes in it). */
    public static function exec(string $container, string $command): string
    {
        return 'docker exec '.escapeshellarg($container).' bash -c '.escapeshellarg($command);
    }
}
