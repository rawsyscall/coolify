<?php

namespace App\Livewire;

use App\Models\Team;
use Livewire\Component;

class SwitchTeam extends Component
{
    public string $selectedTeamId = 'default';

    protected $listeners = [
        'team-avatar-updated' => '$refresh',
        'team-updated' => '$refresh',
    ];

    public function mount()
    {
        $this->selectedTeamId = auth()->user()->currentTeam()->id;
    }

    public function updatedSelectedTeamId()
    {
        if (! is_numeric($this->selectedTeamId)) {
            return;
        }

        return $this->switch_to((int) $this->selectedTeamId);
    }

    public function switch_to(int $team_id)
    {
        $team_to_switch_to = auth()->user()->teams->firstWhere('id', $team_id);
        if (! $team_to_switch_to instanceof Team) {
            return;
        }
        refreshSession($team_to_switch_to);

        return redirect()->route('dashboard');
    }

    /**
     * Saves the order of the teams in the switcher. The order belongs to the user: other members keep their own.
     *
     * @param  list<int>  $teamIds
     */
    public function reorderTeams(array $teamIds): void
    {
        $user = auth()->user();
        $teamIds = array_map('intval', array_filter($teamIds, 'is_numeric'));
        $ownTeamIds = array_values(array_unique(array_intersect($teamIds, $user->teams->modelKeys())));

        foreach ($ownTeamIds as $position => $teamId) {
            $user->teams()->updateExistingPivot($teamId, ['position' => $position]);
        }
        $user->unsetRelation('teams');
    }
}
