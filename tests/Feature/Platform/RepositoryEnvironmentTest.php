<?php

/*
 * The .env files of the root of a Docker Compose application, with the hierarchies that load
 * them: Docker Compose fills ${VAR} from the variables of the application, then from the .env of
 * the root, then from the default of the file; applications load .env, .env.local,
 * .env.<environment>, .env.<environment>.local, the later winning. The variables the compose file
 * creates take the value of the .env and follow it until the user changes them; the files of the
 * application are only shown (values of secrets hidden).
 */

use App\Models\Application;
use App\Models\Project;
use App\Models\Server;
use App\Models\StandaloneDocker;
use App\Models\Team;
use App\Services\Platform\RepositoryEnvironment;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Visus\Cuid2\Cuid2;

uses(RefreshDatabase::class);

function environmentApplication(string $compose = "services:\n  app:\n    image: app\n"): Application
{
    $team = Team::factory()->create();
    $server = Server::forceCreate(['uuid' => (string) new Cuid2, 'name' => 'node', 'ip' => '10.0.0.9', 'team_id' => $team->id, 'private_key_id' => 1]);
    $destination = StandaloneDocker::withoutEvents(fn () => StandaloneDocker::forceCreate(['uuid' => (string) new Cuid2, 'name' => 'd', 'network' => 'n', 'server_id' => $server->id]));
    $project = Project::forceCreate(['uuid' => (string) new Cuid2, 'name' => 'P', 'team_id' => $team->id]);

    return Application::create([
        'name' => 'app', 'git_repository' => 'https://github.com/owner/app', 'git_branch' => 'main', 'build_pack' => 'dockercompose', 'ports_exposes' => '80',
        'docker_compose_location' => '/compose.yaml', 'docker_compose_raw' => $compose,
        'environment_id' => $project->environments()->first()->id, 'destination_id' => $destination->id, 'destination_type' => StandaloneDocker::class,
    ]);
}

function environmentVariable(Application $application, string $key): ?\App\Models\EnvironmentVariable
{
    return $application->environment_variables()->where('key', $key)->first();
}

it('reads .env files as applications and Docker Compose write them', function () {
    $content = implode("\n", [
        '# comment',
        'PLAIN=value # a comment',
        'export EXPORTED=yes',
        'EMPTY=',
        'DOUBLE="with \"quotes\" and\nescape"',
        "SINGLE='\$NOT_FILLED'",
        'MULTI="first',
        'second"',
        'HASH="a # not a comment"',
        'not a variable',
        '1INVALID=x',
        'DOTTED.NAME=ok',
    ]);

    expect(RepositoryEnvironment::parse($content))->toBe([
        'PLAIN' => 'value', 'EXPORTED' => 'yes', 'EMPTY' => '', 'DOUBLE' => "with \"quotes\" and\nescape", 'SINGLE' => '$NOT_FILLED',
        'MULTI' => "first\nsecond", 'HASH' => 'a # not a comment', 'DOTTED.NAME' => 'ok',
    ])->and(RepositoryEnvironment::entries($content)['SINGLE']['literal'])->toBeTrue()
        ->and(RepositoryEnvironment::entries($content)['DOUBLE']['literal'])->toBeFalse()
        ->and(RepositoryEnvironment::isEnvFile('app/.env.prod.local'))->toBeTrue()
        ->and(RepositoryEnvironment::isEnvFile('.envrc'))->toBeFalse()
        ->and(RepositoryEnvironment::isEnvFile('config/env'))->toBeFalse();
});

it('loads the files of an environment in their order, without .env.local for tests', function () {
    expect(RepositoryEnvironment::chain('prod'))->toBe(['.env', '.env.local', '.env.prod', '.env.prod.local'])
        ->and(RepositoryEnvironment::chain('test'))->toBe(['.env', '.env.test', '.env.test.local'])
        ->and(RepositoryEnvironment::chain(null))->toBe(['.env', '.env.local']);
});

