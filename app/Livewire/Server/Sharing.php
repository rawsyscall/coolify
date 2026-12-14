<?php

namespace App\Livewire\Server;

use App\Actions\Server\DeleteServer;
use App\Actions\Server\ShareServer;
use App\Actions\Server\TransferServerOwnership;
use App\Enums\ServerSharePermission;
use App\Models\Server;
use App\Models\Team;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;
use Livewire\Component;

/**
 * Lets an instance admin share a server with other teams, and choose what each team may do on the host.
 * Each team gets a shared copy: its own server record for the same host (see Server::isShared()).
 */
class Sharing extends Component
{
    /** What a team gets when the instance admin does not choose: everything except the management of the host. */
    private const DEFAULT_PERMISSIONS = ['deploy', 'terminal', 'metrics'];

    #[Locked]
    public Server $server;

    public ?int $teamId = null;

    /** @var list<string> */
    public array $permissions = self::DEFAULT_PERMISSIONS;

    public function mount(): void
    {
        abort_unless(isInstanceAdmin(), 403);
    }

    /**
     * Show the permissions that the selected team has now, so that a save changes only what the admin changes.
     */
    public function updatedTeamId(): void
    {
        abort_unless(isInstanceAdmin(), 403);
        $copy = $this->teamId === null ? null : $this->server->sharedCopies()->where('team_id', $this->teamId)->first();
        $this->permissions = $copy ? ($copy->share_permissions ?? []) : self::DEFAULT_PERMISSIONS;
    }

    public function selectFullAccess(): void
    {
        $this->permissions = ServerSharePermission::values();
    }

    public function share(): void
    {
        abort_unless(isInstanceAdmin(), 403);
        $this->validate([
            'teamId' => ['required', 'integer', Rule::exists('teams', 'id'), Rule::notIn([$this->server->team_id])],
            'permissions' => ['present', 'array'],
            'permissions.*' => [Rule::enum(ServerSharePermission::class)],
        ], ['teamId.not_in' => 'This team owns the server.']);

        $permissions = collect(ServerSharePermission::cases())
            ->filter(fn (ServerSharePermission $permission) => in_array($permission->value, $this->permissions, true))
            ->values();

        try {
            $copy = DB::transaction(function () use ($permissions): Server {
                $source = $this->server->lockSharingSource();
                if ((int) $source->team_id === $this->teamId) {
                    throw new \RuntimeException('This team owns the server.');
                }
                $copy = $source->sharedCopies()->where('team_id', $this->teamId)->first();
                if (! $copy) {
                    return ShareServer::run($source, Team::findOrFail($this->teamId), $permissions->all());
                }
                // The resources of the team stay on the host, so the team must keep the permission that put them there.
                if (! $permissions->contains(ServerSharePermission::Deploy) && $this->hasResources($copy)) {
                    throw new \RuntimeException('The team has resources on this server, so it keeps the Deploy permission. Delete them or move them to another server first.');
                }
                $copy->forceFill(['share_permissions' => $permissions->map->value->all()])->save();

                return $copy;
            });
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
            'permissions' => $copy->share_permissions,
        ]);
        $this->reset('teamId', 'permissions');
        $this->dispatch('success', 'Access of the team saved.');
    }

    public function unshare(int $copyId): void
    {
        abort_unless(isInstanceAdmin(), 403);
        $copy = DB::transaction(function () use ($copyId): ?Server {
            $copy = $this->server->lockSharingSource()->sharedCopies()->findOrFail($copyId);
            if ($this->hasResources($copy)) {
                return null;
            }
            $copy->delete();

            return $copy;
        });
        if (! $copy) {
            $this->dispatch('error', 'The team still has resources on this server. Delete them or move them to another server first.');

            return;
        }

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

    /**
     * Make the selected team the owner of the server. The team that owns it now keeps it as a shared server.
     */
    public function transferOwnership(): mixed
    {
        abort_unless(isInstanceAdmin(), 403);
        $this->validate([
            'teamId' => ['required', 'integer', Rule::exists('teams', 'id'), Rule::notIn([$this->server->team_id])],
        ], ['teamId.not_in' => 'This team owns the server.']);
        $oldTeamId = $this->server->team_id;

        try {
            $recordOfOldTeam = TransferServerOwnership::run($this->server, Team::findOrFail($this->teamId));
        } catch (ValidationException|\RuntimeException $e) {
            $this->dispatch('error', $e->getMessage());

            return null;
        }

        auditLog('ui.server.ownership_transferred', [
            'team_id' => $this->teamId,
            'server_uuid' => $this->server->uuid,
            'server_name' => $this->server->name,
            'old_owner_team_id' => $oldTeamId,
            'old_owner_server_uuid' => $recordOfOldTeam->uuid,
        ]);

        // The page shows the record of the session team, which is the shared copy when that team was the owner.
        return redirect()->route('server.show', ['server_uuid' => $this->server->fresh()->recordOfCurrentTeam()->uuid]);
    }

    private function hasResources(Server $copy): bool
    {
        return $copy->definedResources()->isNotEmpty() || $copy->additionalApplications()->isNotEmpty();
    }

    public function render()
    {
        $copies = $this->server->sharedCopies()->with('team:id,name')->get();

        return view('livewire.server.sharing', [
            'copies' => $copies,
            // shortcut: loads every team of the instance, switch to a searchable select when instances have thousands of teams
            'teams' => Team::query()
                ->whereKeyNot($this->server->team_id)
                ->orderBy('name')
                ->get(['id', 'name']),
        ]);
    }
}
