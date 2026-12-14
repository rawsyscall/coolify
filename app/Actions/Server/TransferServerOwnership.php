<?php

namespace App\Actions\Server;

use App\Enums\ServerSharePermission;
use App\Livewire\GlobalSearch;
use App\Models\ApplicationDeploymentQueue;
use App\Models\Server;
use App\Models\Service;
use App\Models\SharedEnvironmentVariable;
use App\Models\SslCertificate;
use App\Models\StandaloneDocker;
use App\Models\Team;
use App\Services\ResourceTeamMover;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Lorisleiva\Actions\Concerns\AsAction;

class TransferServerOwnership
{
    use AsAction;

    /**
     * Settings that the team of a server record owns (ServerPolicy::updateSettings). The other settings describe the host.
     */
    private const TEAM_SETTINGS = [
        'wildcard_domain', 'server_timezone', 'concurrent_builds', 'dynamic_timeout', 'deployment_queue_limit',
        'backup_compression_cpu_percentage', 'server_disk_usage_notification_threshold',
        'server_disk_usage_check_frequency', 'server_disk_usage_notification_interval_hours',
    ];

    /**
     * Make another team the owner of the host of the server.
     *
     * The server record keeps the host (the SSH connection, the proxy, Sentinel, and every host-level setting)
     * and goes to the new owner team, together with the SSH key. The old owner team gets the shared copy, with
     * every permission. What a team owns on its record (the name, the team settings, the destinations with
     * their resources, and the server variables) changes sides with the team, so no resource moves on the host.
     * The caller authorizes.
     *
     * @return Server the shared copy that the old owner team has now
     *
     * @throws \RuntimeException|ValidationException when the ownership cannot move
     */
    public function handle(Server $server, Team $team): Server
    {
        return DB::transaction(function () use ($server, $team): Server {
            $source = $server->lockSharingSource();
            if ((int) $source->team_id === (int) $team->id) {
                throw new \RuntimeException('This team owns the server already.');
            }
            if ($source->isLocalhost()) {
                throw new \RuntimeException('The server that runs Coolify stays with its team.');
            }
            $oldTeamId = (int) $source->team_id;
            // The new owner needs a record to change sides with. ShareServer refuses a Swarm server and a
            // transferred server, and checks the server limit of the team.
            $copy = ShareServer::run($source, $team);

            $this->swapTeamData($source, $copy);
            $copy->forceFill(['team_id' => $oldTeamId, 'share_permissions' => ServerSharePermission::values()])->save();

            $source->team_id = $team->id;
            $source->private_key_id = app(ResourceTeamMover::class)->keyForTeam(
                $source->privateKey, $team, serverIds: [$source->id, ...$source->sharedCopies()->pluck('id')->all()],
            );
            // The saved hook gives a copied key to the shared copies, and resets the SSH connection of that key.
            $source->unsetRelation('privateKey')->save();

            Server::flushIdentityMap();
            GlobalSearch::clearTeamCache($oldTeamId);
            GlobalSearch::clearTeamCache($team->id);

            return $copy->refresh();
        });
    }

    /**
     * Swap what the teams of the two records own on them.
     */
    private function swapTeamData(Server $source, Server $copy): void
    {
        foreach ([[$source, $copy, ['name', 'description']], [$source->settings, $copy->settings, self::TEAM_SETTINGS]] as [$one, $other, $columns]) {
            $ofOne = Arr::only($one->getAttributes(), $columns);
            // Raw attributes keep the stored form. Saved quietly: a settings hook must not restart Sentinel.
            $one->setRawAttributes([...$one->getAttributes(), ...Arr::only($other->getAttributes(), $columns)])->saveQuietly();
            $other->setRawAttributes([...$other->getAttributes(), ...$ofOne])->saveQuietly();
        }

        // (server_id, network) is unique and both records can have the same network, so the destinations
        // of one record step aside first. Query updates: the network exists on the host already.
        $destinations = StandaloneDocker::where('server_id', $source->id)->get(['id', 'network']);
        foreach ($destinations as $destination) {
            StandaloneDocker::whereKey($destination->id)->update(['network' => "ownership-transfer-{$destination->id}"]);
        }
        StandaloneDocker::where('server_id', $copy->id)->update(['server_id' => $source->id]);
        foreach ($destinations as $destination) {
            StandaloneDocker::whereKey($destination->id)->update(['server_id' => $copy->id, 'network' => $destination->network]);
        }

        // What points at the record of a team next to its destination.
        // shortcut: image scan results stay with the record and are found again by the next scan, swap image_scans and image_sboms when a rescan gets expensive.
        $swap = DB::raw("CASE server_id WHEN {$source->id} THEN {$copy->id} ELSE {$source->id} END");
        foreach ([
            DB::table('additional_destinations'),
            Service::withoutGlobalScopes(),
            ApplicationDeploymentQueue::withoutGlobalScopes(),
            SharedEnvironmentVariable::withoutGlobalScopes(),
            SslCertificate::withoutGlobalScopes()->where('is_ca_certificate', false),
        ] as $query) {
            $query->whereIn('server_id', [$source->id, $copy->id])->update(['server_id' => $swap]);
        }
    }
}