it('fills variables as Docker Compose does: the application, then the .env, then the default', function () {
    $dotenv = ['FROM_DOTENV' => 'dotenv', 'EMPTY' => ''];

    expect(RepositoryEnvironment::resolve('${FROM_DOTENV:-default}', $dotenv, []))->toBe('dotenv')
        ->and(RepositoryEnvironment::resolve('${FROM_DOTENV:-default}', $dotenv, ['FROM_DOTENV' => 'mine']))->toBe('mine')
        ->and(RepositoryEnvironment::resolve('${MISSING:-default}', $dotenv, []))->toBe('default')
        ->and(RepositoryEnvironment::resolve('${EMPTY:-default}', $dotenv, []))->toBe('default')
        ->and(RepositoryEnvironment::resolve('${EMPTY-default}', $dotenv, []))->toBe('')
        ->and(RepositoryEnvironment::resolve('$FROM_DOTENV/x', $dotenv, []))->toBe('dotenv/x')
        ->and(RepositoryEnvironment::environmentName(['environment' => ['APP_ENV=${APP_ENV:-prod}']], ['APP_ENV' => 'dev'], []))->toBe(['variable' => 'APP_ENV', 'value' => 'dev'])
        ->and(RepositoryEnvironment::environmentName(['environment' => ['NODE_ENV' => 'production']], [], []))->toBe(['variable' => 'NODE_ENV', 'value' => 'production'])
        ->and(RepositoryEnvironment::environmentName(['environment' => ['OTHER' => 'x']], [], []))->toBeNull()
        ->and(RepositoryEnvironment::references("a: \${A:-1}\nb: \$\$B \${C}\nc: \$D-\${A-2} \${E:?missing}"))->toBe(['A' => ['1', '2'], 'C' => [], 'D' => [], 'E' => []]);
});

it('shows what each file gives a service for its environment, what wins over it, and what only other files set', function () {
    $files = [
        '.env' => "APP_ENV=dev\nAPP_SECRET=synthetic-secret\nDATABASE_URL=\"postgresql://app:synthetic-password@database:5432/app\"\nTRUSTED_HOSTS=example.com\n",
        '.env.dev' => "FRONTEND_UI_DOMAIN=http://localhost:5173\nTRUSTED_HOSTS=localhost\n",
        '.env.test' => "KERNEL_CLASS='App\\Kernel'\n",
        '.env.dist' => "ONLY_IN_TEMPLATE=x\n",
    ];
    $compose = "services:\n  app:\n    build: .\n    environment:\n      APP_ENV: prod\n      DATABASE_URL: \${DATABASE_URL:-postgresql://app:default-pw@database/app}\n      MAILER_DSN: \${MAILER_DSN:-null://null}\n  database:\n    image: postgres\n    environment:\n      POSTGRES_PASSWORD: \${POSTGRES_PASSWORD:-synthetic}\n";

    $report = RepositoryEnvironment::report($files, $compose, ['DATABASE_URL' => 'postgresql://app:synthetic-password@database:5432/app', 'TRUSTED_HOSTS' => 'example.org']);
    $app = $report['services']['app'];

    expect(array_keys($report['services']))->toBe(['app'])
        ->and($app['variable'])->toBe('APP_ENV')->and($app['value'])->toBe('prod')
        ->and($app['chain'])->toBe([
            ['file' => '.env', 'present' => true], ['file' => '.env.local', 'present' => false],
            ['file' => '.env.prod', 'present' => false], ['file' => '.env.prod.local', 'present' => false],
        ])
        ->and($app['values']['APP_ENV'])->toBe(['display' => 'dev', 'file' => '.env', 'over' => 'compose'])
        ->and($app['values']['APP_SECRET'])->toBe(['display' => '••••', 'file' => '.env'])
        ->and($app['values']['DATABASE_URL']['display'])->toBe('postgresql://app:••••@database:5432/app')
        ->and($app['values']['TRUSTED_HOSTS'])->toBe(['display' => 'example.com', 'file' => '.env', 'over' => 'variables'])
        ->and($app['elsewhere'])->toBe(['FRONTEND_UI_DOMAIN' => ['.env.dev'], 'KERNEL_CLASS' => ['.env.test']])
        ->and($report['files']['.env']['APP_SECRET'])->toBe('••••')
        ->and(json_encode($report))->not->toContain('synthetic-secret')->not->toContain('synthetic-password')
        ->and($report['compose']['DATABASE_URL'])->toBe(['from' => 'variables', 'display' => 'postgresql://app:••••@database:5432/app', 'same_as_dotenv' => true])
        ->and($report['compose']['MAILER_DSN'])->toBe(['from' => 'default', 'display' => 'null://null', 'same_as_dotenv' => false])
        ->and($report['compose']['POSTGRES_PASSWORD'])->toBe(['from' => 'default', 'display' => '••••', 'same_as_dotenv' => false]);
});

