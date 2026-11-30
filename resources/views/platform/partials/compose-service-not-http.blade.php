{{-- A service of a Docker Compose application that a deployment found not to speak HTTP: why it has
     no domain, and "Route it again" (the deployments never remove its domain again). --}}
@php($found = \App\Services\Platform\ServiceProtocols::of($application)[$serviceName] ?? [])
<div class="flex flex-col gap-1 text-sm" wire:key="not-http-{{ $serviceName }}">
    <div>
        <span class="font-bold">{{ $serviceName }}</span>: no domain. A deployment found
        that port {{ $notHttp['port'] }} speaks {{ $notHttp['protocol'] }}, not HTTP{{ filled($notHttp['detail'] ?? null) ? ' (it answered "'.$notHttp['detail'].'")' : '' }}, so a
        proxy could only answer 502 there. The other services reach it at
        {{ $serviceName }}:{{ $notHttp['port'] }}.
    </div>
    @can('update', $application)
        <div class="flex flex-wrap items-center gap-2">
            <x-forms.button wire:click="routeAgain('{{ $serviceName }}')">Route it again</x-forms.button>
            <span class="text-xs dark:text-neutral-400">If the probe was wrong: it gets its
                domain back{{ filled($found['removed_domain'] ?? null) ? ' ('.$found['removed_domain'].')' : '' }},
                and no deployment removes it again (they only tell what its port answers).</span>
        </div>
    @endcan
</div>
