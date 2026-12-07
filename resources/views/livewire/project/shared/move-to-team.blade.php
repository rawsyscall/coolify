<x-application.settings-section id="move-to-team-section" title="Move to another team"
    helper="The servers used by these resources are shared with the target team. Admins of that team get root access to those servers.">
    @if ($movedToTeam !== null)
        <div class="flex flex-col gap-3">
            <p role="status" class="text-sm font-medium">Moved to team {{ $movedToTeam }}.</p>
            @if ($warnings)
                <x-callout type="warning" title="Review after moving">
                    <ul class="list-disc space-y-1 pl-4">
                        @foreach ($warnings as $warning)
                            <li>{{ $warning }}</li>
                        @endforeach
                    </ul>
                </x-callout>
            @endif
            <a class="button w-fit" {{ wireNavigate() }} href="{{ route('dashboard') }}">Go to dashboard</a>
        </div>
    @else
        <form wire:submit="move" class="flex flex-col gap-4">
            <p class="text-sm text-fg-dim">Running resources stay on the same hosts and Docker networks. Admins of the target team get root access to the shared servers.</p>
            <div class="grid gap-4 md:grid-cols-2">
                <x-forms.listbox id="teamId" htmlId="move-to-team" label="Target team" live :options="$teams"
                    placeholder="Choose a team…" emptyText="No other teams are available." />
                @if (! $project && $teamId !== null)
                    <div wire:key="move-to-team-project-{{ $teamId }}">
                        <x-forms.listbox id="targetProjectId" htmlId="move-to-team-project" label="Target project" live
                            :options="$projects" placeholder="Choose a project…" emptyText="Create a project in the target team first." />
                    </div>
                @endif
                @if ($resource && $targetProjectId !== null)
                    <div wire:key="move-to-team-environment-{{ $targetProjectId }}">
                        <x-forms.listbox id="targetEnvironmentId" htmlId="move-to-team-environment" label="Target environment" live
                            :options="$environments" placeholder="Choose an environment…" emptyText="Create an environment in the target project first." />
                    </div>
                @endif
            </div>
            @error('move')
                <p role="alert" class="text-sm text-error">{{ $message }}</p>
            @enderror
            <div>
                <x-forms.button type="submit" wire:loading.attr="disabled"
                    :disabled="$teamId === null || (! $project && $targetProjectId === null) || ($resource && $targetEnvironmentId === null)">
                    Move to another team
                </x-forms.button>
            </div>
        </form>
    @endif
</x-application.settings-section>