it('loads the files of the environment the .env or the variables of the application name', function () {
    $files = ['.env' => "APP_ENV=prod\n", '.env.dev' => "ONLY_DEV=1\n", '.env.staging' => "ONLY_STAGING=1\n"];
    $compose = "services:\n  app:\n    environment:\n      - APP_ENV=\${APP_ENV:-dev}\n";

    expect(RepositoryEnvironment::report($files, $compose, [])['services']['app']['elsewhere'])->toBe(['ONLY_DEV' => ['.env.dev'], 'ONLY_STAGING' => ['.env.staging']])
        ->and(RepositoryEnvironment::report($files, $compose, ['APP_ENV' => 'staging'])['services']['app']['values'])->toHaveKey('ONLY_STAGING')
        ->and(RepositoryEnvironment::report([], $compose, [])['services']['app']['value'])->toBe('dev')
        ->and(RepositoryEnvironment::report($files, 'not: [valid', [])['services'])->toBe([]);
});

it('gives the variables of the compose file the value of the .env, and follows it until the user changes them', function () {
    $compose = "services:\n  app:\n    environment:\n      APP_URL: \${APP_URL}\n      MAILER_DSN: \${MAILER_DSN:-null://null}\n      PRIVATE: \${PRIVATE:-x}\n      CERT: \${CERT}\n";
    $application = environmentApplication($compose);
    $application->environment_variables()->create(['key' => 'MAILER_DSN', 'value' => 'null://null', 'is_preview' => false]);
    $application->environment_variables()->create(['key' => 'MINE', 'value' => 'mine', 'is_preview' => false]);
    $before = ['MAILER_DSN', 'MINE'];
    foreach (['APP_URL' => null, 'PRIVATE' => 'x', 'CERT' => null] as $key => $value) {
        $application->environment_variables()->create(['key' => $key, 'value' => $value, 'is_preview' => false]);
    }
    $dotenv = "APP_URL=https://app.example.com\nMAILER_DSN=smtp://mailer:1025\nPRIVATE='\$literal'\nCERT=\"line one\nline two\"\nMINE=from-dotenv\n";

    $adopted = RepositoryEnvironment::adopt($application, $dotenv, $before, $compose);

    expect($adopted)->toEqualCanonicalizing(['APP_URL', 'MAILER_DSN', 'PRIVATE', 'CERT'])
        ->and(environmentVariable($application, 'APP_URL')->value)->toBe('https://app.example.com')
        ->and(environmentVariable($application, 'MAILER_DSN')->value)->toBe('smtp://mailer:1025')
        ->and(environmentVariable($application, 'PRIVATE')->value)->toBe('$literal')
        ->and(environmentVariable($application, 'PRIVATE')->is_literal)->toBeTrue()
        ->and(environmentVariable($application, 'CERT')->value)->toBe("line one\nline two")
        ->and(environmentVariable($application, 'CERT')->is_multiline)->toBeTrue()
        ->and(environmentVariable($application, 'MINE')->value)->toBe('mine');

    // The .env changes: the variables follow it.
    $dotenv = str_replace('https://app.example.com', 'https://www.example.com', $dotenv);
    expect(RepositoryEnvironment::adopt($application->fresh(), $dotenv, ['APP_URL', 'MAILER_DSN', 'PRIVATE', 'CERT', 'MINE'], $compose))->toBe(['APP_URL'])
        ->and(environmentVariable($application, 'APP_URL')->value)->toBe('https://www.example.com');

    // The user changes one: theirs wins from then on, also over later changes of the .env.
    environmentVariable($application, 'APP_URL')->update(['value' => 'https://mine.example.com']);
    $dotenv = str_replace('https://www.example.com', 'https://new.example.com', $dotenv);
    expect(RepositoryEnvironment::adopt($application->fresh(), $dotenv, ['APP_URL', 'MAILER_DSN', 'PRIVATE', 'CERT', 'MINE'], $compose))->toBe([])
        ->and(environmentVariable($application, 'APP_URL')->value)->toBe('https://mine.example.com');

    // Back to the value it was given: followed again.
    environmentVariable($application, 'APP_URL')->update(['value' => 'https://www.example.com']);
    $dotenv = str_replace('https://new.example.com', 'https://last.example.com', $dotenv);
    expect(RepositoryEnvironment::adopt($application->fresh(), $dotenv, ['APP_URL', 'MAILER_DSN', 'PRIVATE', 'CERT', 'MINE'], $compose))->toBe(['APP_URL'])
        ->and(environmentVariable($application, 'APP_URL')->value)->toBe('https://last.example.com');
});

