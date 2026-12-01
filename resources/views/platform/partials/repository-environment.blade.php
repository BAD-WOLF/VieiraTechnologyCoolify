{{-- Environment Variables of a Docker Compose application: what the .env files of its root give, read
     only, with the hierarchies that load them (RepositoryEnvironment::report(), kept when the compose file
     is read). Values of secrets are not kept. --}}
@php($repository = \App\Services\Platform\ComposeFiles::of($application))
@php($environment = is_array($repository['environment'] ?? null) ? $repository['environment'] : null)
@php($root = '/'.trim((string) $application->base_directory, '/'))
@if ($environment !== null && (filled($environment['files'] ?? []) || filled($environment['compose'] ?? [])))
    <div class="flex flex-col gap-4 pt-4" wire:key="repository-environment">
        <div>
            <h3>From the repository</h3>
            <div class="text-sm">Read only: what the .env files of the root ({{ $root }}) give, at the commit the
                compose file was last read from{{ filled($repository['checked_at'] ?? null) ? ' ('.\Illuminate\Support\Carbon::parse($repository['checked_at'])->diffForHumans().')' : '' }}.
                The files stay as committed; the variables above win over them.</div>
        </div>
        @if (filled($environment['compose'] ?? []))
            <div class="flex flex-col gap-1 text-sm">
                <div class="font-bold">Variables of the compose file</div>
                <div class="text-xs dark:text-neutral-400">Docker Compose fills <span class="font-mono">${VAR}</span>
                    in the compose file from the variables above, then from {{ rtrim($root, '/') }}/.env, then from
                    the default in the file. The variables above that the .env sets started with its value and follow
                    it until you change them: then yours wins.</div>
                <div class="grid grid-cols-[auto_1fr_auto] gap-x-4 gap-y-1 font-mono text-xs">
                    @foreach ($environment['compose'] as $name => $variable)
                        <span wire:key="compose-variable-{{ md5($name) }}">{{ $name }}</span>
                        <span class="break-all">{{ ($variable['from'] ?? null) === null ? '(empty)' : $variable['display'] }}</span>
                        <span class="dark:text-neutral-400">{{ match ($variable['from'] ?? null) {
                            'variables' => ($variable['same_as_dotenv'] ?? false) ? 'Environment Variables (= .env)' : 'Environment Variables',
                            '.env' => '.env',
                            'default' => 'default in the file',
                            default => 'not set',
                        } }}</span>
                    @endforeach
                </div>
            </div>
        @endif
        @foreach ($environment['services'] ?? [] as $service => $loaded)
            <div class="flex flex-col gap-1 text-sm" wire:key="service-environment-{{ md5($service) }}">
                <div class="font-bold">Service {{ $service }}: {{ $loaded['variable'] }}={{ $loaded['value'] }}</div>
                <div class="text-xs dark:text-neutral-400">Its application loads these files for
                    {{ $loaded['variable'] }}={{ $loaded['value'] }}, the later winning:
                    {{ collect($loaded['chain'])->map(fn ($file) => $file['file'].($file['present'] ? '' : ' (not in the repository)'))->implode(' → ') }}.
                    The variables above and the environment of the service in the compose file win over all of them.</div>
                @if (filled($loaded['values'] ?? []))
                    <div class="grid grid-cols-[auto_1fr_auto] gap-x-4 gap-y-1 font-mono text-xs">
                        @foreach ($loaded['values'] as $key => $value)
                            <span>{{ $key }}</span>
                            <span class="break-all {{ filled($value['over'] ?? null) ? 'line-through opacity-60' : '' }}">{{ $value['display'] }}</span>
                            <span class="dark:text-neutral-400">{{ $value['file'] }}{{ match ($value['over'] ?? null) {
                                'compose' => ', set by the compose file',
                                'variables' => ', set by Environment Variables',
                                default => '',
                            } }}</span>
                        @endforeach
                    </div>
                @endif
                @if (filled($loaded['elsewhere'] ?? []))
                    <div class="text-xs dark:text-warning">Only in files {{ $loaded['variable'] }}={{ $loaded['value'] }}
                        does not load:
                        {{ collect($loaded['elsewhere'])->map(fn ($files, $key) => $key.' ('.implode(', ', $files).')')->implode(', ') }}.
                        If the application needs them, set them above (or change {{ $loaded['variable'] }}).</div>
                @endif
            </div>
        @endforeach
    </div>
@endif
