<?php

namespace App\Services\Platform;

use App\Models\Application;
use Symfony\Component\Yaml\Exception\ParseException;
use Symfony\Component\Yaml\Yaml;

/**
 * The files of the repository of a Docker Compose application, as its containers see them:
 * which bind mounts need them on the server (so the repository is preserved there), where the
 * files the platform generates go so they never replace a file of the repository, and how the
 * copy on the server follows each commit (resources/scripts/sync-repository.sh).
 */
final class RepositoryFiles
{
    /** The generated Docker Compose file, next to the repository's (same relative paths). */
    public const COMPOSE = '.hostrema-compose';

    /** The environment file of the application, when the repository has a .env of its own. */
    public const ENV = '.hostrema.env';

    /** The list of the files of the last deployment, on the server. */
    public const MANIFEST = '.hostrema-files';

    /**
     * Bind mounts of paths of the repository (relative sources). Docker Compose resolves them from
     * the project directory, which deployments set to the base directory (--project-directory),
     * as the parser of Coolify does; $composeDirectory is for a project directory elsewhere.
     * Named volumes, absolute and home paths are not mounts of the repository.
     * "path" is relative to the base directory ('' is the base directory itself); "inside" is
     * false for a path above it.
     *
     * @param  string  $composeDirectory  directory of the Compose file, relative to the base directory
     * @return list<array{service: string, source: string, target: string, path: string, inside: bool}>
     */
    public static function mounts(array $compose, string $composeDirectory = ''): array
    {
        $mounts = [];
        foreach ((array) ($compose['services'] ?? []) as $service => $definition) {
            foreach ((array) data_get($definition, 'volumes', []) as $volume) {
                [$source, $target] = self::bind($volume);
                if ($source === null || ! preg_match('#^\.\.?(/|$)#', $source)) {
                    continue;
                }
                $path = self::normalize(trim($composeDirectory, '/').'/'.$source);
                $mounts[] = [
                    'service' => (string) $service,
                    'source' => $source,
                    'target' => (string) $target,
                    'path' => $path ?? '',
                    'inside' => $path !== null,
                ];
            }
        }

        return $mounts;
    }

    /** Directory of a Docker Compose file of the repository, relative to the base directory. */
    public static function directoryOf(string $location): string
    {
        $directory = trim(dirname('/'.ltrim($location, '/')), '/');

        return $directory === '.' ? '' : $directory;
    }

    /** Where the generated Docker Compose file is, relative to the base directory. */
    public static function generatedCompose(string $location, int $pullRequestId = 0): string
    {
        $directory = self::directoryOf($location);

        return '/'.($directory === '' ? '' : "$directory/").addPreviewDeploymentSuffix(self::COMPOSE, $pullRequestId).'.yaml';
    }

    /**
     * Services that load the repository's environment file also load the application's, after
     * it: its values still win, as when it replaced the repository's file.
     *
     * @param  string  $repositoryEnv  path relative to the base directory, e.g. ".env"
     * @param  string  $applicationEnv  path relative to the base directory
     */
    public static function withApplicationEnvFile(array $compose, string $composeDirectory, string $repositoryEnv, string $applicationEnv): array
    {
        $relative = self::relative(trim($composeDirectory, '/'), $applicationEnv);
        foreach ((array) ($compose['services'] ?? []) as $service => $definition) {
            if (! is_array($definition) || ! isset($definition['env_file'])) {
                continue;
            }
            $files = is_array($definition['env_file']) ? array_values($definition['env_file']) : [$definition['env_file']];
            $result = [];
            foreach ($files as $file) {
                $result[] = $file;
                $path = is_array($file) ? ($file['path'] ?? null) : $file;
                if (is_string($path) && self::normalize(trim($composeDirectory, '/').'/'.$path) === self::normalize($repositoryEnv)) {
                    $result[] = $relative;
                }
            }
            $compose['services'][$service]['env_file'] = $result;
        }

        return $compose;
    }

    /**
     * Command (run on the server) that copies the checkout of $helper into $directory from a
     * throwaway container that mounts only $directory.
     */
    public static function syncCommand(string $helper, string $workdir, string $directory, string $image): string
    {
        $inner = 'set -o pipefail; tar -C '.escapeshellarg($workdir).' -cf - . | docker run --rm -i --network none'
            .' -v '.escapeshellarg($directory.':/repo').' --entrypoint bash '.escapeshellarg($image)
            .' -c "$(cat '.GitCheckout::DIR.'/sync-repository.sh)" sync-repository /repo';

        return 'docker exec '.escapeshellarg($helper).' bash -c '.escapeshellarg($inner);
    }