it('leaves a value the user typed and the variables the .env does not set', function () {
    $compose = "services:\n  app:\n    environment:\n      A: \${A:-default}\n      B: \${B}\n      C: \${C}\n      D: \${D:-default}\n";
    $application = environmentApplication($compose);
    $application->environment_variables()->create(['key' => 'A', 'value' => 'typed', 'is_preview' => false]);
    // As the compose file leaves them: empty (stored so, or not at all), or its default.
    $application->environment_variables()->create(['key' => 'B', 'value' => null, 'is_preview' => false]);
    $application->environment_variables()->create(['key' => 'C', 'is_preview' => false]);
    $application->environment_variables()->create(['key' => 'D', 'value' => 'default', 'is_preview' => false]);

    expect(RepositoryEnvironment::adopt($application, "A=dotenv\nB=dotenv-b\nD=  dotenv-d  \n", ['A', 'B', 'C', 'D'], $compose))->toBe(['B', 'D'])
        ->and(environmentVariable($application, 'A')->value)->toBe('typed')
        ->and(environmentVariable($application, 'B')->value)->toBe('dotenv-b')
        ->and(environmentVariable($application, 'C')->value)->toBeNull()
        ->and(environmentVariable($application, 'D')->value)->toBe('dotenv-d')
        ->and(RepositoryEnvironment::adopt($application->fresh(), "A=dotenv\nB=dotenv-b\nD=  dotenv-d  \n", ['A', 'B', 'C', 'D'], $compose))->toBe([])
        ->and(RepositoryEnvironment::adopt($application->fresh(), '', ['A', 'B', 'C', 'D'], $compose))->toBe([])
        ->and(environmentVariable($application, 'B')->value)->toBe('dotenv-b');
});

it('hides secrets and passwords of URLs', function (string $key, string $value, string $shown) {
    expect(RepositoryEnvironment::display($key, $value))->toBe($shown);
})->with([
    ['APP_SECRET', 'abc', '••••'],
    ['STRIPE_KEY', 'abc', '••••'],
    ['API_KEYS', 'abc', '••••'],
    ['DB_PASSWORD', '', ''],
    ['MONKEY', 'banana', 'banana'],
    ['DATABASE_URL', 'mysql://user:pa:ss@db:3306/app', 'mysql://user:••••@db:3306/app'],
    ['REDIS_URL', 'redis://cache:6379', 'redis://cache:6379'],
]);

it('keeps the parts a deployment and the configuration page write at once', function () {
    $application = environmentApplication();
    $deployment = Application::query()->find($application->id);
    $page = Application::query()->find($application->id);

    \App\Services\Platform\ServiceProtocols::remember($deployment, ['app' => ['protocol' => 'http', 'port' => 80, 'detail' => 'HTTP/1.1 200']], 'abc');
    \App\Services\Platform\ComposeFiles::remember($page, ['next' => ['/compose.override.yaml']]);
    RepositoryEnvironment::adopt($deployment, "A=1\n", [], "services:\n  app:\n    environment:\n      A: \${A}\n");
    $stored = json_decode((string) $application->fresh()->compose_analysis, true);

    expect(array_keys($stored))->toEqualCanonicalizing(['services', 'repository', 'followed'])
        ->and($stored['services']['app']['port'])->toBe(80)
        ->and($stored['repository']['next'])->toBe(['/compose.override.yaml'])
        ->and(\App\Services\Platform\ComposeFiles::of($page)['next'])->toBe(['/compose.override.yaml'])
        ->and(json_decode((string) $deployment->compose_analysis, true))->toBe($stored)
        ->and($deployment->isDirty('compose_analysis'))->toBeFalse();
});
