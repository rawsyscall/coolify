<?php

namespace App\Livewire\Server;

use App\Actions\Server\DeleteServer;
use App\Actions\Server\ShareServer;
use App\Models\Server;
use App\Models\Team;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;
use Livewire\Component;

/**
 * Lets an instance admin share a server with other teams. Each team gets a shared copy: its own server record
 * for the same host (see Server::isShared()).
 */
class Sharing extends Component
{
    #[Locked]
    public Server $server;

    public ?int $teamId = null;

    public function mount(): void
    {
        abort_unless(isInstanceAdmin(), 403);
    }

    public function share(): void
    {
        abort_unless(isInstanceAdmin(), 403);
        $this->validate(['teamId' => 'required|integer|exists:teams,id']);

        try {
            $copy = ShareServer::run($this->server, Team::findOrFail($this->teamId));
        } catch (ValidationException|\RuntimeException $e) {
            $this->dispatch('error', $e->getMessage());

            return;
        }

        auditLog('ui.server.shared', [
            'team_id' => $this->server->team_id,
            'server_uuid' => $this->server->uuid,
            'server_name' => $this->server->name,
            'shared_with_team_id' => $copy->team_id,
            'shared_server_uuid' => $copy->uuid,
        ]);
        $this->reset('teamId');
        $this->dispatch('success', 'Server shared with the team.');
    }

    public function unshare(int $copyId): void
    {
        abort_unless(isInstanceAdmin(), 403);
        $copy = $this->server->sharedCopies()->findOrFail($copyId);

        if ($copy->definedResources()->isNotEmpty() || $copy->additionalApplications()->isNotEmpty()) {
            $this->dispatch('error', 'The team still has resources on this server. Delete them or move them to another server first.');

            return;
        }

        $copy->delete();
        DeleteServer::dispatch($copy->id);
        auditLog('ui.server.unshared', [
            'team_id' => $this->server->team_id,
            'server_uuid' => $this->server->uuid,
            'server_name' => $this->server->name,
            'shared_with_team_id' => $copy->team_id,
            'shared_server_uuid' => $copy->uuid,
        ]);
        $this->dispatch('success', 'The team no longer has this server.');
    }

    public function render()
    {
        $copies = $this->server->sharedCopies()->with('team:id,name')->get();

        return view('livewire.server.sharing', [
            'copies' => $copies,
            // shortcut: loads every team of the instance, switch to a searchable select when instances have thousands of teams
            'teams' => Team::query()
                ->whereNotIn('id', [$this->server->team_id, ...$copies->pluck('team_id')])
                ->orderBy('name')
                ->get(['id', 'name']),
        ]);
    }
}
