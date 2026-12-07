<div class="application-settings-form mt-6 flex flex-col gap-6">
    <x-application.settings-section id="server-sharing-section" title="Shared with teams"
        helper="Give other teams their own record of this server. This team keeps the SSH connection, the proxy, Sentinel, Docker cleanup, and patches. Each team has its own name, wildcard domain, timezone, advanced settings, destinations, and resources.">
        <x-callout type="warning" title="Admins of a team get root access to this server" class="mb-4">
            They can open a terminal and deploy containers that mount the host.
            @if ($server->isLocalhost())
                This is the server that runs Coolify, so they can also reach the Coolify instance itself.
            @endif
        </x-callout>

        @foreach ($copies as $copy)
            <div wire:key="shared-copy-{{ $copy->id }}"
                class="flex items-center justify-between gap-4 border-b border-neutral-200 py-2 last:border-b-0 dark:border-white/[0.08]">
                <div class="min-w-0">
                    <p class="truncate text-sm font-medium text-neutral-950 dark:text-fg">{{ $copy->team?->name }}</p>
                    <p class="truncate text-xs text-neutral-500 dark:text-fg-dim">{{ $copy->name }}</p>
                </div>
                <x-modal-confirmation title="Stop sharing with this team?" submitAction="unshare({{ $copy->id }})"
                    :actions="['The team loses its record of this server. This works only when the team has no resources on it.']"
                    :confirmWithText="false" :confirmWithPassword="false" step2ButtonText="Stop sharing">
                    <x-slot:trigger>
                        <button type="button"
                            class="icon-button shrink-0 text-red-500 hover:text-red-600 dark:text-red-400 dark:hover:text-red-300"
                            title="Stop sharing" aria-label="Stop sharing with {{ $copy->team?->name }}">
                            <x-reicon name="trash" class="size-3.5" />
                        </button>
                    </x-slot:trigger>
                </x-modal-confirmation>
            </div>
        @endforeach

        <form wire:submit="share" class="mt-4 flex flex-col gap-4 sm:flex-row sm:items-end">
            <div class="w-full sm:max-w-sm">
                <x-forms.listbox id="teamId" label="Team" required searchable placeholder="Select a team"
                    emptyText="Every team already has this server."
                    :options="$teams->map(fn ($team) => ['value' => $team->id, 'label' => $team->name.' (#'.$team->id.')'])->all()" />
            </div>
            <x-forms.button type="submit" wire:target="share">Share</x-forms.button>
        </form>
    </x-application.settings-section>
</div>
