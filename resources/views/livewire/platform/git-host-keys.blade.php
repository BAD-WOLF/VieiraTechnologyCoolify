<div class="flex flex-col gap-2 pt-8">
    <h3>Trusted SSH host keys</h3>
    <div class="text-sm">
        Git hosts reached over SSH are trusted on first use, and every later deployment refuses them if their key
        changes. The keys GitHub, GitLab and Bitbucket publish are always checked.
    </div>
    @forelse ($keys as $key)
        <div wire:key="git-host-key-{{ $loop->index }}" class="font-mono text-xs break-all">
            {{ $key['host'] }} · {{ $key['type'] }} · {{ $key['fingerprint'] }}
        </div>
    @empty
        <div class="text-sm">No host trusted yet.</div>
    @endforelse
    @if ($keys !== [])
        <div>
            <x-forms.button canGate="update" :canResource="$application" wire:click="forget"
                wire:confirm="Forget the trusted SSH host keys? Do it only after confirming that the host changed its key.">
                Forget trusted keys
            </x-forms.button>
        </div>
    @endif
</div>
