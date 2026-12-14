<?php

namespace App\Services;

use App\Actions\Server\ShareServer;
use App\Enums\ServerSharePermission;
use App\Livewire\GlobalSearch;
use App\Models\Application;
use App\Models\Environment;
use App\Models\EnvironmentVariable;
use App\Models\GiteaApp;
use App\Models\GithubApp;
use App\Models\GitlabApp;
use App\Models\ImageScanIgnore;
use App\Models\ImageScanNotificationState;
use App\Models\LocalFileVolume;
use App\Models\LocalPersistentVolume;
use App\Models\ManagedDnsRecordReference;
use App\Models\PrivateKey;
use App\Models\Project;
use App\Models\ResourceLink;
use App\Models\S3Storage;
use App\Models\ScheduledDatabaseBackup;
use App\Models\ScheduledVolumeBackup;
use App\Models\Scopes\VisibleThroughAccessGrants;
use App\Models\SecretManagerLink;
use App\Models\Server;
use App\Models\Service;
use App\Models\SharedEnvironmentVariable;
use App\Models\SslCertificate;
use App\Models\StandaloneDocker;
use App\Models\SwarmDocker;
use App\Models\Tag;
use App\Models\Team;
use App\Services\Access\AccessResolver;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use RuntimeException;

class ResourceTeamMover
{
    /** @return list<string> */
    public function moveProject(Project $project, Team $team): array
    {
        return DB::transaction(function () use ($project, $team): array {
            $project = $project->newQueryWithoutScope(VisibleThroughAccessGrants::class)->lockForUpdate()->findOrFail($project->id);
            $oldTeamId = (int) $project->team_id;
            $this->requireAnotherTeam($oldTeamId, $team);
            $environments = $project->environments()->withoutGlobalScope(VisibleThroughAccessGrants::class)->get();
            $resources = $environments->toBase()->flatMap(fn (Environment $environment) => $this->resources($environment));

            $project->team_id = $team->id;
            $project->saveQuietly();
            $project->environment_variables()->where('team_id', $oldTeamId)->update(['team_id' => $team->id]);
            SharedEnvironmentVariable::where('type', 'environment')->where('team_id', $oldTeamId)
                ->whereIn('environment_id', $environments->modelKeys())->update(['team_id' => $team->id]);

            $warnings = $this->adopt($resources, $oldTeamId, $team, $project->id);

            return $this->finish('project', $project, $oldTeamId, $team, $warnings);
        });
    }

    /** @return list<string> */
    public function moveEnvironment(Environment $environment, Project $targetProject): array
    {
        return DB::transaction(function () use ($environment, $targetProject): array {
            $environment = $environment->newQueryWithoutScope(VisibleThroughAccessGrants::class)->lockForUpdate()->findOrFail($environment->id);
            $sourceProject = $environment->project()->withoutGlobalScope(VisibleThroughAccessGrants::class)->firstOrFail();
            $team = $targetProject->newQueryWithoutScope(VisibleThroughAccessGrants::class)->lockForUpdate()->findOrFail($targetProject->id)->team;
            $this->requireAnotherTeam($sourceProject->team_id, $team);
            if ($targetProject->environments()->withoutGlobalScope(VisibleThroughAccessGrants::class)->where('name', $environment->name)->exists()) {
                throw ValidationException::withMessages(['targetProjectId' => "The target project already has an environment named {$environment->name}."]);
            }

            $resources = $this->resources($environment);
            $environment->project_id = $targetProject->id;
            $environment->saveQuietly();
            $environment->environment_variables()->where('team_id', $sourceProject->team_id)->update(['team_id' => $team->id]);

            $warnings = $this->adopt($resources, $sourceProject->team_id, $team, $sourceProject->id, $targetProject->id);

            return $this->finish('environment', $environment, $sourceProject->team_id, $team, $warnings);
        });
    }

