<?php

namespace App\Services\Platform;

use App\Models\Application;
use RuntimeException;

/**
 * The Docker Compose files of a repository, the way Docker Compose finds and combines them.
 *
 * The compose file of an application lives in a directory, its root: the other compose files
 * there (compose.override.yaml, compose.prod.yaml...) can be merged over it, in the order Docker
 * Compose merges them (-f one -f other), by Docker Compose itself, when the user chooses them.
 * Another directory with a compose file of its own (a project of a monorepo, a submodule) is
 * another root, with its own files and its own .env: it runs as an application of its own, never
 * merged into this one, where its relative paths and its variables would mean something else.
 */
final class ComposeFiles
{
    /** The files Docker Compose looks for in a directory, in its order. */
    public const DEFAULT_NAMES = ['compose.yaml', 'compose.yml', 'docker-compose.yaml', 'docker-compose.yml'];

    /** The files "docker compose up" merges over the default one by itself. */
    public const OVERRIDE_NAMES = ['compose.override.yaml', 'compose.override.yml', 'docker-compose.override.yaml', 'docker-compose.override.yml'];

    public static function isCompose(string $path): bool
    {
        return (bool) preg_match('/^(docker-)?compose(\.[^\/]+)?\.ya?ml$/', basename($path));
    }

    /**
     * The compose files around the one of the application: those next to it, which can be merged
     * over it (an override first, as Docker Compose takes it), and the projects of other
     * directories, each with its own root.
     *
     * @param  list<string>  $paths  the files of the repository, from its root
     * @param  string  $location  the compose file of the application, from the root of the repository
     * @param  list<string>  $submodules  the paths of the submodules of the repository
     * @return array{next: list<string>, projects: list<array{root: string, compose: string, files: list<string>, submodule: ?string}>}
     */
    public static function discover(array $paths, string $location, array $submodules = []): array
    {
        $location = ltrim($location, '/');
        $directory = self::directory($location);
        $byDirectory = [];
        foreach ($paths as $path) {
            $path = ltrim((string) $path, '/');
            if ($path !== '' && self::isCompose($path)) {
                $byDirectory[self::directory($path)][] = $path;
            }
        }
        $next = array_values(array_filter(array_unique($byDirectory[$directory] ?? []), fn (string $path) => $path !== $location));
        usort($next, fn (string $a, string $b) => [! self::isOverride($a), $a] <=> [! self::isOverride($b), $b]);

        // The innermost submodule holds a directory.
        $modules = array_values(array_filter(array_map(fn (string $module) => trim($module, '/'), $submodules)));
        usort($modules, fn (string $a, string $b) => strlen($b) <=> strlen($a));
        $projects = [];
        foreach ($byDirectory as $root => $files) {
            $root = (string) $root;
            if ($root === $directory) {
                continue;
            }
            $compose = null;
            foreach (self::DEFAULT_NAMES as $name) {
                if (in_array(self::join($root, $name), $files, true)) {
                    $compose = self::join($root, $name);
                    break;
                }
            }
            // Only variants of a compose file that is not there: not a project of its own.
            if ($compose === null) {
                continue;
            }
            $files = array_values(array_unique($files));
            sort($files);
            $submodule = null;
            foreach ($modules as $module) {
                if ($root === $module || str_starts_with($root, "{$module}/")) {
                    $submodule = $module;
                    break;
                }
            }
            $projects[] = ['root' => $root, 'compose' => $compose, 'files' => $files, 'submodule' => $submodule];
        }
        usort($projects, fn (array $a, array $b) => strcmp($a['root'], $b['root']));

        return ['next' => $next, 'projects' => $projects];
    }

    public static function isOverride(string $path): bool
    {
        return in_array(basename($path), self::OVERRIDE_NAMES, true);
    }

    /**
     * The files the user chose to merge over the compose file, from the base directory, as
     * docker_compose_location (/compose.override.yaml).
     *
     * @return list<string>
     */
    public static function selection(Application $application): array
    {
        $files = json_decode((string) $application->docker_compose_extra_files, true);

        return is_array($files) ? array_values(array_filter($files, fn ($file) => is_string($file) && $file !== '')) : [];
    }

