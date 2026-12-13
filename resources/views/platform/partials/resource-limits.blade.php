{{-- Resource Limits of a resource of a customer: what each container gets now, what 0 means, the most the
     plan gives a container, which fields apply and, for a Docker Compose application, which containers
     (HardeningContext::containerLimits, TenantContainerPolicy::applyLimits). --}}
@php
    $limits = \App\Services\Platform\HardeningContext::containerLimits($resource);
    $vcpu = fn (float $cpus): string => rtrim(rtrim(number_format($cpus, 3, '.', ''), '0'), '.');
    $compose = $resource instanceof \App\Models\Application && $resource->build_pack === 'dockercompose';
@endphp
<div class="flex flex-col gap-1 pt-2 text-sm" wire:key="platform-resource-limits">
    @if ($compose)
        <div class="dark:text-white">Each container of this resource whose service does not set its own limits gets {{ $vcpu($limits['cpus']) }} vCPU and {{ $limits['memory_mb'] }} MB.</div>
    @else
        <div class="dark:text-white">Each container of this resource gets {{ $vcpu($limits['cpus']) }} vCPU and {{ $limits['memory_mb'] }} MB.</div>
    @endif
    <div class="dark:text-neutral-400">0 means the default of a container: {{ $vcpu($limits['default_cpus']) }} vCPU and {{ $limits['default_memory_mb'] }} MB. Your plan gives a container at most {{ $vcpu($limits['max_cpus']) }} vCPU and {{ $limits['max_memory_mb'] }} MB: a higher value is lowered to it.</div>
    @if ($compose)
        <div class="dark:text-neutral-400">Docker Compose: the number of CPUs and the maximum memory apply to each container whose service does not set its own (<span class="font-mono">cpus</span>, <span class="font-mono">mem_limit</span> or <span class="font-mono">deploy.resources.limits</span> in the compose file); the other fields do not apply.</div>
    @else
        <div class="dark:text-neutral-400">The number of CPUs, the maximum memory and the soft memory limit apply; CPU sets, CPU weight, swappiness and swap do not.</div>
    @endif
    <div class="dark:text-neutral-400">Containers have no swap. Changes apply at the next deployment.</div>
</div>
