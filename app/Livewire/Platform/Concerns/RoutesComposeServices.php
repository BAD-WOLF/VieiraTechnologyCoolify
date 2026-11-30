<?php

namespace App\Livewire\Platform\Concerns;

use App\Services\Platform\ServiceProtocols;

/**
 * For the configuration page of a Docker Compose application (Project\Application\General): a
 * service a deployment found not to speak HTTP is routed again on request (a probe can be wrong),
 * with the domain the deployment removed; no deployment removes it again.
 */
trait RoutesComposeServices
{
    public function routeAgain(string $serviceName): ?string
    {
        try {
            $this->authorize('update', $this->application);
            if (! collect(data_get($this->parsedServices, 'services', []))->has($serviceName)) {
                return null;
            }
            $domain = ServiceProtocols::routeAgain($this->application, $serviceName);
            $key = str($serviceName)->replace('-', '_')->replace('.', '_')->toString();
            $domains = json_decode((string) $this->application->fresh()->docker_compose_domains, true) ?: [];
            if ($domain !== null && blank(data_get($domains, "{$key}.domain"))) {
                $domains[$key] = [...(array) ($domains[$key] ?? []), 'domain' => $domain];
                $this->application->docker_compose_domains = json_encode($domains);
                $this->application->save();
            }
            $this->application->refresh();
            // As loadComposeFile keeps them for the form: php-fpm is php_fpm.
            $this->parsedServiceDomains = collect(json_decode((string) $this->application->docker_compose_domains, true) ?: [])
                ->mapWithKeys(fn ($value, $service) => [str((string) $service)->replace('-', '_')->replace('.', '_')->toString() => $value])
                ->all();
            $this->dispatch('success', $domain !== null
                ? "Service {$serviceName} has its domain again ({$domain}): the next deployment routes it, and no deployment removes it."
                : "Service {$serviceName} can have a domain again: no deployment removes it.");

            return $domain;
        } catch (\Throwable $e) {
            return handleError($e, $this);
        }
    }
}
