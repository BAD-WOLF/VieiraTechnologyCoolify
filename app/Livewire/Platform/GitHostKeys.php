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

    public function render(): View
    {
        return view('livewire.platform.git-host-keys', ['keys' => GitCheckout::for($this->application)->trusted()]);
    }
}