    /**
     * Of the files chosen (from the base directory), those still next to the compose file, in the
     * order Docker Compose merges them: the order of discover().
     *
     * @param  list<string>  $chosen  from the base directory
     * @param  list<string>  $next  from the root of the repository (discover())
     * @return list<string> from the root of the repository
     */
    public static function chosen(array $chosen, array $next, string $baseDirectory): array
    {
        $wanted = array_map(fn (string $file) => self::fromRoot($baseDirectory, $file), $chosen);

        return array_values(array_filter($next, fn (string $path) => in_array($path, $wanted, true)));
    }

    /** A path from the base directory (/compose.yaml), from the root of the repository (app/compose.yaml). */
    public static function fromRoot(string $baseDirectory, string $path): string
    {
        return ltrim(self::join(trim($baseDirectory, '/'), ltrim($path, '/')), '/');
    }

    /** A path from the root of the repository, from the base directory (/compose.yaml). */
    public static function fromBase(string $baseDirectory, string $path): string
    {
        $base = trim($baseDirectory, '/');

        return '/'.ltrim($base !== '' && str_starts_with($path, "{$base}/") ? substr($path, strlen($base) + 1) : $path, '/');
    }

    /**
     * The command (where the files are) that merges $files, the first one the compose file of
     * the application, with Docker Compose: its rules, without resolving variables or paths, which
     * the deployment resolves as for one file.
     *
     * @param  list<string>  $files
     */
    public static function mergeCommand(string $projectDirectory, array $files): string
    {
        return 'docker compose --project-directory '.escapeshellarg($projectDirectory)
            .implode('', array_map(fn (string $file) => ' -f '.escapeshellarg($file), $files))
            .' config --no-interpolate --no-path-resolution --no-normalize';
    }

    /**
     * What the repository has around the compose file of the application, kept with it: what the
     * configuration shows (the compose files, the .env files of its root).
     *
     * @param  array<string, mixed>  $repository
     */
    public static function remember(Application $application, array $repository): void
    {
        ComposeAnalysis::put($application, 'repository', [...$repository, 'checked_at' => now()->toIso8601String()]);
    }

    /** @return array<string, mixed> what remember() kept */
    public static function of(Application $application): array
    {
        $analysis = json_decode((string) $application->compose_analysis, true);

        return is_array($analysis['repository'] ?? null) ? $analysis['repository'] : [];
    }

    /**
     * "Load Compose file": the compose file of the application at the tip of its branch, merged
     * with the files chosen next to it, applied (apply()).
     *
     * @return array{parsedServices: mixed, initialDockerComposeLocation: ?string}
     */
    public static function load(Application $application): array
    {
        $analysis = json_decode((string) $application->compose_analysis, true);
        $context = GitCheckout::for($application)->readComposeContext(
            $application->destination->server, (string) $application->base_directory, (string) $application->docker_compose_location, self::selection($application),
            is_array($analysis['holders'] ?? null) ? $analysis['holders'] : []
        );
        if (blank($context['content'])) {
            $path = rtrim((string) $application->base_directory, '/').$application->docker_compose_location;
            throw new RuntimeException("Docker Compose file not found at: {$path}<br><br>Check if you used the right extension (.yaml or .yml) in the compose file name.");
        }

        return self::apply($application, $context);
    }