    /** @return list<string> */
    public function moveResource(Model $resource, Environment $targetEnvironment): array
    {
        return DB::transaction(function () use ($resource, $targetEnvironment): array {
            $resource = $resource->newQueryWithoutScope(VisibleThroughAccessGrants::class)->lockForUpdate()->findOrFail($resource->getKey());
            $sourceEnvironment = $resource->environment()->withoutGlobalScope(VisibleThroughAccessGrants::class)->firstOrFail();
            $sourceProject = $sourceEnvironment->project()->withoutGlobalScope(VisibleThroughAccessGrants::class)->firstOrFail();
            $targetEnvironment = $targetEnvironment->newQueryWithoutScope(VisibleThroughAccessGrants::class)->lockForUpdate()->findOrFail($targetEnvironment->id);
            $targetProject = $targetEnvironment->project()->withoutGlobalScope(VisibleThroughAccessGrants::class)->firstOrFail();
            $team = $targetProject->team;
            $this->requireAnotherTeam($sourceProject->team_id, $team);

            $resource->environment_id = $targetEnvironment->id;
            $warnings = $this->adopt(collect([$resource]), $sourceProject->team_id, $team, $sourceProject->id, $targetProject->id, $sourceEnvironment->id);

            // Canvas links only apply to two resources in the same environment.
            ResourceLink::where('environment_id', $sourceEnvironment->id)->where(fn ($query) => $query
                ->whereMorphedTo('source', $resource)->orWhereMorphedTo('target', $resource))->delete();

            return $this->finish('resource', $resource, $sourceProject->team_id, $team, $warnings);
        });
    }

    private function requireAnotherTeam(int $oldTeamId, Team $team): void
    {
        if ($oldTeamId === (int) $team->id) {
            throw ValidationException::withMessages(['teamId' => 'Choose a different team.']);
        }
    }

    /** @return Collection<int, Model> */
    private function resources(Environment $environment): Collection
    {
        $relations = ['applications', 'services', 'postgresqls', 'redis', 'mongodbs', 'mysqls', 'mariadbs', 'keydbs', 'dragonflies', 'clickhouses', 'sqlites'];
        $environment->load(array_fill_keys($relations, fn ($query) => $query->withoutGlobalScope(VisibleThroughAccessGrants::class)));

        return $environment->applications->toBase()->concat($environment->services)->concat($environment->databases());
    }

    /** @param Collection<int, Model> $resources
     * @return list<string>
     */
    private function adopt(Collection $resources, int $oldTeamId, Team $team, int $oldProjectId, ?int $targetProjectId = null, ?int $oldEnvironmentId = null): array
    {
        $warnings = [];
        $applicationIds = $resources->whereInstanceOf(Application::class)->pluck('id')->all();
        foreach ($resources as $resource) {
            $destination = $resource->destination;
            if (! $destination instanceof StandaloneDocker && ! $destination instanceof SwarmDocker) {
                throw new RuntimeException("{$resource->name} has no Docker destination.");
            }
            $oldServer = $destination->server;
            $targetDestination = $this->destinationForTeam($destination, $team);
            $resource->destination_id = $targetDestination->id;

            $serverIds = [(int) $oldServer->id => (int) $targetDestination->server_id];
            if ($resource instanceof Application) {
                $resource->private_key_id = $this->keyForTeam($resource->private_key, $team, $applicationIds);
                $this->moveGitSource($resource, $applicationIds, $oldTeamId, $team, $warnings);
                foreach (DB::table('additional_destinations')->where('application_id', $resource->id)->get() as $additional) {
                    $copy = $this->destinationForTeam(StandaloneDocker::findOrFail($additional->standalone_docker_id), $team);
                    DB::table('additional_destinations')->where('id', $additional->id)->update([
                        'server_id' => $copy->server_id,
                        'standalone_docker_id' => $copy->id,
                    ]);
                    $serverIds[$additional->server_id] = $copy->server_id;
                }
            }
            if ($resource instanceof Service) {
                $resource->server_id = $targetDestination->server_id;
            }
            $resource->saveQuietly();

            $dependents = $resource instanceof Service
                ? collect([$resource])->concat($resource->applications()->get())->concat($resource->databases()->get())
                : collect([$resource]);
            $this->moveBackups($dependents, $team);
            $this->moveSharedVariables($resource, $dependents, $oldTeamId, $team, $oldProjectId, $targetProjectId, $oldEnvironmentId, $serverIds, $warnings);
            $this->moveTags($resource, $team);

            if ($resource instanceof Application || $resource instanceof Service) {
                $resource->scheduled_tasks()->update(['team_id' => $team->id]);
            }
            foreach ($dependents as $dependent) {
                foreach ($serverIds as $oldServerId => $targetServerId) {
                    SslCertificate::where('resource_type', $dependent->getMorphClass())->where('resource_id', $dependent->id)
                        ->where('server_id', $oldServerId)->where('is_ca_certificate', false)->update(['server_id' => $targetServerId]);
                }
                ImageScanIgnore::whereMorphedTo('resource', $dependent)->where('team_id', $oldTeamId)->update(['team_id' => $team->id]);
                ImageScanNotificationState::whereMorphedTo('resource', $dependent)->where('team_id', $oldTeamId)->update(['team_id' => $team->id]);
                if (ManagedDnsRecordReference::whereMorphedTo('resource', $dependent)->exists()) {
                    $warnings[] = "Managed DNS for {$dependent->name} stays with the old team's DNS integration. Set up DNS management in the target team.";
                }
                if (SecretManagerLink::whereMorphedTo('resourceable', $dependent)->whereHas('integrationToken', fn ($query) => $query->where('team_id', '!=', $team->id))->exists()) {
                    $warnings[] = "The secret manager credentials for {$dependent->name} stay in the old team. Secrets cannot be fetched until you configure a secret manager connection in the target team.";
                }
            }
        }

        return $warnings;
    }

