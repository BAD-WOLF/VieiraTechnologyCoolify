<?php

namespace App\Services\Platform;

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
     * Bind mounts of paths of the repository (relative sources, which Docker Compose resolves
     * from the directory of the Compose file). Named volumes, absolute and home paths are not.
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
