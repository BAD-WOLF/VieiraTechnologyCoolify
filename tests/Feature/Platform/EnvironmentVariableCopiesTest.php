<?php

/*
 * One variable per name on a resource, and one per name for its preview deployments. The parser
 * creates the variables of a compose file with firstOrCreate, a lookup and then an insert: two
 * parses at the same time (a deployment and the configuration page, a page reloaded while the
 * compose file was still loading) both found nothing and both inserted it, copies the screen
 * showed as separate variables and a deployment wrote twice to its .env, the last one winning.
 */

use App\Models\Application;
use App\Models\EnvironmentVariable;
use App\Models\InstanceSettings;
use App\Models\Project;
use App\Models\Server;
use App\Models\StandaloneDocker;
use App\Models\StandaloneRedis;
use App\Models\Team;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Visus\Cuid2\Cuid2;

uses(RefreshDatabase::class);

beforeEach(function () {
    InstanceSettings::query()->firstOrCreate(['id' => 0])->update(['is_dns_validation_enabled' => false]);
    $team = Team::factory()->create();
    $server = Server::forceCreate(['uuid' => (string) new Cuid2, 'name' => 'node', 'ip' => '10.0.0.9', 'team_id' => $team->id, 'private_key_id' => 1]);
    $destination = StandaloneDocker::withoutEvents(fn () => StandaloneDocker::forceCreate(['uuid' => (string) new Cuid2, 'name' => 'd', 'network' => 'n', 'server_id' => $server->id]));
    $project = Project::forceCreate(['uuid' => (string) new Cuid2, 'name' => 'P', 'team_id' => $team->id]);
    $this->newComposeApplication = fn (string $name) => Application::create([
        'name' => $name, 'git_repository' => "https://github.com/owner/{$name}", 'git_branch' => 'main', 'build_pack' => 'dockercompose', 'ports_exposes' => '80',
        'docker_compose_location' => '/compose.yaml',
        'docker_compose_raw' => "services:\n  database:\n    image: postgres\n    environment:\n      POSTGRES_DB: \${POSTGRES_DB:-app}\n  app:\n    image: php\n    environment:\n      APP_SECRET: \${APP_SECRET:-}\n",
        'environment_id' => $project->environments()->first()->id, 'destination_id' => $destination->id, 'destination_type' => StandaloneDocker::class,
    ]);
    $this->application = ($this->newComposeApplication)('shop');
});

/** @return list<string> the values of the variable $key of $application, one per row */
function variableCopies(Application $application, string $key, bool $preview = false): array
{
    return EnvironmentVariable::query()->where('resourceable_type', Application::class)->where('resourceable_id', $application->id)
        ->where('key', $key)->where('is_preview', $preview)->orderBy('id')->get()->map(fn (EnvironmentVariable $variable) => (string) $variable->value)->all();
}

function copyOfVariable(Application $application, string $key, string $value, bool $preview = false): EnvironmentVariable
{
    return EnvironmentVariable::withoutEvents(fn () => EnvironmentVariable::forceCreate([
        'uuid' => (string) new Cuid2, 'key' => $key, 'value' => $value, 'is_preview' => $preview,
        'resourceable_type' => Application::class, 'resourceable_id' => $application->id,
    ]));
}

function keepOneVariablePerKeyMigration(): object
{
    return require database_path('migrations/2025_10_20_000020_keep_one_environment_variable_per_key.php');
}

it('keeps one variable when another parse inserts it after this one looked it up', function () {
    $competed = false;
    DB::listen(function (QueryExecuted $query) use (&$competed) {
        $bindings = array_map(fn ($binding) => is_scalar($binding) || $binding instanceof Stringable ? (string) $binding : '', $query->bindings);
        if ($competed || ! str_starts_with($query->sql, 'select') || ! str_contains($query->sql, '"environment_variables"') || ! in_array('POSTGRES_DB', $bindings, true)) {
            return;
        }
        // The other parse, at the same time: it inserts the variable between the lookup of this one and its insert.
        $competed = true;
        copyOfVariable($this->application, 'POSTGRES_DB', 'app');
    });

    $this->application->parse();

    expect($competed)->toBeTrue()
        ->and(variableCopies($this->application, 'POSTGRES_DB'))->toBe(['app'])
        ->and(variableCopies($this->application, 'APP_SECRET'))->toHaveCount(1);
});

