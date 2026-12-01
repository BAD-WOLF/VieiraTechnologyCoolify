<?php

namespace App\Livewire\Platform\Concerns;

use App\Models\Application;
use App\Services\Platform\ComposeFiles;

/**
 * For the configuration page of a Docker Compose application (Project\Application\General): the
 * other compose files next to its compose file, merged over it by Docker Compose when the user
 * ticks them (compose.override.yaml...), and the projects of other roots of the repository (a
 * monorepo, a submodule), each run as an application of its own when the user asks for it.
 */
trait ChoosesComposeFiles
{
    /** @var list<string> the files ticked, from the base directory (/compose.override.yaml) */
    public array $composeExtraFiles = [];

    public function mountChoosesComposeFiles(): void
    {
        $this->composeExtraFiles = ComposeFiles::selection($this->application);
    }

    public function useComposeFiles(): mixed
    {
        try {
            $this->authorize('update', $this->application);
            $offered = (array) (ComposeFiles::of($this->application)['next'] ?? []);
            $ticked = array_values(array_filter($this->composeExtraFiles, 'is_string'));
            $unknown = array_diff($ticked, $offered);
            if ($unknown !== []) {
                $this->addError('composeExtraFiles', 'Not next to the compose file: '.implode(', ', $unknown).'. Reload the compose file.');

                return null;
            }
            // In the order Docker Compose merges them, whatever the order of the clicks.
            $chosen = array_values(array_filter($offered, fn ($file) => in_array($file, $ticked, true)));
            $this->application->docker_compose_extra_files = $chosen === [] ? null : json_encode($chosen);
            $this->application->save();
            $this->composeExtraFiles = $chosen;

            return $this->loadComposeFile();
        } catch (\Throwable $e) {
            return handleError($e, $this);
        }
    }

    public function createProjectApplication(string $root): mixed
    {
        try {
            $this->authorize('update', $this->application);
            $this->authorize('create', Application::class);
            $project = collect(ComposeFiles::of($this->application)['projects'] ?? [])->first(fn ($project) => is_array($project) && ($project['root'] ?? null) === $root);
            if (! is_array($project)) {
                $this->dispatch('error', 'This project is no longer in the repository. Reload the compose file.');

                return null;
            }
            $created = ComposeFiles::createProjectApplication($this->application, $project);
            $environment = $created->environment()->with('project')->first();

            return redirect()->route('project.application.configuration', [
                'project_uuid' => $environment->project->uuid,
                'environment_uuid' => $environment->uuid,
                'application_uuid' => $created->uuid,
            ]);
        } catch (\Throwable $e) {
            return handleError($e, $this);
        }
    }
}