    /** Where a preview mounts a path of the repository, as the parser writes it (-pr-N added). */
    public static function previewTarget(string $source, string $directory, int $pullRequestId): string
    {
        return addPreviewDeploymentSuffix(replaceLocalSource(str($source), str($directory))->value(), $pullRequestId);
    }

    /**
     * Where a deployment keeps its files on the server. A preview of a Docker Compose application
     * has a directory of its own, the one the parser mounts for "." (-pr-N added): its copy of the
     * repository, its Docker Compose files and its environment file never replace those of the
     * main deployment.
     */
    public static function serverDirectory(Application $application, int $pullRequestId = 0): string
    {
        $directory = $application->workdir();
        if ($pullRequestId === 0 || $application->build_pack !== 'dockercompose' || $application->settings?->is_raw_compose_deployment_enabled) {
            return $directory;
        }

        return addPreviewDeploymentSuffix($directory, $pullRequestId);
    }

    /**
     * The copies a preview needs besides its own directory: the parser mounts each other path of
     * the repository at <directory>/<path>-pr-N, next to the files of the main deployment.
     *
     * @param  list<array{source: string, path: string}>  $mounts  mounts inside the base directory
     * @return array<string, string> target on the server => its path in the checkout, relative to the base directory
     */
    public static function previewCopies(array $mounts, string $directory, int $pullRequestId): array
    {
        $own = addPreviewDeploymentSuffix($directory, $pullRequestId);
        $copies = [];
        foreach ($mounts as $mount) {
            $target = self::previewTarget($mount['source'], $directory, $pullRequestId);
            if ($target !== $own && ! array_key_exists($target, $copies)) {
                $copies[$target] = $mount['path'];
            }
        }

        return $copies;
    }

    /**
     * The bind sources of the parsed Docker Compose file of a preview that are its own inside the
     * directory of the application ($directory/...-pr-N): what to remove with it.
     *
     * @return list<string>
     */
    public static function previewSources(array $compose, string $directory, int $pullRequestId): array
    {
        $suffix = '-pr-'.$pullRequestId;
        $sources = [];
        foreach ((array) ($compose['services'] ?? []) as $definition) {
            foreach ((array) data_get($definition, 'volumes', []) as $volume) {
                [$source] = self::bind($volume);
                if (is_string($source) && str_starts_with($source, $directory.'/') && str_ends_with($source, $suffix)) {
                    $sources[] = $source;
                }
            }
        }

        return array_values(array_unique($sources));
    }

    /**
     * What a preview of $application leaves on the server, to remove with it: its own directory
     * and, inside the directory of the application, the paths the parser mounted for it (-pr-N
     * added) and its Docker Compose files. Never a path the main deployment mounts.
     *
     * @param  list<string>  $recorded  bind sources its deployments recorded (previewSources)
     * @return array{directory: ?string, paths: list<string>} paths relative to the directory of the application
     */
    public static function previewLeftovers(Application $application, int $pullRequestId, array $recorded = []): array
    {
        if ($pullRequestId === 0 || $application->build_pack !== 'dockercompose') {
            return ['directory' => null, 'paths' => []];
        }
        $directory = $application->workdir();
        $suffix = '-pr-'.$pullRequestId;
        try {
            $compose = Yaml::parse((string) $application->docker_compose_raw);
        } catch (ParseException) {
            $compose = null;
        }
        $mounts = array_values(array_filter(self::mounts(is_array($compose) ? $compose : []), fn (array $mount) => $mount['inside']));
        // What the main deployment mounts, relative to the directory of the application.
        $main = array_column($mounts, 'path');
        $candidates = [
            ...$recorded,
            // Deployments made before they were recorded.
            ...array_map(fn (array $mount) => self::previewTarget($mount['source'], $directory, $pullRequestId), $mounts),
            $directory.'/'.addPreviewDeploymentSuffix('docker-compose', $pullRequestId).'.yaml',
            $directory.self::generatedCompose((string) $application->docker_compose_location, $pullRequestId),
        ];
        $paths = [];
        foreach ($candidates as $path) {
            if (! is_string($path) || ! str_starts_with($path, $directory.'/')) {
                continue;
            }
            $relative = self::normalize(substr($path, strlen($directory) + 1));
            if ($relative === null || $relative === '' || in_array($relative, $main, true)
                || (! str_ends_with($relative, $suffix) && ! str_ends_with($relative, $suffix.'.yaml'))) {
                continue;
            }
            $paths[] = $relative;
        }

        return ['directory' => addPreviewDeploymentSuffix($directory, $pullRequestId), 'paths' => array_values(array_unique($paths))];
    }