it('refuses a second variable of the same name on a resource, not on another resource or for previews', function () {
    $this->application->parse();
    $other = ($this->newComposeApplication)('blog');
    $other->parse();

    expect(variableCopies($this->application, 'POSTGRES_DB'))->toBe(['app'])
        ->and(variableCopies($this->application, 'POSTGRES_DB', preview: true))->toBe(['app'])
        ->and(variableCopies($other, 'POSTGRES_DB'))->toBe(['app'])
        ->and(fn () => copyOfVariable($this->application, 'POSTGRES_DB', 'other'))->toThrow(UniqueConstraintViolationException::class);
});

it('removes the copies a resource has, keeping the one changed last, and the variables of no resource', function () {
    $migration = keepOneVariablePerKeyMigration();
    // The table as it was: copies are possible.
    $migration->down();
    Carbon::setTestNow('2026-01-01 10:00:00');
    $first = copyOfVariable($this->application, 'POSTGRES_DB', 'app');
    Carbon::setTestNow('2026-01-01 10:01:00');
    copyOfVariable($this->application, 'POSTGRES_DB', 'app');
    copyOfVariable($this->application, 'POSTGRES_DB', 'staging', preview: true);
    Carbon::setTestNow('2026-01-01 10:02:00');
    copyOfVariable($this->application, 'POSTGRES_DB', 'app');
    $latestPreview = copyOfVariable($this->application, 'POSTGRES_DB', 'preview', preview: true);
    $secret = copyOfVariable($this->application, 'APP_SECRET', 'one-of-a-kind');
    $other = ($this->newComposeApplication)('blog');
    $otherVariable = copyOfVariable($other, 'POSTGRES_DB', 'blog');
    $orphan = EnvironmentVariable::withoutEvents(fn () => EnvironmentVariable::forceCreate([
        'uuid' => (string) new Cuid2, 'key' => 'REDIS_USERNAME', 'value' => 'default', 'resourceable_type' => StandaloneRedis::class, 'resourceable_id' => null,
    ]));
    // The user changed the first copy last: it is the one they mean.
    Carbon::setTestNow('2026-01-01 10:03:00');
    $first->update(['value' => 'shop']);
    Carbon::setTestNow();

    $migration->up();

    expect(variableCopies($this->application, 'POSTGRES_DB'))->toBe(['shop'])
        ->and(EnvironmentVariable::query()->where('key', 'POSTGRES_DB')->where('resourceable_id', $this->application->id)->where('is_preview', false)->value('id'))->toBe($first->id)
        ->and(variableCopies($this->application, 'POSTGRES_DB', preview: true))->toBe(['preview'])
        ->and(EnvironmentVariable::query()->whereKey($latestPreview->id)->exists())->toBeTrue()
        ->and(variableCopies($this->application, 'APP_SECRET'))->toBe(['one-of-a-kind'])
        ->and(EnvironmentVariable::query()->whereKey($secret->id)->exists())->toBeTrue()
        ->and(variableCopies($other, 'POSTGRES_DB'))->toBe(['blog'])
        ->and(EnvironmentVariable::query()->whereKey($otherVariable->id)->exists())->toBeTrue()
        ->and(EnvironmentVariable::query()->whereKey($orphan->id)->exists())->toBeFalse()
        ->and(Schema::hasIndex('environment_variables', 'environment_variables_one_per_key', 'unique'))->toBeTrue()
        ->and(fn () => copyOfVariable($this->application, 'POSTGRES_DB', 'again'))->toThrow(UniqueConstraintViolationException::class);
});
