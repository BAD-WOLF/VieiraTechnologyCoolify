<?php

namespace App\Services\Platform;

use App\Models\Application;
use Illuminate\Support\Facades\DB;

/**
 * What the platform keeps about the compose file of an application (applications.compose_analysis),
 * in parts written by different places: the protocols of the services (deployments, "Route it
 * again"), what is around the compose file in the repository ("Load Compose file", deployments),
 * the variables that follow the .env. A part is written over what the database has at that moment,
 * locked, so that a deployment and the configuration page writing at once keep each other's parts.
 */
final class ComposeAnalysis
{
    /** The part $key as the database has it now. */
    public static function fresh(Application $application, string $key): mixed
    {
        $analysis = json_decode((string) Application::query()->whereKey($application->getKey())->value('compose_analysis'), true);

        return is_array($analysis) ? ($analysis[$key] ?? null) : null;
    }

    /** Writes the part $key of the analysis, the others as the database has them; $application sees all of them after. */
    public static function put(Application $application, string $key, mixed $value): void
    {
        $json = DB::transaction(function () use ($application, $key, $value) {
            $current = Application::query()->whereKey($application->getKey())->lockForUpdate()->value('compose_analysis');
            $analysis = json_decode((string) $current, true);
            $analysis = is_array($analysis) ? $analysis : [];
            $analysis[$key] = $value;
            $json = json_encode($analysis);
            Application::query()->whereKey($application->getKey())->update(['compose_analysis' => $json]);

            return $json;
        });
        $application->forceFill(['compose_analysis' => $json])->syncOriginalAttribute('compose_analysis');
    }
}
