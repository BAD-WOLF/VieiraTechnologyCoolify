<?php

namespace App\Services\Platform;

use App\Models\Application;
use Symfony\Component\Yaml\Yaml;

/**
 * The .env files of the root of a Docker Compose application, read with the hierarchies that load
 * them, and never turned into something else:
 *
 * - Docker Compose fills ${VAR} in the compose file from the environment, then from the .env of
 *   the root, then from the default of the file (${VAR:-default}). The variables the platform
 *   creates for them start with the value Docker Compose would use and follow the .env until the
 *   user changes them: their value then wins, as an environment variable does.
 * - Applications load their own .env files in an order of their own: .env, .env.local,
 *   .env.<environment>, .env.<environment>.local, the later winning, real environment variables
 *   winning over all (Symfony, Vite, Next.js, dotenv-flow, Rails...). The application keeps
 *   loading them; the configuration only shows what they give, from which file, and what only
 *   files it does not load for its environment define.
 */
final class RepositoryEnvironment
{
    /** Variables that name the environment, as applications pick their .env.<environment>. */
    public const NAME_VARIABLES = ['APP_ENV', 'NODE_ENV', 'RAILS_ENV', 'RACK_ENV'];

    /** The .env files applications usually have, read with the compose file without a second checkout. */
    public const USUAL_FILES = [
        '.env', '.env.local',
        '.env.dev', '.env.dev.local', '.env.development', '.env.development.local',
        '.env.prod', '.env.prod.local', '.env.production', '.env.production.local',
        '.env.test', '.env.test.local', '.env.staging', '.env.staging.local',
    ];

    /** Names whose values the configuration does not show. */
    private const SENSITIVE = '/(PASS|SECRET|TOKEN|PRIVATE|CREDENTIAL|SALT|(^|_)KEYS?(_|$))/i';

    /** Examples of .env files, which nothing loads. */
    private const TEMPLATES = '/\.(example|dist|sample|template|tpl)$/';

    public static function isEnvFile(string $path): bool
    {
        return (bool) preg_match('/^\.env(\..+)?$/', basename($path));
    }

    /**
     * The variables of a .env file: KEY=value, "export KEY=value", quoted values (also on several
     * lines), comments.
     *
     * @return array<string, string>
     */
    public static function parse(string $content): array
    {
        return array_map(fn (array $entry) => $entry['value'], self::entries($content));
    }

    /**
     * The variables of a .env file with how they were written: in single quotes (literal),
     * Docker Compose does not fill ${VAR} in the value.
     *
     * @return array<string, array{value: string, literal: bool}>
     */
    public static function entries(string $content): array
    {
        $entries = [];
        $lines = preg_split('/\R/', $content);
        $count = count($lines);
        for ($i = 0; $i < $count; $i++) {
            $line = trim($lines[$i]);
            if ($line === '' || str_starts_with($line, '#') || ! preg_match('/^(?:export\s+)?([A-Za-z_][A-Za-z0-9_.]*)\s*=\s*(.*)$/', $line, $match)) {
                continue;
            }
            [$key, $rest] = [$match[1], $match[2]];
            $literal = false;
            if ($rest !== '' && ($rest[0] === '"' || $rest[0] === "'")) {
                $quote = $rest[0];
                $literal = $quote === "'";
                $value = substr($rest, 1);
                while (($end = self::closing($value, $quote)) === null && $i + 1 < $count) {
                    $value .= "\n".$lines[++$i];
                }
                $value = $end === null ? $value : substr($value, 0, $end);
                if ($quote === '"') {
                    $value = strtr($value, ['\\n' => "\n", '\\"' => '"', '\\\\' => '\\']);
                }
            } else {
                $value = trim((string) preg_replace('/\s+#.*$/', '', $rest));
            }
            $entries[$key] = ['value' => $value, 'literal' => $literal];
        }

        return $entries;
    }

    /**
     * The variables Docker Compose fills in a compose file (${VAR}, ${VAR:-default}, $VAR; not
     * $$VAR), with the defaults the file gives them.
     *
     * @return array<string, list<string>>
     */
    public static function references(string $compose): array
    {
        $references = [];
        preg_match_all('/(?<!\$)\$(?:\{([A-Za-z_][A-Za-z0-9_]*)(?:(:?[-?+])([^}]*))?\}|([A-Za-z_][A-Za-z0-9_]*))/', $compose, $matches, PREG_SET_ORDER);
        foreach ($matches as $match) {
            $name = ($match[1] ?? '') !== '' ? $match[1] : ($match[4] ?? '');
            if ($name === '') {
                continue;
            }
            $references[$name] ??= [];
            if (in_array($match[2] ?? '', [':-', '-'], true) && ! in_array($match[3], $references[$name], true)) {
                $references[$name][] = $match[3];
            }
        }
        ksort($references);

        return $references;
    }

