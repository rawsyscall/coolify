@php
    use App\Enums\ServerSharePermission;

    $sharedTeamIds = $copies->pluck('team_id');
@endphp
<div class="application-settings-form mt-6 flex flex-col gap-6">
    <x-application.settings-section id="server-sharing-section" title="Shared with teams"
        helper="Give other teams their own record of this server, and choose what each team may do on it. The owner team keeps the SSH connection and the SSH key. Each team has its own name, wildcard domain, timezone, advanced settings, and resources.">
        <x-callout type="warning" title="Deploy and Terminal give root access to this server" class="mb-4">
            Admins of the team can open a terminal, or deploy containers that mount the host. Proxy, Sentinel, Images
            and cleanup, Patching, Log drains, and CA certificate let them change that function for every team on this server.
            @if ($server->isLocalhost())
                This is the server that runs Coolify, so they can also reach the Coolify instance itself.
            @endif
        </x-callout>

        @foreach ($copies as $copy)
            <div wire:key="shared-copy-{{ $copy->id }}"
                class="flex items-center justify-between gap-4 border-b border-neutral-200 py-2 last:border-b-0 dark:border-white/[0.08]">
                <div class="min-w-0">
                    <p class="truncate text-sm font-medium text-neutral-950 dark:text-fg">{{ $copy->team?->name }}</p>
                    <p class="truncate text-xs text-neutral-500 dark:text-fg-dim">
                        {{ collect(ServerSharePermission::cases())->filter(fn ($permission) => $copy->sharePermits($permission))->map->label()->implode(', ') ?: 'View only' }}
                    </p>
                </div>
                <div class="flex shrink-0 items-center gap-1">
                    <button type="button" class="icon-button" wire:click="$set('teamId', {{ $copy->team_id }})"
                        title="Change access" aria-label="Change access of {{ $copy->team?->name }}">
                        <x-reicon name="settings" class="size-3.5" />
                    </button>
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
            </div>
        @endforeach

        <form wire:submit="share" class="mt-4 grid gap-4 lg:grid-cols-[minmax(0,1fr)_minmax(0,1fr)_auto] lg:items-end">
            <x-forms.listbox id="teamId" label="Team" required searchable live placeholder="Select a team"
                helper="Select a team that has the server already to change its access."
                :options="$teams->map(fn ($team) => [
                    'value' => $team->id,
                    'label' => $team->name.' (#'.$team->id.')'.($sharedTeamIds->contains($team->id) ? ' · shared' : ''),
                ])->all()" />
            <x-forms.listbox id="permissions" label="Access" multiple placeholder="View only"
                helper="Without a permission the team sees the server and its own settings only."
                :options="collect(ServerSharePermission::cases())->map(fn ($permission) => [
                    'value' => $permission->value,
                    'label' => $permission->label(),
                    'description' => $permission->description(),
                ])->all()" />
            <x-forms.button type="submit" wire:target="share">
                {{ $sharedTeamIds->contains($teamId) ? 'Save access' : 'Share' }}
            </x-forms.button>
        </form>
        <div class="mt-4 flex flex-wrap items-center justify-between gap-4">
            <x-forms.button type="button" wire:click="selectFullAccess">
                Select full access
            </x-forms.button>
            <x-modal-confirmation title="Make the selected team the owner?" buttonTitle="Make owner"
                submitAction="transferOwnership"
                warningMessage="The admins of the selected team get control of this server. An instance admin can make another team the owner again."
                :actions="[
                    'The selected team gets the SSH connection, the SSH key, the proxy, Sentinel, and every host setting of this server.',
                    'The team that owns the server now keeps its settings and resources on a shared record with full access.',
                    'The address of the server page changes for both teams.',
                ]" :confirmWithText="false" :confirmWithPassword="false" step2ButtonText="Make owner" />
        </div>
    </x-application.settings-section>
</div>
