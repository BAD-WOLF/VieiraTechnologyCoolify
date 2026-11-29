<?php

namespace App\Services\Platform;

/**
 * Why the Composer dependencies of a PHP repository are missing in a container, told from the
 * files of the repository (composer.json, composer.lock) and the Composer of the container. It
 * explains, and never changes composer.json, composer.lock or what the container installs: the
 * Dockerfile and the repository stay in the user's hands.
 */
final class ComposerDiagnosis
{
    /**
     * Packages of composer.lock that a Composer of $major cannot install: their
     * composer-plugin-api requirement excludes it (Composer 2 has plugin API 2.x, Composer 1 has 1.x).
     *
     * @return list<array{name: string, version: string, constraint: string}>
     */
    public static function incompatiblePackages(array $lock, int $major): array
    {
        $found = [];
        foreach ([...(array) ($lock['packages'] ?? []), ...(array) ($lock['packages-dev'] ?? [])] as $package) {
            $constraint = data_get($package, 'require.composer-plugin-api');
            if (is_string($constraint) && ! self::allowsMajor($constraint, $major)) {
                $found[] = ['name' => (string) ($package['name'] ?? '?'), 'version' => (string) ($package['version'] ?? '?'), 'constraint' => $constraint];
            }
        }

        return $found;
    }

    /** Whether some version of $major satisfies a Composer version constraint. */
    public static function allowsMajor(string $constraint, int $major): bool
    {
        foreach (["$major.0.0", "$major.0.1", "$major.1.0", "$major.2.0", "$major.3.0", "$major.6.0", "$major.9.0", "$major.99.0"] as $version) {
            if (self::satisfies($version, $constraint)) {
                return true;
            }
        }

        return false;
    }

    public static function satisfies(string $version, string $constraint): bool
    {
        foreach (preg_split('/\s*\|\|?\s*/', trim($constraint)) as $alternative) {
            $alternative = trim(preg_replace(['/@\w+/', '/([<>=!~^]+)\s+/'], ['', '$1'], $alternative));
            if (preg_match('/^(\S+)\s+-\s+(\S+)$/', $alternative, $range)) {
                $alternative = ">={$range[1]} <={$range[2]}";
            }
            $terms = preg_split('/(?<![<>=!~^])[\s,]+/', $alternative, -1, PREG_SPLIT_NO_EMPTY);
            if ($terms !== [] && collect($terms)->every(fn (string $term) => self::term($version, $term))) {
                return true;
            }
        }

        return false;
    }

    /** The major version in "Composer version 2.11.2 2025-01-01 ...". */
    public static function composerMajor(string $versionOutput): ?int
    {
        return preg_match('/Composer (?:version )?(\d+)\.\d+/', $versionOutput, $match) ? (int) $match[1] : null;
    }

    /**
     * What to tell when $autoload is missing in the container of $service.
     *
     * @param  array{source: string, target: string}  $mount
     */
    public static function missingDependencies(string $service, array $mount, string $autoload, ?string $composerVersion, ?array $lock): string
    {
        $message = "Service {$service}: {$autoload} does not exist in the container, so the dependencies of composer.json are not installed there. "
            ."The repository is mounted at {$mount['target']} ({$mount['source']}), over whatever the image installed in that directory: "
            .'install them where the container sees them (for example, composer install when the container starts), or in the image, in a directory the mount does not cover.';
        $major = $composerVersion === null ? null : self::composerMajor($composerVersion);
        if ($composerVersion === null) {
            $message .= ' The container has no composer command.';
        } elseif ($major !== null && $lock !== null && ($incompatible = self::incompatiblePackages($lock, $major)) !== []) {
            $list = collect($incompatible)->map(fn (array $package) => "{$package['name']} {$package['version']} (composer-plugin-api {$package['constraint']})")->implode(', ');
            $names = collect($incompatible)->pluck('name')->unique()->implode(' ');
            $message .= " composer.lock has packages that Composer {$major} cannot install: {$list}, and the container has ".trim(strtok($composerVersion, "\n"))
                .": composer install stops on them. Update them in the repository (composer update {$names} --with-all-dependencies) or use a Composer that accepts them in the image. The platform never changes composer.json or composer.lock.";
        }

        return $message;
    }

    private static function term(string $version, string $term): bool
    {
        if (in_array($term, ['*', 'x', 'X'], true)) {
            return true;
        }
        if (! preg_match('/^(\^|~|>=|<=|>|<|!=|==|=)?v?(\d+(?:\.(?:\d+|[*xX])){0,3})(?:-[\w.]+)?$/', $term, $match)) {
            return false;
        }
        [$operator, $bound] = [$match[1], $match[2]];
        if (preg_match('/\.[*xX]/', $bound)) {
            $prefix = preg_replace('/\.[*xX].*$/', '', $bound);

            return $version === $prefix || str_starts_with($version, "$prefix.");
        }
        $parts = array_map('intval', explode('.', $bound));
        $lower = self::version($parts);

        return match ($operator) {
            '^' => version_compare($version, $lower, '>=') && version_compare($version, self::caretUpper($parts), '<'),
            '~' => version_compare($version, $lower, '>=') && version_compare($version, self::tildeUpper($parts), '<'),
            '>=' => version_compare($version, $lower, '>='),
            '<=' => version_compare($version, $lower, '<='),
            '>' => version_compare($version, $lower, '>'),
            '<' => version_compare($version, $lower, '<'),
            '!=' => version_compare($version, $lower, '!='),
            default => count($parts) < 3
                ? $version === implode('.', $parts) || str_starts_with($version, implode('.', $parts).'.')
                : version_compare($version, $lower, '=='),
        };
    }

    private static function version(array $parts): string
    {
        return implode('.', array_slice([...$parts, 0, 0, 0], 0, 3));
    }

    private static function caretUpper(array $parts): string
    {
        [$major, $minor, $patch] = array_slice([...$parts, 0, 0, 0], 0, 3);
        if ($major > 0 || count($parts) === 1) {
            return ($major + 1).'.0.0';
        }
        if ($minor > 0 || count($parts) === 2) {
            return '0.'.($minor + 1).'.0';
        }

        return '0.0.'.($patch + 1);
    }

    private static function tildeUpper(array $parts): string
    {
        $parts = array_values($parts);
        if (count($parts) === 1) {
            return ($parts[0] + 1).'.0.0';
        }
        $kept = array_slice($parts, 0, count($parts) - 1);
        $kept[count($kept) - 1]++;

        return self::version($kept);
    }
}