    /**
     * The .env files an application loads for $environment, the later winning: .env.local is not
     * loaded for tests, so that they run alike everywhere.
     *
     * @return list<string>
     */
    public static function chain(?string $environment): array
    {
        $chain = ['.env'];
        if ($environment !== 'test') {
            $chain[] = '.env.local';
        }
        if ($environment !== null && $environment !== '') {
            $chain[] = ".env.{$environment}";
            $chain[] = ".env.{$environment}.local";
        }

        return $chain;
    }

    /**
     * The environment of a service (environment:, in either form) as a map.
     *
     * @return array<string, ?string>
     */
    public static function serviceEnvironment(array $service): array
    {
        $environment = [];
        foreach ((array) ($service['environment'] ?? []) as $key => $value) {
            if (is_int($key)) {
                [$name, $setting] = array_pad(explode('=', (string) $value, 2), 2, null);
                $environment[$name] = $setting;
            } else {
                $environment[(string) $key] = $value === null ? null : (is_bool($value) ? ($value ? 'true' : 'false') : (string) $value);
            }
        }

        return $environment;
    }

    /**
     * $value with its variables as Docker Compose fills them: the environment (the variables of
     * the application), then the .env of the root, then the default of the file.
     *
     * @param  array<string, string>  $dotenv
     * @param  array<string, ?string>  $variables
     */
    public static function resolve(string $value, array $dotenv, array $variables): string
    {
        return (string) preg_replace_callback('/\$\{([A-Za-z_][A-Za-z0-9_]*)(?:(:?[-?])([^}]*))?\}|\$([A-Za-z_][A-Za-z0-9_]*)/', function (array $match) use ($dotenv, $variables) {
            $name = $match[1] !== '' ? $match[1] : ($match[4] ?? '');
            $set = $variables[$name] ?? $dotenv[$name] ?? null;
            $operator = $match[2] ?? '';
            $default = $match[3] ?? '';

            return match ($operator) {
                ':-' => ($set === null || $set === '') ? $default : $set,
                '-' => $set ?? $default,
                default => $set ?? '',
            };
        }, $value);
    }

    /**
     * The variable that names the environment of a service, with its value.
     *
     * @param  array<string, string>  $dotenv
     * @param  array<string, ?string>  $variables
     * @return array{variable: string, value: string}|null
     */
    public static function environmentName(array $service, array $dotenv, array $variables): ?array
    {
        $environment = self::serviceEnvironment($service);
        foreach (self::NAME_VARIABLES as $name) {
            if (array_key_exists($name, $environment) && $environment[$name] !== null) {
                $value = self::resolve($environment[$name], $dotenv, $variables);
                if ($value !== '') {
                    return ['variable' => $name, 'value' => $value];
                }
            }
        }

        return null;
    }