    private function destinationForTeam(StandaloneDocker|SwarmDocker $destination, Team $team): StandaloneDocker|SwarmDocker
    {
        $server = $destination->server ?? throw new RuntimeException("The Docker network {$destination->network} has no server.");
        // A new shared copy gets every permission. A copy that the team has already keeps its own, plus the one that its new resources need.
        $targetServer = ShareServer::run($server, $team);
        if (! $targetServer->sharePermits(ServerSharePermission::Deploy)) {
            $targetServer->forceFill(['share_permissions' => [...($targetServer->share_permissions ?? []), ServerSharePermission::Deploy->value]])->save();
        }
        $destinations = $destination instanceof StandaloneDocker ? $targetServer->standaloneDockers() : $targetServer->swarmDockers();
        $copy = $destinations->where('network', $destination->network)->first();
        if (! $copy) {
            // The network already exists on the host. Do not run the destination's remote creation hook.
            $copy = $destinations->make(['name' => $destination->name, 'network' => $destination->network]);
            $copy->uuid = new_public_id();
            $copy->saveQuietly();
        }

        return $copy;
    }

    /**
     * The key that the team uses instead of this key of another team: its own key with the same fingerprint,
     * or this key, moved to the team when nothing outside the move uses it, and copied otherwise.
     *
     * @param  list<int>  $applicationIds  Applications that move with the key
     * @param  list<int>  $serverIds  Server records that move with the key
     */
    public function keyForTeam(?PrivateKey $key, Team $team, array $applicationIds = [], ?Model $movingSource = null, array $serverIds = []): ?int
    {
        if (! $key || (int) $key->team_id === (int) $team->id) {
            return $key?->id;
        }
        $existing = PrivateKey::where('team_id', $team->id)->where('fingerprint', $key->fingerprint)->first();
        if ($existing) {
            return $existing->id;
        }
        if ($this->keyUsedOutsideMove($key, $applicationIds, $movingSource, $serverIds)) {
            $key = $key->replicate(['uuid']);
        }
        $key->team_id = $team->id;
        $key->allowLegacyKey = true;
        $key->withoutAuditLogging(fn () => $key->save());

        return $key->id;
    }

    /**
     * @param  list<int>  $applicationIds
     * @param  list<int>  $serverIds
     */
    private function keyUsedOutsideMove(PrivateKey $key, array $applicationIds, ?Model $movingSource, array $serverIds = []): bool
    {
        // Hidden and soft-deleted records can still use the key.
        if (Server::withTrashed()->where('private_key_id', $key->id)->whereIntegerNotInRaw('id', $serverIds)->exists()
            || Application::withoutGlobalScopes()->where('private_key_id', $key->id)->whereIntegerNotInRaw('id', $applicationIds)->exists()
            || S3Storage::where('private_key_id', $key->id)->exists()) {
            return true;
        }

        foreach ([GithubApp::class, GitlabApp::class, GiteaApp::class] as $sourceType) {
            $query = $sourceType::where('private_key_id', $key->id);
            if ($movingSource instanceof $sourceType) {
                $query->whereKeyNot($movingSource->id);
            }
            if ($query->exists()) {
                return true;
            }
        }

        return false;
    }

