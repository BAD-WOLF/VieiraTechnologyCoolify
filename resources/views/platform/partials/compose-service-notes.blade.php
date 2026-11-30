{{-- What deployments found or set for the route of a service of a Docker Compose application, next
     to the fields where the user changes it. --}}
@php($found = \App\Services\Platform\ServiceProtocols::of($application)[$serviceName] ?? [])
@if (($found['routed_by_user'] ?? false) && in_array($found['protocol'] ?? null, \App\Services\Platform\ServiceProtocols::NOT_HTTP, true))
    <div class="text-xs dark:text-neutral-400" wire:key="routed-by-user-{{ $serviceName }}">
        You route {{ $serviceName }} although a deployment found that port {{ $found['port'] }} speaks
        {{ $found['protocol'] }}{{ filled($found['detail'] ?? null) ? ' (it answered "'.$found['detail'].'")' : '' }}:
        the deployments keep its domain and tell what its port answers.
    </div>
@endif
@if (filled($found['upstream_host_set'] ?? null) && data_get($parsedServiceDomains, str($serviceName)->replace('-', '_')->replace('.', '_').'.upstream_host') === $found['upstream_host_set'])
    <div class="text-xs dark:text-neutral-400" wire:key="upstream-host-set-{{ $serviceName }}">
        Set automatically by a deployment: the HTTP server of {{ $serviceName }} served
        {{ $found['upstream_host_set'] }}, not the names of its domain. Clear it (and save) to send the
        Host the browser uses; no deployment sets it again.
    </div>
@endif
