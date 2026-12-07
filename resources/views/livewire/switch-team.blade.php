@php
    $currentTeam = auth()->user()->currentTeam();
    $teams = auth()->user()->teamsInSwitcherOrder();
@endphp
<div class="min-w-0">
    {{-- Expanded: inline switcher (team name + up/down chevron) --}}
    <div class="relative min-w-0" :class="collapsed && 'lg:hidden'"
        x-data="{ open: false }" @keydown.escape.window="open = false">
        <button type="button" @click="open = !open" @click.outside="open = false"
            title="Switch team"
            class="group/team flex h-8 items-center gap-1.5 rounded-lg px-2 -ml-1 text-left opacity-70 transition-[background-color,opacity] hover:bg-neutral-100 hover:opacity-100 dark:hover:bg-white/[0.05]">
            <x-team.avatar :team="$currentTeam" class="size-5 text-[11px]" />
            <span class="whitespace-nowrap text-[13px] font-semibold text-black dark:text-fg">{{ $currentTeam->name }}</span>
            <svg class="size-4 shrink-0 text-neutral-400 dark:text-fg-faint" viewBox="0 0 24 24" fill="none">
                <path d="M8 9l4-4 4 4M8 15l4 4 4-4" stroke="currentColor" stroke-width="1.6"
                    stroke-linecap="round" stroke-linejoin="round" />
            </svg>
        </button>
        <div x-show="open" x-cloak x-transition.opacity.duration.120ms
            class="listbox-panel left-0! z-[90]! max-h-72! min-w-56">
            <div
                class="px-2 py-1 text-[10px] font-semibold uppercase tracking-wide text-neutral-400 dark:text-fg-faint">
                Teams
            </div>
            {{-- Pointer events, so the same code works for mouse, touch, and pen. The handle has touch-none, so a drag on a phone does not scroll the list. --}}
            <div x-data="{
                    dragged: null,
                    before: '',
                    lifted: ['relative', 'z-10', 'rounded-md', 'bg-neutral-100', 'shadow-md', 'dark:bg-white/[0.08]'],
                    ids() {
                        return [...$root.querySelectorAll('[data-team-id]')].map((row) => Number(row.dataset.teamId));
                    },
                    save() {
                        if (this.ids().join() !== this.before) $wire.reorderTeams(this.ids());
                    },
                    start(event) {
                        this.before = this.ids().join();
                        this.dragged = event.currentTarget.closest('[data-team-id]');
                        this.dragged.classList.add(...this.lifted);
                    },
                    move(event) {
                        if (!this.dragged) return;
                        const target = document.elementsFromPoint(event.clientX, event.clientY)
                            .map((element) => element.closest('[data-team-id]'))
                            .find((row) => row && row !== this.dragged && $root.contains(row));
                        if (!target) return;
                        const rect = target.getBoundingClientRect();
                        target.parentNode.insertBefore(this.dragged, event.clientY > rect.top + rect.height / 2 ? target.nextSibling : target);
                    },
                    end() {
                        if (!this.dragged) return;
                        this.dragged.classList.remove(...this.lifted);
                        this.dragged = null;
                        this.save();
                    },
                    {{-- Keyboard: the arrow keys move the row of the focused handle. --}}
                    nudge(event, direction) {
                        const handle = event.currentTarget;
                        const row = handle.closest('[data-team-id]');
                        const sibling = direction < 0 ? row.previousElementSibling : row.nextElementSibling;
                        if (!sibling) return;
                        this.before = this.ids().join();
                        row.parentNode.insertBefore(row, direction < 0 ? sibling : sibling.nextSibling);
                        handle.focus();
                        this.save();
                    },
                }" x-on:pointermove.window="move($event)" x-on:pointerup.window="end()"
                x-on:pointercancel.window="end()">
                @foreach ($teams as $team)
                    <div wire:key="switch-team-{{ $team->id }}" data-team-id="{{ $team->id }}"
                        class="flex select-none items-center gap-0.5">
                        <button type="button" wire:click="switch_to({{ $team->id }})" @click="open = false"
                            class="listbox-option min-w-0 flex-1 {{ $team->id === $currentTeam->id ? 'bg-neutral-100 font-medium dark:bg-white/[0.06]' : '' }}">
                            <x-team.avatar :team="$team" class="size-5 text-[11px]" />
                            <span class="min-w-0 flex-1 truncate">{{ $team->name }}</span>
                        </button>
                        @if ($teams->count() > 1)
                            {{-- click.stop: a click here must not close the list (click.outside of the trigger). --}}
                            <button type="button" title="Drag to change the order"
                                aria-label="Move {{ $team->name }}. Use the arrow keys to move it up or down."
                                x-on:pointerdown.prevent="start($event)" @click.stop
                                x-on:keydown.up.prevent="nudge($event, -1)" x-on:keydown.down.prevent="nudge($event, 1)"
                                class="flex h-8 w-5 shrink-0 cursor-grab touch-none items-center justify-center rounded-md text-neutral-400 transition-colors hover:bg-neutral-100 hover:text-black active:cursor-grabbing dark:text-fg-faint dark:hover:bg-white/[0.06] dark:hover:text-fg">
                                <x-reicon name="grip-vertical" class="size-3.5" />
                            </button>
                        @endif
                    </div>
                @endforeach
            </div>
            <div class="mt-1 border-t border-neutral-200 pt-1 dark:border-white/[0.08]">
                {{-- Opens the New team modal of the global search. --}}
                <button type="button" class="listbox-option w-full"
                    @click="open = false; $dispatch('open-create-modal-team')">
                    <x-reicon name="plus" class="size-3.5 shrink-0" />
                    <span class="min-w-0 flex-1 text-left">New team</span>
                </button>
            </div>
        </div>
    </div>

    {{-- Collapsed: square initial with flyout menu --}}
    <div class="hidden" :class="collapsed && 'lg:block'"
        x-data="{
            teamOpen: false,
            teamX: 0,
            teamY: 0,
            openTeamMenu(ev) {
                const rect = ev.currentTarget.getBoundingClientRect();
                this.teamX = rect.right + 8;
                this.teamY = rect.top;
                this.teamOpen = !this.teamOpen;
            }
        }">
        <button @click="openTeamMenu($event)" type="button" title="Team: {{ $currentTeam->name }}"
            class="flex items-center justify-center w-8 h-8 p-0 rounded-lg cursor-pointer transition-colors hover:bg-neutral-100 dark:hover:bg-white/[0.06]">
            <x-team.avatar :team="$currentTeam" class="size-6 text-[12px]" />
        </button>
        <div x-show="teamOpen" @click.outside="teamOpen = false" x-transition.opacity.duration.100ms x-cloak
            :style="`left: ${teamX}px; top: ${teamY}px;`"
            class="listbox-panel fixed! top-auto! z-[100]! max-h-72! min-w-48">
            <div
                class="px-2 py-1 text-[10px] font-semibold uppercase tracking-wide text-neutral-400 dark:text-fg-faint">
                Teams
            </div>
            @foreach ($teams as $team)
                <button type="button" wire:click="switch_to({{ $team->id }})" @click="teamOpen = false"
                    class="listbox-option {{ $team->id === $currentTeam->id ? 'bg-neutral-100 font-medium dark:bg-white/[0.06]' : '' }}">
                    <x-team.avatar :team="$team" class="size-5 text-[11px]" />
                    <span class="min-w-0 flex-1 truncate">{{ $team->name }}</span>
                </button>
            @endforeach
            <div class="mt-1 border-t border-neutral-200 pt-1 dark:border-white/[0.08]">
                {{-- Opens the New team modal of the global search. --}}
                <button type="button" class="listbox-option w-full"
                    @click="teamOpen = false; $dispatch('open-create-modal-team')">
                    <x-reicon name="plus" class="size-3.5 shrink-0" />
                    <span class="min-w-0 flex-1 text-left">New team</span>
                </button>
            </div>
        </div>
    </div>
</div>