    /**
     * Uses what was read of the repository (by load() or by a deployment, from its checkout): the
     * compose file (merged); the values of the .env of its root for the variables of ${VAR} in
     * it; what is around it, for the configuration. The projects found before in submodules not
     * checked out now (Load Compose file checks out only the one of the application) stay.
     *
     * @param  array{content: ?string, paths: list<string>, submodules: list<string>, populated?: list<string>, merged: list<string>, env: array<string, string>}  $context
     * @return array{parsedServices: mixed, initialDockerComposeLocation: ?string, adopted: list<string>, projects: list<array<string, mixed>>}
     */
    public static function apply(Application $application, array $context): array
    {
        $base = (string) $application->base_directory;
        $content = (string) $context['content'];
        $before = $application->environment_variables()->pluck('key')->map(fn ($key) => (string) $key)->all();
        $result = $application->applyComposeFile($content);
        $adopted = RepositoryEnvironment::adopt($application, (string) ($context['env']['.env'] ?? ''), $before, $content);
        $discovered = self::discover($context['paths'], self::fromRoot($base, (string) $application->docker_compose_location), $context['submodules']);
        $populated = $context['populated'] ?? [];
        $unseen = array_values(array_filter($context['submodules'], fn (string $submodule) => ! in_array($submodule, $populated, true)));
        $seen = array_column($discovered['projects'], 'root');
        foreach ((array) (self::of($application)['projects'] ?? []) as $project) {
            if (is_array($project) && in_array($project['submodule'] ?? null, $unseen, true) && ! in_array($project['root'] ?? null, $seen, true)) {
                $discovered['projects'][] = $project;
            }
        }
        usort($discovered['projects'], fn (array $a, array $b) => strcmp((string) $a['root'], (string) $b['root']));
        // The submodules that hold the application: Load Compose file checks them out at once next time.
        ComposeAnalysis::put($application, 'holders', self::holders(self::fromRoot($base, (string) $application->docker_compose_location), $context['submodules']));
        self::remember($application, [
            'next' => array_map(fn (string $path) => self::fromBase($base, $path), $discovered['next']),
            'merged' => array_map(fn (string $path) => self::fromBase($base, $path), $context['merged']),
            'projects' => $discovered['projects'],
            'unseen' => array_values(array_filter($unseen, fn (string $submodule) => self::holder(self::fromRoot($base, (string) $application->docker_compose_location), [$submodule]) === null)),
            'environment' => RepositoryEnvironment::report($context['env'], $content, RepositoryEnvironment::variables($application)),
        ]);

        return [...$result, 'adopted' => $adopted, 'projects' => $discovered['projects']];
    }

    /**
     * The application of another project of the repository ($project, of discover()) in the
     * environment of $application: the same repository, branch, source and server, its root as
     * the base directory. Nothing else is shared: its variables come from its own compose and
     * .env files, its domains are its own.
     *
     * @param  array{root: string, compose: string, files?: list<string>, submodule: ?string}  $project
     */
    public static function projectApplication(Application $application, array $project): ?Application
    {
        [$base, $location] = self::projectLocation($project);

        return Application::query()
            ->where('environment_id', $application->environment_id)
            ->where('git_repository', $application->git_repository)
            ->where('git_branch', $application->git_branch)
            ->where('build_pack', 'dockercompose')
            ->where('base_directory', $base)
            ->where('docker_compose_location', $location)
            ->first();
    }

    /**
     * Creates the application of $project (projectApplication()), unless it exists. The plan of
     * the team and the server are checked as for any new application.
     *
     * @param  array{root: string, compose: string, files?: list<string>, submodule: ?string}  $project
     */
    public static function createProjectApplication(Application $application, array $project): Application
    {
        if ($existing = self::projectApplication($application, $project)) {
            return $existing;
        }
        [$base, $location] = self::projectLocation($project);
        $created = Application::create([
            'name' => mb_substr("{$application->name} ({$project['root']})", 0, 255),
            'git_repository' => $application->git_repository,
            'git_branch' => $application->git_branch,
            'repository_project_id' => $application->repository_project_id,
            'build_pack' => 'dockercompose',
            'base_directory' => $base,
            'docker_compose_location' => $location,
            'ports_exposes' => $application->ports_exposes ?: '80',
            'environment_id' => $application->environment_id,
            'destination_id' => $application->destination_id,
            'destination_type' => $application->destination_type,
            'source_id' => $application->source_id,
            'source_type' => $application->source_type,
            'private_key_id' => $application->private_key_id,
        ]);
        $settings = $created->settings;
        // A submodule has to be checked out for its files to be there.
        $settings->is_git_submodules_enabled = $project['submodule'] !== null || (bool) $application->settings?->is_git_submodules_enabled;
        $settings->is_git_lfs_enabled = (bool) $application->settings?->is_git_lfs_enabled;
        $settings->is_git_shallow_clone_enabled = (bool) $application->settings?->is_git_shallow_clone_enabled;
        $settings->save();
        if ($project['submodule'] !== null) {
            // Its first Load Compose file checks the submodule out at once.
            ComposeAnalysis::put($created, 'holders', [$project['submodule']]);
        }

        return $created;
    }