    /** @param list<int> $applicationIds */
    private function moveGitSource(Application $application, array $applicationIds, int $oldTeamId, Team $team, array &$warnings): void
    {
        if ($application->source_id === null || $application->source_type === null) {
            return;
        }
        $source = $application->source()->lockForUpdate()->first();
        if ((! $source instanceof GithubApp && ! $source instanceof GitlabApp && ! $source instanceof GiteaApp)
            || $source->is_system_wide || (int) $source->team_id === (int) $team->id) {
            return;
        }
        $usedElsewhere = $source->applications()->withoutGlobalScope(VisibleThroughAccessGrants::class)
            ->whereIntegerNotInRaw('applications.id', $applicationIds)->exists();
        if ((int) $source->team_id !== $oldTeamId || $usedElsewhere) {
            $warnings[] = "{$application->name} keeps using the Git source {$source->name} from its original team.";

            return;
        }
        // Keep the same source ID: Git provider webhooks route by this source row.
        $source->private_key_id = $this->keyForTeam($source->privateKey, $team, $applicationIds, $source);
        $source->team_id = $team->id;
        $source->saveQuietly();
    }

    private function storageForTeam(S3Storage $storage, Team $team): S3Storage
    {
        if ((int) $storage->team_id === (int) $team->id) {
            return $storage;
        }
        // The stored access key is encrypted, so compare it after narrowing by endpoint and bucket.
        $existing = S3Storage::where('team_id', $team->id)->where('type', $storage->getRawOriginal('type'))
            ->where('endpoint', $storage->endpoint)->where('bucket', $storage->bucket)->get()
            ->first(fn (S3Storage $candidate) => $candidate->key === $storage->key);
        if ($existing) {
            return $existing;
        }
        $copy = $storage->replicate(['uuid']);
        $copy->team_id = $team->id;
        $copy->private_key_id = $this->keyForTeam($storage->privateKey, $team);
        $copy->withoutAuditLogging(fn () => $copy->save());

        return $copy;
    }

    /** @param Collection<int, Model> $dependents */
    private function moveBackups(Collection $dependents, Team $team): void
    {
        foreach ($dependents as $dependent) {
            foreach (ScheduledDatabaseBackup::whereMorphedTo('database', $dependent)->with(['s3', 's3Storages'])->get() as $backup) {
                $this->moveBackup($backup, $team);
            }
            foreach ([LocalPersistentVolume::class, LocalFileVolume::class] as $volumeType) {
                $volumeIds = $volumeType::whereMorphedTo('resource', $dependent)->select('id');
                $backups = ScheduledVolumeBackup::where('backupable_type', (new $volumeType)->getMorphClass())
                    ->whereIn('backupable_id', $volumeIds)->with(['s3', 's3Storages'])->get();
                foreach ($backups as $backup) {
                    $this->moveBackup($backup, $team);
                }
            }
        }
    }

    private function moveBackup(ScheduledDatabaseBackup|ScheduledVolumeBackup $backup, Team $team): void
    {
        $storageIds = $backup->selectedS3Storages()->prepend($backup->s3)->filter()->unique('id')
            ->mapWithKeys(fn (S3Storage $storage) => [$storage->id => $this->storageForTeam($storage, $team)->id]);
        $backup->team_id = $team->id;
        $backup->s3_storage_id = $storageIds->get($backup->s3_storage_id);
        $backup->syncS3Storages($storageIds->values()->all());

        // Existing backups are only downloadable through a storage owned by the schedule's team.
        $executions = $backup->executions()->reorder();
        $replicas = $executions->getRelated()->s3Replicas()->getRelated()->newQuery()
            ->whereIn('execution_id', (clone $executions)->select('id')->getQuery());
        $historicalIds = (clone $replicas)->whereNotNull('s3_storage_id')->distinct()->pluck('s3_storage_id');
        if ($backup instanceof ScheduledVolumeBackup) {
            $historicalIds = $historicalIds->merge((clone $executions)->whereNotNull('s3_storage_id')->distinct()->pluck('s3_storage_id'));
        }
        foreach (S3Storage::whereKey($historicalIds->unique()->values()->all())->get() as $storage) {
            $targetId = $storageIds->get($storage->id) ?? $this->storageForTeam($storage, $team)->id;
            if ($targetId === $storage->id) {
                continue;
            }
            (clone $replicas)->where('s3_storage_id', $storage->id)->update(['s3_storage_id' => $targetId]);
            if ($backup instanceof ScheduledVolumeBackup) {
                (clone $executions)->where('s3_storage_id', $storage->id)->update(['s3_storage_id' => $targetId]);
            }
        }
    }