    /**
     * What the .env files of the root give, for the configuration (values of secrets hidden):
     *
     * - compose: each variable Docker Compose fills in the compose file, where its value comes
     *   from (variables: Environment Variables; .env: the .env of the root; default: the file).
     * - services: for each service that names its environment (APP_ENV=prod...), the .env files
     *   its application loads for it, in their order, the values they set and what wins over
     *   them, and the variables only files it does not load set (FRONTEND_UI_DOMAIN only in
     *   .env.dev while APP_ENV is prod).
     *
     * @param  array<string, string>  $files  contents by name, in the root
     * @param  string  $compose  the compose file (merged)
     * @param  array<string, ?string>  $variables  the variables of the application
     * @return array{files: array<string, array<string, string>>, compose: array<string, array<string, mixed>>, services: array<string, array<string, mixed>>}
     */
    public static function report(array $files, string $compose, array $variables): array
    {
        $parsed = [];
        foreach ($files as $name => $content) {
            $parsed[(string) $name] = self::parse((string) $content);
        }
        ksort($parsed);
        $dotenv = $parsed['.env'] ?? [];
        $report = ['files' => [], 'compose' => [], 'services' => []];
        foreach ($parsed as $file => $values) {
            $shown = [];
            foreach ($values as $key => $value) {
                $shown[$key] = self::display($key, $value);
            }
            $report['files'][$file] = $shown;
        }
        foreach (self::references($compose) as $name => $defaults) {
            if (array_key_exists($name, $variables)) {
                $value = (string) $variables[$name];
                $from = 'variables';
            } elseif (array_key_exists($name, $dotenv)) {
                $value = $dotenv[$name];
                $from = '.env';
            } elseif ($defaults !== []) {
                $value = $defaults[0];
                $from = 'default';
            } else {
                $value = '';
                $from = null;
            }
            $report['compose'][$name] = [
                'from' => $from, 'display' => self::display($name, $value),
                'same_as_dotenv' => $from === 'variables' && array_key_exists($name, $dotenv) && $dotenv[$name] === $value,
            ];
        }
        try {
            $definition = Yaml::parse($compose);
        } catch (\Throwable) {
            $definition = [];
        }
        foreach ((array) (is_array($definition) ? ($definition['services'] ?? []) : []) as $service => $settings) {
            $name = self::environmentName((array) $settings, $dotenv, $variables);
            if ($name === null) {
                continue;
            }
            $chain = self::chain($name['value']);
            $environment = self::serviceEnvironment((array) $settings);
            $values = [];
            foreach ($chain as $file) {
                foreach ($parsed[$file] ?? [] as $key => $value) {
                    $values[$key] = ['display' => self::display($key, $value), 'file' => $file];
                }
            }
            foreach (array_keys($values) as $key) {
                if (array_key_exists($key, $environment)) {
                    $values[$key]['over'] = 'compose';
                } elseif (array_key_exists($key, $variables)) {
                    $values[$key]['over'] = 'variables';
                }
            }
            $elsewhere = [];
            foreach ($parsed as $file => $fileValues) {
                if (in_array($file, $chain, true) || preg_match(self::TEMPLATES, $file)) {
                    continue;
                }
                foreach (array_keys($fileValues) as $key) {
                    if (! isset($values[$key]) && ! array_key_exists($key, $environment) && ! array_key_exists($key, $variables)) {
                        $elsewhere[$key][] = $file;
                    }
                }
            }
            ksort($values);
            ksort($elsewhere);
            $report['services'][(string) $service] = [
                'variable' => $name['variable'], 'value' => $name['value'],
                'chain' => array_map(fn (string $file) => ['file' => $file, 'present' => isset($parsed[$file])], $chain),
                'values' => $values, 'elsewhere' => $elsewhere,
            ];
        }

        return $report;
    }

    /** A value as the configuration shows it: secrets and passwords in URLs hidden. */
    public static function display(string $key, string $value): string
    {
        if (preg_match(self::SENSITIVE, $key)) {
            return $value === '' ? '' : '••••';
        }

        return (string) preg_replace('#(://[^:/@\s]*:)[^@\s]*@#', '$1••••@', $value);
    }

    /**
     * The variables of ${VAR} of the compose file the .env of the root sets get the value Docker
     * Compose would use (the .env before the default of the file), as the .env writes it
     * (literal in single quotes, on several lines), and follow the .env from then on, until the
     * user changes them: their value then wins. Followed: created now, adopted before and not
     * changed since, or as the compose file left them (empty, or its default).
     *
     * @param  string  $dotenv  the .env of the root
     * @param  list<string>  $before  the variables of the application before the compose file was read
     * @param  string  $compose  the compose file
     * @return list<string> the variables that took the value of the .env
     */
    public static function adopt(Application $application, string $dotenv, array $before, string $compose): array
    {
        $entries = self::entries($dotenv);
        $references = self::references($compose);
        $followed = ComposeAnalysis::fresh($application, 'followed');
        $followed = is_array($followed) ? $followed : [];
        $adopted = [];
        foreach ($application->environment_variables()->get() as $variable) {
            $key = (string) $variable->key;
            if (! isset($entries[$key], $references[$key])) {
                continue;
            }
            // As the variables keep values: without spaces around.
            $value = trim($entries[$key]['value']);
            $wanted = ['value' => $value, 'literal' => $entries[$key]['literal'], 'multiline' => str_contains($value, "\n")];
            $current = ['value' => (string) $variable->value, 'literal' => (bool) $variable->is_literal, 'multiline' => (bool) $variable->is_multiline];
            $following = isset($followed[$key]) && hash_equals((string) $followed[$key], self::fingerprint($current));
            // Empty is how the compose file leaves ${VAR} (stored empty or not at all), or its default.
            $untouched = ! $current['literal'] && ! $current['multiline']
                && ($current['value'] === '' || in_array($current['value'], $references[$key], true));
            if (in_array($key, $before, true) && ! $following && ! $untouched) {
                continue;
            }
            if ($current !== $wanted) {
                $variable->value = $wanted['value'];
                $variable->is_literal = $wanted['literal'];
                $variable->is_multiline = $wanted['multiline'];
                $variable->save();
                $adopted[] = $key;
            }
            $followed[$key] = self::fingerprint($wanted);
        }
        ComposeAnalysis::put($application, 'followed', $followed);

        return $adopted;
    }

