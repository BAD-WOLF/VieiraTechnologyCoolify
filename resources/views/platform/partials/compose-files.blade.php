{{-- Configuration of a Docker Compose application: the other compose files next to its compose file
     (Docker Compose merges the ticked ones over it) and the projects of other roots of the repository
     (a monorepo, a submodule), each run as an application of its own on request. ChoosesComposeFiles. --}}
@php($repository = \App\Services\Platform\ComposeFiles::of($application))
@php($canUpdate = auth()->user()?->can('update', $application) ?? false)
<div class="flex flex-col gap-3 text-sm" wire:key="compose-files">
    @if ($repository === [])
        <div class="dark:text-neutral-400">Reload the compose file to see the other compose files next to it and the
            other projects of the repository.</div>
    @else
        @if (filled($repository['next'] ?? []))
            <div class="flex flex-col gap-1">
                <div class="font-bold">Other compose files next to {{ $application->docker_compose_location }}</div>
                <div class="text-xs dark:text-neutral-400">Docker Compose merges the ticked ones over it, in this
                    order (the later wins), as <span class="font-mono">docker compose -f … -f …</span> does. On a
                    computer, <span class="font-mono">docker compose up</span> merges compose.override.yaml by
                    itself; here only what is ticked is merged.</div>
                @foreach ($repository['next'] as $file)
                    <label class="flex items-center gap-2 py-1 {{ $canUpdate ? 'cursor-pointer' : '' }}" wire:key="compose-file-{{ md5($file) }}">
                        <input type="checkbox" value="{{ $file }}" wire:model="composeExtraFiles" @disabled(!$canUpdate)
                            class="dark:border-neutral-700 text-coolgray-400 focus:ring-warning dark:bg-coolgray-100 rounded-sm cursor-pointer dark:disabled:bg-base dark:disabled:cursor-not-allowed" />
                        <span class="font-mono">{{ $file }}</span>
                        @if (\App\Services\Platform\ComposeFiles::isOverride($file))
                            <span class="text-xs dark:text-neutral-400">(the one docker compose up merges by itself)</span>
                        @endif
                    </label>
                @endforeach
                @error('composeExtraFiles')
                    <div class="text-xs text-error">{{ $message }}</div>
                @enderror
                @if ($canUpdate)
                    <div>
                        <x-forms.button wire:click="useComposeFiles">Save and reload the compose file</x-forms.button>
                    </div>
                @endif
                @if (filled($repository['merged'] ?? []))
                    <div class="text-xs dark:text-warning">Merged now: {{ implode(', ', $repository['merged']) }}.</div>
                @endif
            </div>
        @endif
        @if (filled($repository['projects'] ?? []))
            <div class="flex flex-col gap-1">
                <div class="font-bold">Other projects of the repository</div>
                <div class="text-xs dark:text-neutral-400">Each one has its own root, with its own compose and .env
                    files: it runs as an application of its own (same repository and branch, its root as the base
                    directory, its own variables and domains), never merged into this one.</div>
                @foreach ($repository['projects'] as $project)
                    @php($existing = \App\Services\Platform\ComposeFiles::projectApplication($application, $project))
                    <div class="flex flex-wrap items-center gap-2 py-1" wire:key="compose-project-{{ md5($project['root']) }}">
                        <span class="font-mono">/{{ $project['root'] }}</span>
                        <span class="text-xs dark:text-neutral-400">({{ collect($project['files'] ?? [])->map(fn ($file) => basename($file))->implode(', ') }})</span>
                        @if (filled($project['submodule'] ?? null))
                            <span class="text-xs dark:text-warning">submodule {{ $project['submodule'] }}</span>
                        @endif
                        @if ($existing)
                            @php($link = route('project.application.configuration', ['project_uuid' => data_get($existing, 'environment.project.uuid'), 'environment_uuid' => data_get($existing, 'environment.uuid'), 'application_uuid' => $existing->uuid]))
                            <a class="text-xs underline" href="{{ $link }}">Its application: {{ $existing->name }}</a>
                        @elseif ($canUpdate)
                            <x-forms.button wire:click="createProjectApplication({{ \Illuminate\Support\Js::from($project['root']) }})">Run it too</x-forms.button>
                        @endif
                    </div>
                @endforeach
            </div>
        @endif
        @if (filled($repository['unseen'] ?? []))
            <div class="text-xs dark:text-neutral-400">
                @if ($application->settings?->is_git_submodules_enabled)
                    Submodules {{ implode(', ', $repository['unseen']) }}: the projects in them show here after a deployment, which checks them out.
                @else
                    Submodules {{ implode(', ', $repository['unseen']) }} are not checked out (Git Submodules is off for this application): the projects in them are not looked for.
                @endif
            </div>
        @endif
    @endif
</div>