    /** @param Collection<int, Model> $dependents
     * @param  array<int, int>  $serverIds
     */
    private function moveSharedVariables(Model $resource, Collection $dependents, int $oldTeamId, Team $team, int $oldProjectId, ?int $targetProjectId, ?int $oldEnvironmentId, array $serverIds, array &$warnings): void
    {
        $scopeIds = ['team' => [$oldTeamId => $team->id], 'server' => $serverIds];
        if ($targetProjectId !== null) {
            $scopeIds['project'] = [$oldProjectId => $targetProjectId];
        }
        if ($oldEnvironmentId !== null) {
            $scopeIds['environment'] = [$oldEnvironmentId => $resource->environment_id];
        }
        $values = $dependents->flatMap(fn (Model $dependent) => EnvironmentVariable::whereMorphedTo('resourceable', $dependent)->get(['value'])->pluck('value'));
        if ($resource instanceof Application || $resource instanceof Service) {
            $values->push(EnvironmentVariable::composeReferenceText($resource->docker_compose_raw));
        }
        $keys = [];
        foreach ($values as $value) {
            preg_match_all(SHARED_VARIABLE_REFERENCE_PATTERN, (string) $value, $matches, PREG_SET_ORDER);
            foreach ($matches as [, $scope, $key]) {
                if (isset($scopeIds[$scope])) {
                    $keys[$scope][$key] = true;
                }
            }
        }
        foreach ($keys as $scope => $scopeKeys) {
            $column = "{$scope}_id";
            $source = SharedEnvironmentVariable::where('team_id', $oldTeamId)->where('type', $scope)
                ->whereIn($column, array_keys($scopeIds[$scope]))->whereIn('key', array_keys($scopeKeys))->get();
            foreach ($source as $variable) {
                $targetId = $scopeIds[$scope][$variable->{$column}];
                $existing = SharedEnvironmentVariable::where('team_id', $team->id)->where('type', $scope)
                    ->where($column, $targetId)->where('key', $variable->key)->first();
                if ($existing) {
                    if ($scope === 'team' && $existing->value !== $variable->value) {
                        $warnings[] = "The target team's value for team.{$variable->key} differs and was kept.";
                    }

                    continue;
                }
                $copy = $variable->replicate();
                $copy->team_id = $team->id;
                $copy->{$column} = $targetId;
                $copy->saveQuietly();
            }
        }
    }

    private function moveTags(Model $resource, Team $team): void
    {
        $tags = $resource->tags();
        foreach ($tags->get() as $tag) {
            if ((int) $tag->team_id === (int) $team->id && $tag->team_id !== null) {
                continue;
            }
            $name = strtolower(trim($tag->name));
            $copy = Tag::where('team_id', $team->id)->whereRaw('LOWER(name) = ?', [$name])->first()
                ?? Tag::create(['team_id' => $team->id, 'name' => $name]);
            $tags->syncWithoutDetaching([$copy->id]);
            $tags->detach($tag->id);
        }
    }

    /** @param list<string> $warnings
     * @return list<string>
     */
    private function finish(string $type, Model $record, int $oldTeamId, Team $team, array $warnings): array
    {
        $warnings = array_values(array_unique($warnings));
        auditLog("ui.{$type}.moved_to_team", [
            'team_id' => $team->id,
            'source_team_id' => $oldTeamId,
            'target_team_id' => $team->id,
            "{$type}_uuid" => $record->uuid,
            'warnings' => $warnings,
        ]);
        DB::afterCommit(function () use ($oldTeamId, $team): void {
            GlobalSearch::clearTeamCache($oldTeamId);
            GlobalSearch::clearTeamCache($team->id);
            app(AccessResolver::class)->flush();
        });

        return $warnings;
    }
}