    /**
     * Commands (run on the server) that remove what previewLeftovers() found: the directory of the
     * preview, then the paths inside the directory of the application from a throwaway container
     * that mounts only that directory, so a link the containers of the application made there
     * never points the removal elsewhere.
     *
     * @param  array{directory: ?string, paths: list<string>}  $leftovers
     * @return list<string>
     */
    public static function removeCommands(string $directory, array $leftovers, string $image): array
    {
        $commands = [];
        if ($leftovers['directory'] !== null) {
            $commands[] = 'rm -rf -- '.escapeshellarg($leftovers['directory']);
        }
        if ($leftovers['paths'] !== []) {
            $commands[] = 'test -d '.escapeshellarg($directory).' && docker run --rm --network none -v '.escapeshellarg($directory.':/repo')
                .' --entrypoint rm '.escapeshellarg($image).' -rf -- '.implode(' ', array_map(fn (string $path) => escapeshellarg('/repo/'.$path), $leftovers['paths']));
        }

        return $commands;
    }

    /**
     * Command (run on the server) that copies one mounted path of the checkout of $helper
     * (directory or file) to $target, from a throwaway container that mounts only the place it
     * goes to: what a preview deployment mounts (the parser adds -pr-N to each path).
     */
    public static function mountCopyCommand(string $helper, string $from, string $target, string $image): string
    {
        $run = 'docker run --rm -i --network none';
        $script = '"$(cat '.GitCheckout::DIR.'/sync-repository.sh)" sync-repository';
        $inner = 'set -o pipefail; if [ -d '.escapeshellarg($from).' ]; then '
            .'tar -C '.escapeshellarg($from).' -cf - . | '.$run.' -v '.escapeshellarg($target.':/repo').' --entrypoint bash '.escapeshellarg($image)." -c {$script} /repo; "
            .'else '.$run.' -v '.escapeshellarg(dirname($target).':/repo').' --entrypoint bash '.escapeshellarg($image)." -c {$script} --file ".escapeshellarg(basename($target)).' /repo < '.escapeshellarg($from).'; fi';

        return 'docker exec '.escapeshellarg($helper).' bash -c '.escapeshellarg($inner);
    }

    /**
     * Command (run on the server) that prints which of $paths exist in the checkout.
     *
     * @param  list<string>  $paths  relative to $workdir
     */
    public static function presentCommand(string $helper, string $workdir, array $paths): string
    {
        $inner = 'cd '.escapeshellarg($workdir).' || exit 1; for path in '
            .implode(' ', array_map(fn (string $path) => escapeshellarg($path === '' ? '.' : $path), $paths))
            .'; do if [ -e "$path" ] || [ -L "$path" ]; then printf "%s\n" "$path"; fi; done';

        return 'docker exec '.escapeshellarg($helper).' bash -c '.escapeshellarg($inner);
    }

    /** @return array{0: ?string, 1: ?string} the source and target of a bind mount */
    private static function bind(mixed $volume): array
    {
        if (is_string($volume)) {
            $parts = explode(':', $volume);

            return count($parts) >= 2 ? [$parts[0], $parts[1]] : [null, null];
        }
        if (is_array($volume) && ($volume['type'] ?? 'bind') === 'bind' && is_string($volume['source'] ?? null)) {
            return [$volume['source'], $volume['target'] ?? null];
        }

        return [null, null];
    }

    /** "a/./b/../c" is "a/c"; null when the path goes above its start. */
    private static function normalize(string $path): ?string
    {
        $parts = [];
        foreach (explode('/', $path) as $part) {
            if ($part === '' || $part === '.') {
                continue;
            }
            if ($part === '..') {
                if ($parts === []) {
                    return null;
                }
                array_pop($parts);

                continue;
            }
            $parts[] = $part;
        }

        return implode('/', $parts);
    }

    /** $to (relative to the base directory) as seen from $from. */
    private static function relative(string $from, string $to): string
    {
        $from = $from === '' ? [] : explode('/', (string) self::normalize($from));
        $to = explode('/', (string) self::normalize($to));
        while ($from !== [] && $to !== [] && $from[0] === $to[0]) {
            array_shift($from);
            array_shift($to);
        }

        return implode('/', [...array_fill(0, count($from), '..'), ...($to === [] ? ['.'] : $to)]) ?: '.';
    }
}
