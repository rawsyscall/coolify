<?php

namespace App\Policies;

use App\Enums\AccessLevel;
use App\Enums\ServerSharePermission;
use App\Models\Server;
use App\Models\User;
use App\Services\Access\AccessResolver;
use Illuminate\Auth\Access\Response;

class ServerPolicy
{
    /**
     * Determine whether the user can view any models.
     */
    public function viewAny(User $user): bool
    {
        return true;
    }

    /**
     * Determine whether the user can view the model. A member of a team with a shared copy sees the source
     * server only on a host-level page that the copy has the permission for (Server::forHostPage()).
     */
    public function view(User $user, Server $server): bool
    {
        return $user->teams->contains('id', $server->team_id)
            || ($server->hostPagePermission !== null && $this->sharedWith($user, $server, $server->hostPagePermission, asAdmin: false));
    }

    /**
     * Determine whether the user can read the shared variables of the server (team-wide read).
     */
    public function viewSharedVariables(User $user, Server $server): bool
    {
        return app(AccessResolver::class)->allowsTeamWide($user, AccessLevel::Read, $server->team_id);
    }

    /**
     * Determine whether the user can read the traffic analytics of the whole server (team-wide read).
     * Server traffic covers every resource on the server, so a member limited to some projects cannot read it.
     */
    public function viewTrafficAnalytics(User $user, Server $server): bool
    {
        return app(AccessResolver::class)->allowsTeamWide($user, AccessLevel::Read, $server->team_id);
    }

    /**
     * Determine whether the user can create models.
     */
    public function create(User $user): bool
    {
        return $user->isAdmin();
    }

    /**
     * Determine whether the user can place a resource on the server: create, clone, or migrate one there,
     * or add the server to an application.
     *
     * The Coolify host needs a team admin, which is an instance admin for the localhost server.
     * Other servers need team-wide write, or write on a resource that already runs there.
     */
    public function placeResource(User $user, Server $server): Response
    {
        if (! $server->sharePermits(ServerSharePermission::Deploy)) {
            return Response::deny('The team that shares this server does not let your team place resources on it.');
        }

        $resolver = app(AccessResolver::class);
        $teamId = (int) $server->team_id;
        $teamWideWrite = $resolver->allowsTeamWide($user, AccessLevel::Write, $teamId);

        if ($server->isLocalhost()) {
            return $teamWideWrite && $user->isAdminOfTeam($teamId)
                ? Response::allow()
                : Response::deny('Only an admin can place resources on the server that runs Coolify.');
        }

        return $teamWideWrite || $resolver->allowsOnServer($user, AccessLevel::Write, $server)
            ? Response::allow()
            : Response::deny('You need write access on the whole team, or on a resource that already runs on this server, to place resources on it.');
    }

    /**
     * Determine whether the user can update the model. This covers the SSH connection and every host-level
     * function, so it is denied for a shared copy (see manageHost).
     */
    public function update(User $user, Server $server): bool
    {
        return $this->manageHost($user, $server);
    }

    /**
     * Determine whether the user can change what a team owns on its server record: the name, the description,
     * the wildcard domain, the timezone, build and disk usage settings, destinations, and server variables.
     * Also allowed on a shared copy.
     */
    public function updateSettings(User $user, Server $server): bool
    {
        return $user->isAdminOfTeam($server->team_id);
    }

    /**
     * Determine whether the user can transfer the server to another Coolify instance.
     *
     * A transfer sends every secret of the server, also locked environment variables, to the target, so only owners may start it.
     */
    public function transfer(User $user, Server $server): bool
    {
        // A shared host has records in several teams, and a transfer would move only one of them.
        return $user->roleInTeam($server->team_id) === 'owner'
            && ! $server->isShared()
            && ! $server->sharedCopies()->exists();
    }

    /**
     * Determine whether the user can delete the model.
     */
    public function delete(User $user, Server $server): bool
    {
        return $user->isAdminOfTeam($server->team_id);
    }

    /**
     * Determine whether the user can restore the model.
     */
    public function restore(User $user, Server $server): bool
    {
        return false;
    }

    /**
     * Determine whether the user can permanently delete the model.
     */
    public function forceDelete(User $user, Server $server): bool
    {
        return false;
    }

    /**
     * Determine whether the user can manage proxy (start/stop/restart).
     */
    public function manageProxy(User $user, Server $server): bool
    {
        return $this->manageHost($user, $server, ServerSharePermission::Proxy);
    }

    /**
     * Determine whether the user can manage sentinel (start/stop).
     */
    public function manageSentinel(User $user, Server $server): bool
    {
        return $this->manageHost($user, $server, ServerSharePermission::Sentinel);
    }

    /**
     * Determine whether the user can view Sentinel configuration and logs.
     */
    public function viewSentinel(User $user, Server $server): bool
    {
        return $this->manageHost($user, $server, ServerSharePermission::Sentinel);
    }

    /**
     * Determine whether the user can manage CA certificates.
     */
    public function manageCaCertificate(User $user, Server $server): bool
    {
        return $this->manageHost($user, $server, ServerSharePermission::CaCertificate);
    }

    /**
     * Determine whether the user can manage the host-level functions of the server: the proxy, Sentinel,
     * Docker cleanup, patches, log drains, the CA certificate, and the SSH connection.
     *
     * A shared copy never manages them. Its team works on the source server, on the pages that the copy has
     * a permission for: so the admins of such a team are allowed on the source server, but only for that
     * function. The function is the argument, or the page that the server was loaded for (Server::forHostPage()).
     */
    public function manageHost(User $user, Server $server, ?ServerSharePermission $permission = null): bool
    {
        if ($server->isShared()) {
            return false;
        }
        $permission ??= $server->hostPagePermission;

        return $user->isAdminOfTeam($server->team_id)
            || ($permission !== null && $permission->managesHost() && $this->sharedWith($user, $server, $permission, asAdmin: true));
    }

    /**
     * Determine whether the user can view security views.
     */
    public function viewSecurity(User $user, Server $server): bool
    {
        return $user->isAdminOfTeam($server->team_id)
            || $this->sharedWith($user, $server, ServerSharePermission::Patches, asAdmin: true);
    }

    /**
     * Whether the user is a member (or an admin) of a team whose shared copy of the server has the permission.
     */
    private function sharedWith(User $user, Server $server, ServerSharePermission $permission, bool $asAdmin): bool
    {
        return ! $server->isShared() && $server->sharedCopies->contains(
            fn (Server $copy) => $copy->sharePermits($permission)
                && ($asAdmin ? $user->isAdminOfTeam($copy->team_id) : $user->teams->contains('id', $copy->team_id))
        );
    }
}
