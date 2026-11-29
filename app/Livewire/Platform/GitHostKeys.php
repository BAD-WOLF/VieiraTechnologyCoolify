<?php

namespace App\Livewire\Platform;

use App\Models\Application;
use App\Services\Platform\GitCheckout;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\View\View;
use Livewire\Component;

/**
 * The SSH host keys an application trusted on first use, and the way to forget them when a Git
 * host really changed its key (deployments refuse it until then).
 */
class GitHostKeys extends Component
{
    use AuthorizesRequests;

    public Application $application;

    /** Lines of known_hosts to trust before the first connection (as ssh-keyscan prints them). */
    public string $knownHosts = '';

    public function mount(): void
    {
        $this->authorize('view', $this->application);
    }

    public function forget(): mixed
    {
        try {
            $this->authorize('update', $this->application);
            GitCheckout::for($this->application)->forget();
            $this->application->refresh();
            $this->dispatch('success', 'Trusted SSH host keys forgotten: the next deployment trusts the keys the hosts present then.');
        } catch (\Throwable $e) {
            return handleError($e, $this);
        }

        return null;
    }

    public function trust(): mixed
    {
        try {
            $this->authorize('update', $this->application);
            $entries = GitCheckout::entries($this->knownHosts);
            if ($entries === []) {
                $this->dispatch('error', 'Paste lines of known_hosts: "host key-type key", as ssh-keyscan prints them (no markers, options or hashed names).');

                return null;
            }
            if ($pinned = GitCheckout::pinnedHostsIn($this->knownHosts)) {
                $this->dispatch('error', implode(', ', $pinned).': the key its provider publishes is always checked, nothing else can be trusted for it.');

                return null;
            }
            $new = GitCheckout::for($this->application)->remember($this->knownHosts);
            $this->application->refresh();
            $this->knownHosts = '';
            $this->dispatch('success', count($new) === 0 ? 'These keys were already trusted.' : 'Trusted '.count($new).' SSH host key(s): deployments now refuse those hosts if they present another key.');
        } catch (\Throwable $e) {
            return handleError($e, $this);
        }

        return null;
    }

    public function render(): View
    {
        return view('livewire.platform.git-host-keys', ['keys' => GitCheckout::for($this->application)->trusted()]);
    }
}
