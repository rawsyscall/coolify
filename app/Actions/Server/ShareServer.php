<?php

namespace App\Actions\Server;

use App\Enums\ServerSharePermission;
use App\Models\Server;
use App\Models\ServerSetting;
use App\Models\Team;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Lorisleiva\Actions\Concerns\AsAction;

class ShareServer
{
    use AsAction;

    /**
     * Settings that a new shared copy takes from the source once: what the last checks found on the host,
     * and the first values of settings that the team can change later. The SSH host key is not here:
     * a copy always uses the pinned key and the checking mode of the source (SshMultiplexingHelper).
     */
    private const INITIAL_SETTINGS = [
        'is_reachable', 'is_usable',
        'docker_version', 'docker_version_checked_at', 'compose_version', 'compose_version_checked_at',
        'wildcard_domain', 'server_timezone',
    ];

    /**
     * Return the record that the team has for the host of the server, and create it as a shared copy when
     * the team has none. The caller authorizes: with the deploy permission, admins of the team get root access to the host.
     *
     * @param  list<ServerSharePermission>|null  $permissions  For a new copy; null gives every permission. An existing copy keeps its own.
     *
     * @throws \RuntimeException when the server cannot be shared
     */
    public function handle(Server $server, Team $team, ?array $permissions = null): Server
    {
        $permissions ??= ServerSharePermission::cases();

        return DB::transaction(function () use ($server, $team, $permissions): Server {
            $source = $server->lockSharingSource();
            if ((int) $source->team_id === (int) $team->id) {
                return $source;
            }
            if ($copy = $source->sharedCopies()->where('team_id', $team->id)->first()) {
                return $copy;
            }
            if ($source->isTransferredAway()) {
                throw new \RuntimeException('A server that was transferred to another Coolify instance cannot be shared.');
            }
            // shortcut: Swarm servers are not shared, add Swarm destinations to the copy when someone needs it.
            if ($source->isSwarm()) {
                throw new \RuntimeException('A Swarm server cannot be shared.');
            }
            Team::ensureServerCapacity($team->id);

            // Raw attributes keep the stored form of the proxy JSON.
            $copy = (new Server)->setRawAttributes([
                'name' => $source->name,
                'description' => $source->description,
                'team_id' => $team->id,
                'shared_from_server_id' => $source->id,
                'share_permissions' => json_encode(array_map(fn (ServerSharePermission $permission) => $permission->value, $permissions)),
                ...Arr::only($source->getAttributes(), Server::INHERITED_ATTRIBUTES),
            ]);
            $copy->save();

            $copy->settings->setRawAttributes([
                ...$copy->settings->getAttributes(),
                ...Arr::only($source->settings->getAttributes(), [...self::INITIAL_SETTINGS, ...ServerSetting::INHERITED_ATTRIBUTES]),
                // The source server runs Sentinel on the host.
                'is_sentinel_enabled' => false,
                'is_metrics_enabled' => false,
            ])->save();

            return $copy;
        });
    }
}
