<?php

namespace App\Livewire\Platform\Concerns;

use App\Services\Platform\ServiceProtocols;

/**
 * For the configuration page of a Docker Compose application (Project\Application\General): a
 * service a deployment found not to speak HTTP is routed again on request (a probe can be wrong),
 * with the domain the deployment removed; no deployment removes it again. A change of the domains
 * parses the stored compose file again, without reading the repository.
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
            $this->refreshServiceDomains();
            $this->dispatch('success', $domain !== null
                ? "Service {$serviceName} has its domain again ({$domain}): the next deployment routes it, and no deployment removes it."
                : "Service {$serviceName} can have a domain again: no deployment removes it.");

            return $domain;
        } catch (\Throwable $e) {
            return handleError($e, $this);
        }
    }

    /**
     * After a change of the domains or labels: the stored compose file parsed again, which is all
     * that changes (the routes, SERVICE_FQDN_* and SERVICE_URL_*). Reading the repository again
     * (loadComposeFile) takes a helper container and a checkout on the server, seconds in which the
     * button looked dead and a second click generated another domain.
     */
    protected function parseComposeFileAgain(): void
    {
        $this->parsedServices = $this->application->parse();
        $this->application->refresh();
        $this->refreshServiceDomains();
        $this->dispatch('refreshEnvs');
    }

    /** The domains of the services for the form, as loadComposeFile keeps them: php-fpm is php_fpm. */
    protected function refreshServiceDomains(): void
    {
        $this->parsedServiceDomains = collect(json_decode((string) $this->application->docker_compose_domains, true) ?: [])
            ->mapWithKeys(fn ($value, $service) => [str((string) $service)->replace('-', '_')->replace('.', '_')->toString() => $value])
            ->all();
    }
}