    /**
     * @param  array{root: string, compose: string}  $project
     * @return array{0: string, 1: string} base directory, compose file from it
     */
    private static function projectLocation(array $project): array
    {
        $root = trim((string) $project['root'], '/');

        return ['/'.$root, self::fromBase($root, (string) $project['compose'])];
    }

    /** Separates the two parts of listCommand(). */
    private const LISTING_MARK = '--- populated submodules ---';

    /**
     * The command (where the checkout is) that lists the files of the repository and of its
     * submodules that are checked out (their paths after the mark), the others as submodules.
     */
    public static function listCommand(string $repository): string
    {
        $git = 'git -c core.quotepath=false -C '.escapeshellarg($repository);

        return "{$git} ls-files --stage --recurse-submodules && echo ".escapeshellarg(self::LISTING_MARK)
            ." && {$git} submodule foreach --recursive --quiet ".escapeshellarg('echo "$displaypath"');
    }

    /**
     * The files and the submodules of the output of listCommand(); populated: the submodules
     * whose files it lists.
     *
     * @return array{paths: list<string>, submodules: list<string>, populated: list<string>}
     */
    public static function parseListing(string $output): array
    {
        $paths = [];
        $submodules = [];
        $populated = [];
        $after = false;
        foreach (preg_split('/\R/', trim($output)) as $line) {
            if ($line === self::LISTING_MARK) {
                $after = true;

                continue;
            }
            if ($after) {
                $line = trim($line, "/ \t");
                if ($line !== '' && ! str_starts_with($line, '"')) {
                    $populated[] = $line;
                }

                continue;
            }
            // Names Git quotes (control characters, quotes) are not read.
            if (! preg_match('/^(\d{6}) [0-9a-f]+ \d\t([^"].*)$/', $line, $match)) {
                continue;
            }
            $match[1] === '160000' ? $submodules[] = $match[2] : $paths[] = $match[2];
        }

        return [
            'paths' => array_values(array_unique($paths)),
            'submodules' => array_values(array_unique([...$populated, ...$submodules])),
            'populated' => array_values(array_unique($populated)),
        ];
    }

    /** The innermost of $submodules that holds $path (a path from the root of the repository). */
    public static function holder(string $path, array $submodules): ?string
    {
        $path = trim($path, '/');
        $holder = null;
        foreach ($submodules as $submodule) {
            $submodule = trim((string) $submodule, '/');
            if ($submodule !== '' && str_starts_with($path, "{$submodule}/") && strlen($submodule) > strlen((string) $holder)) {
                $holder = $submodule;
            }
        }

        return $holder;
    }

    /**
     * The submodules of $submodules that hold $path, the outermost first.
     *
     * @return list<string>
     */
    public static function holders(string $path, array $submodules): array
    {
        $holders = array_values(array_filter(array_map(fn ($submodule) => trim((string) $submodule, '/'), $submodules), fn (string $submodule) => $submodule !== '' && str_starts_with(trim($path, '/'), "{$submodule}/")));
        usort($holders, fn (string $a, string $b) => strlen($a) <=> strlen($b));

        return array_values(array_unique($holders));
    }

    /**
     * A path and the directories that hold it (a/b/c: a, a/b, a/b/c).
     *
     * @return list<string>
     */
    public static function prefixes(string $path): array
    {
        $prefixes = [];
        $current = '';
        foreach (array_filter(explode('/', trim($path, '/')), fn (string $part) => $part !== '') as $part) {
            $current = $current === '' ? $part : "{$current}/{$part}";
            $prefixes[] = $current;
        }

        return $prefixes;
    }

    /** The directory of a path from the root of the repository ('' for the root). */
    public static function directoryOf(string $path): string
    {
        return self::directory(ltrim($path, '/'));
    }

    private static function directory(string $path): string
    {
        $directory = dirname($path);

        return $directory === '.' ? '' : $directory;
    }

    private static function join(string $directory, string $name): string
    {
        return $directory === '' ? $name : "{$directory}/{$name}";
    }
}