    /**
     * The env_file entries of a service Docker Compose can load from the checkout, in their
     * order: relative to the base directory (the project directory of the deployments) and in the
     * repository, or not required. The others exist only where the repository was cloned by hand
     * (a .env.local), or outside it: Docker Compose would stop on them.
     *
     * @param  list<string>  $paths  the files of the checkout, from the root of the repository
     * @return array{kept: list<mixed>, skipped: list<string>}
     */
    public static function envFiles(mixed $declared, string $baseDirectory, array $paths): array
    {
        $kept = [];
        $skipped = [];
        foreach ($declared === null ? [] : (is_array($declared) && ! array_is_list($declared) ? [$declared] : (array) $declared) as $entry) {
            $path = is_array($entry) ? (string) ($entry['path'] ?? '') : (string) $entry;
            if ($path === '') {
                continue;
            }
            $required = ! is_array($entry) || ! in_array($entry['required'] ?? true, [false, 'false'], true);
            $file = str_starts_with($path, '/') ? null : self::normalize(trim($baseDirectory, '/').'/'.$path);
            if ($file !== null && (in_array($file, $paths, true) || ! $required)) {
                $kept[] = $entry;
            } else {
                $skipped[] = $path;
            }
        }

        return ['kept' => $kept, 'skipped' => $skipped];
    }

    /**
     * The env_file of each service for a deployment: those Docker Compose can load from the
     * checkout (envFiles()), in their order, then the environment file of the application, last:
     * its values win over the files of the repository, as the variables of the application do
     * everywhere; the environment of the service in the compose file still wins over all of them.
     *
     * @param  array<string, mixed>  $services
     * @param  list<string>  $paths  the files of the checkout, from the root of the repository
     * @return array{0: array<string, mixed>, 1: list<string>} the services, what to say in the log
     */
    public static function withEnvFiles(array $services, string $baseDirectory, array $paths, string $applicationEnv): array
    {
        $notices = [];
        foreach ($services as $name => $service) {
            if (! is_array($service)) {
                continue;
            }
            ['kept' => $kept, 'skipped' => $skipped] = self::envFiles($service['env_file'] ?? null, $baseDirectory, $paths);
            if ($skipped !== []) {
                $notices[] = "Service {$name}: env_file ".implode(', ', $skipped).' is not in the repository at this commit (it exists only where the repository was cloned by hand): not loaded. Set its variables in Environment Variables.';
            }
            $services[$name]['env_file'] = [...$kept, $applicationEnv];
        }

        return [$services, $notices];
    }

    /** @return array<string, ?string> the variables of the application (not of previews) */
    public static function variables(Application $application): array
    {
        return $application->environment_variables()->where('is_preview', false)->get()
            ->mapWithKeys(fn ($variable) => [(string) $variable->key => $variable->value === null ? null : (string) $variable->value])
            ->all();
    }

    /** @param  array{value: string, literal: bool, multiline: bool}  $state */
    private static function fingerprint(array $state): string
    {
        return hash_hmac('sha256', json_encode($state), (string) config('app.key'));
    }

    /** A path without . and .. (null when it leaves the repository). */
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

        return $parts === [] ? null : implode('/', $parts);
    }

    private static function closing(string $value, string $quote): ?int
    {
        $length = strlen($value);
        for ($position = 0; $position < $length; $position++) {
            if ($quote === '"' && $value[$position] === '\\') {
                $position++;

                continue;
            }
            if ($value[$position] === $quote) {
                return $position;
            }
        }

        return null;
    }
}
