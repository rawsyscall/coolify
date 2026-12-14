<?php

use App\Actions\Server\ShareServer;
use App\Enums\ServerSharePermission;
use App\Livewire\GlobalSearch;
use App\Livewire\Project\Shared\MoveToTeam;
use App\Models\Application;
use App\Models\AuditEvent;
use App\Models\DnsProviderZone;
use App\Models\Environment;
use App\Models\GithubApp;
use App\Models\ImageScanIgnore;
use App\Models\ImageScanNotificationState;
use App\Models\InstanceSettings;
use App\Models\IntegrationToken;
use App\Models\ManagedDnsRecord;
use App\Models\PrivateKey;
use App\Models\Project;
use App\Models\S3Storage;
use App\Models\ScheduledVolumeBackup;
use App\Models\Server;
use App\Models\Service;
use App\Models\SharedEnvironmentVariable;
use App\Models\SslCertificate;
use App\Models\StandaloneDocker;
use App\Models\StandalonePostgresql;
use App\Models\Tag;
use App\Models\Team;
use App\Models\User;
use App\Services\Access\AccessResolver;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Process;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use phpseclib3\Crypt\EC;

uses(RefreshDatabase::class);

beforeEach(function () {
    Server::flushIdentityMap();
    Process::fake();
    $this->withoutVite();
    InstanceSettings::forceCreate(['id' => 0]);

    $rootTeam = Team::factory()->create(['id' => 0]);
    $this->admin = User::factory()->create();
    $rootTeam->members()->attach($this->admin->id, ['role' => 'admin']);
    $this->sourceTeam = Team::factory()->create(['name' => 'Source team']);
    $this->targetTeam = Team::factory()->create(['name' => 'Target team']);
    $this->sourceTeam->members()->attach($this->admin->id, ['role' => 'owner']);
    $this->actingAs($this->admin);
    session(['currentTeam' => $this->sourceTeam]);

    $this->sourceProject = Project::factory()->create(['team_id' => $this->sourceTeam->id]);
    $this->sourceEnvironment = $this->sourceProject->environments()->firstOrFail();
    $this->targetProject = Project::factory()->create(['team_id' => $this->targetTeam->id]);
    $this->targetEnvironment = $this->targetProject->environments()->firstOrFail();
    $serverKey = PrivateKey::factory()->create([
        'team_id' => $this->sourceTeam->id,
        'private_key' => EC::createKey('Ed25519')->toString('OpenSSH'),
    ]);
    $this->server = Server::factory()->create(['team_id' => $this->sourceTeam->id, 'private_key_id' => $serverKey->id]);
    $this->destination = StandaloneDocker::create(['server_id' => $this->server->id, 'name' => 'Application network', 'network' => 'application-network']);
    $this->resourceAttributes = [
        'environment_id' => $this->sourceEnvironment->id,
        'destination_id' => $this->destination->id,
        'destination_type' => $this->destination->getMorphClass(),
    ];
});

function moveSingleResourceToTeam($context, Application|Service|StandalonePostgresql $resource): Testable
{
    return Livewire::test(MoveToTeam::class, ['resource' => $resource])
        ->set('teamId', $context->targetTeam->id)
        ->set('targetProjectId', $context->targetProject->id)
        ->set('targetEnvironmentId', $context->targetEnvironment->id)
        ->call('move');
}

function createTeamMoveGithubSource(Team $team, string $name, int $appId, ?PrivateKey $key = null): GithubApp
{
    return GithubApp::forceCreate([
        'team_id' => $team->id,
        'name' => $name,
        'api_url' => 'https://api.github.com',
        'html_url' => 'https://github.com',
        'app_id' => $appId,
        'installation_id' => $appId + 100,
        'private_key_id' => $key?->id,
    ]);
}

function createTeamMoveSharedVariable(Team $team, string $type, int $scopeId, string $key, string $value): SharedEnvironmentVariable
{
    return SharedEnvironmentVariable::create([
        'team_id' => $team->id,
        'type' => $type,
        "{$type}_id" => $scopeId,
        'key' => $key,
        'value' => $value,
    ]);
}

test('an instance admin outside the target team can move a project without touching the running application', function () {
    expect($this->targetTeam->members()->where('users.id', $this->admin->id)->exists())->toBeFalse();
    $app = Application::factory()->create($this->resourceAttributes + ['status' => 'running:healthy']);
    $uuid = $app->uuid;
    $projectVariable = createTeamMoveSharedVariable($this->sourceTeam, 'project', $this->sourceProject->id, 'PROJECT_VALUE', 'project');
    $environmentVariable = createTeamMoveSharedVariable($this->sourceTeam, 'environment', $this->sourceEnvironment->id, 'ENVIRONMENT_VALUE', 'environment');
    Cache::put(GlobalSearch::getCacheKey($this->sourceTeam->id), ['source']);
    Cache::put(GlobalSearch::getCacheKey($this->targetTeam->id), ['target']);
    Process::fake();

    Livewire::test(MoveToTeam::class, ['project' => $this->sourceProject])
        ->set('teamId', $this->targetTeam->id)
        ->call('move')->assertDispatched('success', 'Moved to team Target team.');

    $app->refresh();
    $copy = $app->destination->server;
    expect($this->sourceProject->fresh()->team_id)->toBe($this->targetTeam->id)
        ->and($this->sourceEnvironment->fresh()->project_id)->toBe($this->sourceProject->id)
        ->and($app->uuid)->toBe($uuid)
        ->and($app->status)->toBe('running:healthy')
        ->and($app->destination->network)->toBe('application-network')
        ->and($app->destination->name)->toBe('Application network')
        ->and($copy->team_id)->toBe($this->targetTeam->id)
        ->and($copy->shared_from_server_id)->toBe($this->server->id)
        ->and($this->server->fresh()->team_id)->toBe($this->sourceTeam->id)
        ->and($projectVariable->fresh()->team_id)->toBe($this->targetTeam->id)
        ->and($environmentVariable->fresh()->team_id)->toBe($this->targetTeam->id)
        ->and(Cache::has(GlobalSearch::getCacheKey($this->sourceTeam->id)))->toBeFalse()
        ->and(Cache::has(GlobalSearch::getCacheKey($this->targetTeam->id)))->toBeFalse();
    $audit = AuditEvent::where('event', 'ui.project.moved_to_team')->sole();
    expect($audit->resource_uuid)->toBe($this->sourceProject->uuid)
        ->and($audit->metadata['source_team_id'])->toBe($this->sourceTeam->id)
        ->and($audit->metadata['target_team_id'])->toBe($this->targetTeam->id)
        ->and($audit->metadata['warnings'])->toBe([]);
    Process::assertNothingRan();
});

test('a resource move reuses the target team shared server and moves its extra destination and tags', function () {
    $app = Application::factory()->create($this->resourceAttributes);
    $copy = ShareServer::run($this->server, $this->targetTeam);
    $network = $copy->standaloneDockers()->create(['network' => $this->destination->network, 'name' => 'Reuse this destination']);
    $extraServer = Server::factory()->create(['team_id' => $this->sourceTeam->id]);
    $extraDestination = $extraServer->standaloneDockers()->firstOrFail();
    $app->additional_servers()->attach($extraServer->id, ['standalone_docker_id' => $extraDestination->id, 'status' => 'running']);
    $sourceTag = Tag::create(['name' => 'Production', 'team_id' => $this->sourceTeam->id]);
    $targetTag = Tag::create(['name' => 'production', 'team_id' => $this->targetTeam->id]);
    $app->tags()->attach($sourceTag->id);

    moveSingleResourceToTeam($this, $app)->assertHasNoErrors()->assertDispatched('success');

    $app->refresh();
    $extra = $app->additional_servers()->sole();
    expect($app->environment_id)->toBe($this->targetEnvironment->id)
        ->and($app->destination_id)->toBe($network->id)
        ->and($this->server->sharedCopies()->where('team_id', $this->targetTeam->id)->count())->toBe(1)
        ->and($extra->team_id)->toBe($this->targetTeam->id)
        ->and($extra->shared_from_server_id)->toBe($extraServer->id)
        ->and($extra->pivot->status)->toBe('running')
        ->and($extra->standaloneDockers()->findOrFail($extra->pivot->standalone_docker_id)->network)->toBe($extraDestination->network)
        ->and($app->tags()->pluck('tags.id')->all())->toBe([$targetTag->id])
        ->and(Tag::findOrFail($sourceTag->id)->team_id)->toBe($this->sourceTeam->id);
});

test('a deploy key used only by the moved application moves with it', function () {
    $key = PrivateKey::factory()->create(['team_id' => $this->sourceTeam->id, 'is_git_related' => true]);
    $app = Application::factory()->create($this->resourceAttributes + ['private_key_id' => $key->id]);

    moveSingleResourceToTeam($this, $app)->assertDispatched('success');

    $movedKey = PrivateKey::where('fingerprint', $key->fingerprint)->sole();
    expect($movedKey->id)->toBe($key->id)
        ->and($movedKey->uuid)->toBe($key->uuid)
        ->and($movedKey->team_id)->toBe($this->targetTeam->id)
        ->and($app->fresh()->private_key_id)->toBe($key->id);
});

test('a project move moves a shared deploy key once for both applications', function () {
    $key = PrivateKey::factory()->create(['team_id' => $this->sourceTeam->id, 'is_git_related' => true]);
    $apps = Application::factory()->count(2)->create($this->resourceAttributes + ['private_key_id' => $key->id]);

    Livewire::test(MoveToTeam::class, ['project' => $this->sourceProject])
        ->set('teamId', $this->targetTeam->id)->call('move')->assertDispatched('success');

    $movedKey = PrivateKey::where('fingerprint', $key->fingerprint)->sole();
    expect($movedKey->id)->toBe($key->id)
        ->and($movedKey->team_id)->toBe($this->targetTeam->id)
        ->and($apps->map(fn (Application $app) => $app->fresh()->private_key_id)->all())->toBe([$key->id, $key->id]);
});

test('a deploy key still used by another application is copied', function (bool $deleted) {
    $key = PrivateKey::factory()->create(['team_id' => $this->sourceTeam->id, 'is_git_related' => true]);
    $moved = Application::factory()->create($this->resourceAttributes + ['private_key_id' => $key->id]);
    $staying = Application::factory()->create($this->resourceAttributes + ['private_key_id' => $key->id]);
    if ($deleted) {
        $staying->deleteQuietly();
    }

    moveSingleResourceToTeam($this, $moved)->assertDispatched('success');

    $copy = PrivateKey::where('team_id', $this->targetTeam->id)->where('fingerprint', $key->fingerprint)->sole();
    expect($copy->private_key)->toBe($key->private_key)
        ->and($copy->name)->toBe($key->name)
        ->and($copy->description)->toBe($key->description)
        ->and($copy->is_git_related)->toBeTrue()
        ->and($copy->uuid)->not->toBe($key->uuid)
        ->and($key->fresh()->team_id)->toBe($this->sourceTeam->id)
        ->and($staying->fresh()->private_key_id)->toBe($key->id)
        ->and($moved->fresh()->private_key_id)->toBe($copy->id);
})->with(['active application' => false, 'soft-deleted application' => true]);

test('a deploy key still used by a server is copied', function (bool $deleted) {
    $key = PrivateKey::factory()->create(['team_id' => $this->sourceTeam->id]);
    $server = Server::factory()->create(['team_id' => $this->sourceTeam->id, 'private_key_id' => $key->id]);
    if ($deleted) {
        $server->deleteQuietly();
    }
    $app = Application::factory()->create($this->resourceAttributes + ['private_key_id' => $key->id]);

    moveSingleResourceToTeam($this, $app)->assertDispatched('success');

    $copy = PrivateKey::where('team_id', $this->targetTeam->id)->where('fingerprint', $key->fingerprint)->sole();
    expect($server->fresh()->private_key_id)->toBe($key->id)
        ->and($key->fresh()->team_id)->toBe($this->sourceTeam->id)
        ->and($app->fresh()->private_key_id)->toBe($copy->id);
})->with(['active server' => false, 'soft-deleted server' => true]);

test('a moved application reuses a deploy key with the same fingerprint in the target team', function () {
    $key = PrivateKey::factory()->create(['team_id' => $this->sourceTeam->id, 'is_git_related' => true]);
    $existing = PrivateKey::factory()->create([
        'team_id' => $this->targetTeam->id,
        'private_key' => $key->private_key,
        'is_git_related' => true,
    ]);
    $app = Application::factory()->create($this->resourceAttributes + ['private_key_id' => $key->id]);

    moveSingleResourceToTeam($this, $app)->assertDispatched('success');

    $targetKey = PrivateKey::where('team_id', $this->targetTeam->id)->sole();
    expect($targetKey->id)->toBe($existing->id)
        ->and($key->fresh()->team_id)->toBe($this->sourceTeam->id)
        ->and($app->fresh()->private_key_id)->toBe($existing->id);
});

test('a project move keeps the GitHub app identity and moves only sources used exclusively by moved applications', function () {
    $key = PrivateKey::factory()->create(['team_id' => $this->sourceTeam->id, 'is_git_related' => true]);
    $exclusive = createTeamMoveGithubSource($this->sourceTeam, 'Exclusive GitHub App', 21, $key);
    $shared = createTeamMoveGithubSource($this->sourceTeam, 'Shared GitHub App', 22);
    $anotherProject = Project::factory()->create(['team_id' => $this->sourceTeam->id]);
    $anotherEnvironment = $anotherProject->environments()->firstOrFail();
    $moved = Application::factory()->count(2)->create($this->resourceAttributes + ['source_type' => $exclusive->getMorphClass(), 'source_id' => $exclusive->id]);
    $retaining = Application::factory()->create($this->resourceAttributes + ['source_type' => $shared->getMorphClass(), 'source_id' => $shared->id]);
    $outside = Application::factory()->create(['environment_id' => $anotherEnvironment->id] + $this->resourceAttributes + ['source_type' => $shared->getMorphClass(), 'source_id' => $shared->id]);

    $warning = "{$retaining->name} keeps using the Git source Shared GitHub App from its original team.";
    Livewire::test(MoveToTeam::class, ['project' => $this->sourceProject])
        ->set('teamId', $this->targetTeam->id)->call('move')->assertDispatched('success')->assertSee($warning);

    expect(GithubApp::where('app_id', 21)->sole()->id)->toBe($exclusive->id)
        ->and($exclusive->fresh()->team_id)->toBe($this->targetTeam->id)
        ->and($exclusive->fresh()->private_key_id)->toBe($key->id)
        ->and($key->fresh()->team_id)->toBe($this->targetTeam->id)
        ->and($shared->fresh()->team_id)->toBe($this->sourceTeam->id)
        ->and($moved->map(fn (Application $app) => $app->fresh()->source_id)->all())->toBe([$exclusive->id, $exclusive->id])
        ->and($retaining->fresh()->source_id)->toBe($shared->id)
        ->and($outside->fresh()->source_id)->toBe($shared->id)
        ->and(AuditEvent::where('event', 'ui.project.moved_to_team')->sole()->metadata['warnings'])->toBe([$warning]);
});

test('backup schedules and their storage destinations and scheduled tasks follow their resources', function () {
    $db = StandalonePostgresql::create($this->resourceAttributes + ['name' => 'Database', 'postgres_password' => 'test password']);
    $certificateAttributes = ['ssl_certificate' => 'certificate data', 'ssl_private_key' => 'key data', 'server_id' => $this->server->id, 'valid_until' => '2030-01-01'];
    $certificate = $db->sslCertificates()->create(['common_name' => 'Database certificate'] + $certificateAttributes);
    $ca = SslCertificate::create(['common_name' => 'Host CA', 'is_ca_certificate' => true] + $certificateAttributes);
    $app = Application::factory()->create($this->resourceAttributes);
    $task = $app->scheduled_tasks()->create(['team_id' => $this->sourceTeam->id, 'name' => 'Check', 'command' => 'true', 'frequency' => '0 * * * *']);
    $storageAttributes = ['name' => 'Offsite', 'key' => 'backup access', 'secret' => 'secret', 'bucket' => 'backups', 'endpoint' => 'https://example.test'];
    $storage = S3Storage::create(['team_id' => $this->sourceTeam->id] + $storageAttributes);
    $secondary = S3Storage::create(['team_id' => $this->sourceTeam->id, 'bucket' => 'backups-secondary'] + $storageAttributes);
    $targetStorage = S3Storage::create(['team_id' => $this->targetTeam->id] + $storageAttributes);
    $backup = $db->scheduledBackups()->create(['team_id' => $this->sourceTeam->id, 'frequency' => '0 * * * *', 's3_storage_id' => $storage->id]);
    $backup->syncS3Storages([$storage->id, $secondary->id]);
    $execution = $backup->executions()->create(['status' => 'success', 'filename' => 'database.sql', 's3_uploaded' => true]);
    $replica = $execution->s3Replicas()->create(['s3_storage_id' => $secondary->id, 's3_uploaded' => true]);
    $volume = $app->persistentStorages()->create(['name' => 'data', 'mount_path' => '/data']);
    $volumeBackup = ScheduledVolumeBackup::create([
        'team_id' => $this->sourceTeam->id, 'frequency' => '0 * * * *', 's3_storage_id' => $secondary->id,
        'backupable_type' => $volume->getMorphClass(), 'backupable_id' => $volume->id,
    ]);
    $volumeExecution = $volumeBackup->executions()->create(['status' => 'success', 'filename' => 'files.tar.gz', 's3_storage_id' => $secondary->id]);

    Livewire::test(MoveToTeam::class, ['project' => $this->sourceProject])
        ->set('teamId', $this->targetTeam->id)->call('move')->assertDispatched('success');

    $secondaryCopy = S3Storage::where('team_id', $this->targetTeam->id)->where('bucket', 'backups-secondary')->sole();
    expect($backup->fresh()->team_id)->toBe($this->targetTeam->id)
        ->and($backup->fresh()->s3_storage_id)->toBe($targetStorage->id)
        ->and($backup->s3Storages()->pluck('s3_storages.id')->sort()->values()->all())->toBe([$targetStorage->id, $secondaryCopy->id])
        ->and($volumeBackup->fresh()->s3_storage_id)->toBe($secondaryCopy->id)
        ->and($volumeBackup->fresh()->team_id)->toBe($this->targetTeam->id)
        ->and($replica->fresh()->s3_storage_id)->toBe($secondaryCopy->id)
        ->and($volumeExecution->fresh()->s3_storage_id)->toBe($secondaryCopy->id)
        ->and($certificate->fresh()->server_id)->toBe($db->fresh()->destination->server_id)
        ->and($certificate->fresh()->ssl_certificate)->toBe('certificate data')
        ->and($ca->fresh()->server_id)->toBe($this->server->id)
        ->and($secondaryCopy->key)->toBe($secondary->key)
        ->and($secondaryCopy->uuid)->not->toBe($secondary->uuid)
        ->and($task->fresh()->team_id)->toBe($this->targetTeam->id);
});

test('an SFTP destination and its key are copied when its database backup moves', function () {
    $key = PrivateKey::factory()->create(['team_id' => $this->sourceTeam->id]);
    $storage = S3Storage::create([
        'team_id' => $this->sourceTeam->id,
        'type' => 'sftp',
        'name' => 'SFTP backup',
        'key' => 'backup-user',
        'bucket' => '/backups',
        'endpoint' => 'sftp://example.test/backups',
        'private_key_id' => $key->id,
    ]);
    $db = StandalonePostgresql::create($this->resourceAttributes + ['name' => 'Database', 'postgres_password' => 'test password']);
    $backup = $db->scheduledBackups()->create(['team_id' => $this->sourceTeam->id, 'frequency' => '0 * * * *', 's3_storage_id' => $storage->id]);

    moveSingleResourceToTeam($this, $db)->assertDispatched('success');

    $copy = S3Storage::findOrFail($backup->fresh()->s3_storage_id);
    expect($copy->team_id)->toBe($this->targetTeam->id)
        ->and($copy->sftpPrivateKey()->fingerprint)->toBe($key->fingerprint)
        ->and($storage->fresh()->sftpPrivateKey()->id)->toBe($key->id);
});

test('a resource move copies referenced shared variables and keeps the target team value on conflict', function () {
    $app = Application::factory()->create($this->resourceAttributes);
    createTeamMoveSharedVariable($this->sourceTeam, 'team', $this->sourceTeam->id, 'COPIED', 'copy me');
    createTeamMoveSharedVariable($this->sourceTeam, 'team', $this->sourceTeam->id, 'CONFLICT', 'source value');
    $target = createTeamMoveSharedVariable($this->targetTeam, 'team', $this->targetTeam->id, 'CONFLICT', 'target value');
    createTeamMoveSharedVariable($this->sourceTeam, 'project', $this->sourceProject->id, 'P', 'project value');
    createTeamMoveSharedVariable($this->sourceTeam, 'environment', $this->sourceEnvironment->id, 'E', 'environment value');
    $serverVariable = createTeamMoveSharedVariable($this->sourceTeam, 'server', $this->server->id, 'S', 'server value');
    $serverVariable->update(['is_shown_once' => true]);
    $app->environment_variables()->create([
        'key' => 'REFERENCE', 'value' => '{{ team.COPIED }} {{team.CONFLICT}} {{project.P}} {{environment.E}} {{server.S}}',
    ]);

    moveSingleResourceToTeam($this, $app)->assertDispatched('success')
        ->assertSee("The target team's value for team.CONFLICT differs and was kept.");

    $app->refresh();
    expect($app->environment_variables()->where('key', 'REFERENCE')->sole()->real_value)
        ->toBe('copy me target value project value environment value server value')
        ->and($target->fresh()->value)->toBe('target value');
    $copiedServerVariable = SharedEnvironmentVariable::where('server_id', $app->destination->server_id)->where('key', 'S')->sole();
    expect((bool) $copiedServerVariable->is_shown_once)->toBeTrue();
});

test('moving an environment adopts its service and image scan state and copies referenced project variables', function () {
    $environment = Environment::create(['name' => 'staging', 'project_id' => $this->sourceProject->id]);
    $service = Service::factory()->create(['environment_id' => $environment->id, 'server_id' => $this->server->id] + $this->resourceAttributes);
    $ignore = ImageScanIgnore::create(['team_id' => $this->sourceTeam->id, 'resource_type' => $service->getMorphClass(), 'resource_id' => $service->id, 'reason' => 'Accepted risk']);
    $state = ImageScanNotificationState::create(['team_id' => $this->sourceTeam->id, 'resource_type' => $service->getMorphClass(), 'resource_id' => $service->id]);
    createTeamMoveSharedVariable($this->sourceTeam, 'project', $this->sourceProject->id, 'P', 'project value');
    $variable = createTeamMoveSharedVariable($this->sourceTeam, 'environment', $environment->id, 'E', 'environment value');
    $service->environment_variables()->create(['key' => 'REFERENCE', 'value' => '{{project.P}}']);

    Livewire::test(MoveToTeam::class, ['environment' => $environment])
        ->set('teamId', $this->targetTeam->id)->set('targetProjectId', $this->targetProject->id)
        ->call('move')->assertDispatched('success');

    $service->refresh();
    expect($environment->fresh()->project_id)->toBe($this->targetProject->id)
        ->and($service->environment_id)->toBe($environment->id)
        ->and($service->server_id)->toBe($service->destination->server_id)
        ->and($service->server->team_id)->toBe($this->targetTeam->id)
        ->and($service->environment_variables()->where('key', 'REFERENCE')->sole()->real_value)->toBe('project value')
        ->and($variable->fresh()->team_id)->toBe($this->targetTeam->id)
        ->and($ignore->fresh()->team_id)->toBe($this->targetTeam->id)
        ->and($state->fresh()->team_id)->toBe($this->targetTeam->id);
});

test('a name collision leaves the environment and its resource where they were', function () {
    $app = Application::factory()->create($this->resourceAttributes);

    Livewire::test(MoveToTeam::class, ['environment' => $this->sourceEnvironment])
        ->set('teamId', $this->targetTeam->id)->set('targetProjectId', $this->targetProject->id)
        ->call('move')->assertDispatched('error', 'The target project already has an environment named production.');

    expect($this->sourceEnvironment->fresh()->project_id)->toBe($this->sourceProject->id)
        ->and($app->fresh()->destination_id)->toBe($this->destination->id)
        ->and($this->server->sharedCopies()->count())->toBe(0);
});

test('a source-team owner who is not an instance admin cannot mount or submit the move', function () {
    $owner = User::factory()->create();
    $this->sourceTeam->members()->attach($owner->id, ['role' => 'owner']);
    $component = Livewire::test(MoveToTeam::class, ['project' => $this->sourceProject])->set('teamId', $this->targetTeam->id);

    $this->actingAs($owner);
    Livewire::test(MoveToTeam::class, ['project' => $this->sourceProject])->assertForbidden();
    $component->call('move')->assertForbidden();

    expect($this->sourceProject->fresh()->team_id)->toBe($this->sourceTeam->id);
});

test('tampered move destination is refused without changing resource ownership', function (string $tamperedId) {
    $app = Application::factory()->create($this->resourceAttributes);
    $otherTeam = Team::factory()->create();
    $otherProject = Project::factory()->create(['team_id' => $otherTeam->id]);
    $otherEnvironment = $otherProject->environments()->firstOrFail();

    Livewire::test(MoveToTeam::class, ['resource' => $app])
        ->set('teamId', $this->targetTeam->id)
        ->set('targetProjectId', $tamperedId === 'targetProjectId' ? $otherProject->id : $this->targetProject->id)
        ->set('targetEnvironmentId', $otherEnvironment->id)
        ->call('move')->assertHasErrors([$tamperedId => 'exists']);

    expect($app->fresh()->environment_id)->toBe($this->sourceEnvironment->id)
        ->and($app->fresh()->destination_id)->toBe($this->destination->id)
        ->and($this->server->sharedCopies()->count())->toBe(0);
})->with(['targetProjectId', 'targetEnvironmentId']);

test('a project cannot be moved into the team that already owns it', function () {
    Livewire::test(MoveToTeam::class, ['project' => $this->sourceProject])
        ->set('teamId', $this->sourceTeam->id)->call('move')->assertHasErrors(['teamId' => 'not_in']);

    expect(AuditEvent::where('event', 'ui.project.moved_to_team')->exists())->toBeFalse();
});

test('a failed server share rolls back the project and any destinations already shared during the move', function () {
    $app = Application::factory()->create($this->resourceAttributes);
    $swarmServer = Server::factory()->create(['team_id' => $this->sourceTeam->id]);
    $swarmServer->settings()->update(['is_swarm_manager' => true]);
    Server::flushIdentityMap();
    $destination = $swarmServer->swarmDockers()->create(['name' => 'Swarm', 'network' => 'swarm']);
    Application::factory()->create(['destination_id' => $destination->id, 'destination_type' => $destination->getMorphClass()] + $this->resourceAttributes);

    Livewire::test(MoveToTeam::class, ['project' => $this->sourceProject])
        ->set('teamId', $this->targetTeam->id)->call('move')
        ->assertDispatched('error', 'A Swarm server cannot be shared.');

    expect($this->sourceProject->fresh()->team_id)->toBe($this->sourceTeam->id)
        ->and($app->fresh()->destination_id)->toBe($this->destination->id)
        ->and($this->server->sharedCopies()->count())->toBe(0)
        ->and(AuditEvent::where('event', 'ui.project.moved_to_team')->exists())->toBeFalse();
});

test('a move warns about managed DNS and secret credentials that stay in the source team', function () {
    $app = Application::factory()->create($this->resourceAttributes + ['name' => 'Configured app']);
    $dnsToken = IntegrationToken::create(['team_id' => $this->sourceTeam->id, 'name' => 'DNS', 'provider' => 'cloudflare', 'token' => 'dns-token', 'capabilities' => ['dns']]);
    $zone = DnsProviderZone::create(['integration_token_id' => $dnsToken->id, 'name' => 'example.test', 'provider_zone_id' => 'zone']);
    $record = ManagedDnsRecord::create([
        'team_id' => $this->sourceTeam->id, 'integration_token_id' => $dnsToken->id, 'dns_provider_zone_id' => $zone->id,
        'provider_record_id' => 'record', 'type' => 'A', 'name' => 'app.example.test', 'content' => '192.0.2.1',
    ]);
    $reference = $record->addReference($app);
    $secretToken = IntegrationToken::create(['team_id' => $this->sourceTeam->id, 'name' => 'Secrets', 'provider' => 'vault', 'token' => 'vault-token', 'capabilities' => ['secrets']]);
    $link = $app->secretManagerLink()->create(['integration_token_id' => $secretToken->id]);

    moveSingleResourceToTeam($this, $app)->assertDispatched('success')
        ->assertSee("Managed DNS for Configured app stays with the old team's DNS integration. Set up DNS management in the target team.")
        ->assertSee('The secret manager credentials for Configured app stay in the old team. Secrets cannot be fetched until you configure a secret manager connection in the target team.');

    expect($reference->fresh()->resource_id)->toBe($app->id)
        ->and($record->fresh()->team_id)->toBe($this->sourceTeam->id)
        ->and($link->fresh()->integration_token_id)->toBe($secretToken->id)
        ->and(IntegrationToken::where('team_id', $this->targetTeam->id)->exists())->toBeFalse();
});

test('an instance admin with restricted grants in the source team can choose a project outside those grants', function () {
    $app = Application::factory()->create($this->resourceAttributes);
    $this->admin->teams()->updateExistingPivot($this->sourceTeam->id, [
        'role' => 'member',
        'access' => json_encode([['scope' => 'project', 'uuid' => $this->sourceProject->uuid, 'levels' => ['view']]]),
    ]);
    $this->actingAs($this->admin->fresh());
    app(AccessResolver::class)->flush();
    expect(Project::find($this->targetProject->id))->toBeNull();

    Livewire::test(MoveToTeam::class, ['resource' => $app])
        ->set('teamId', $this->targetTeam->id)->assertSee($this->targetProject->name)
        ->set('targetProjectId', $this->targetProject->id)
        ->set('targetEnvironmentId', $this->targetEnvironment->id)
        ->call('move')->assertDispatched('success');

    expect($app->fresh()->environment_id)->toBe($this->targetEnvironment->id);
});

test('a move shares the server with full access, and adds only Deploy to a share that the team has already', function () {
    $app = Application::factory()->create($this->resourceAttributes);
    $otherServer = Server::factory()->create(['team_id' => $this->sourceTeam->id]);
    $otherDestination = $otherServer->standaloneDockers()->firstOrFail();
    $otherApp = Application::factory()->create([...$this->resourceAttributes, 'destination_id' => $otherDestination->id]);
    $restricted = ShareServer::run($otherServer, $this->targetTeam, [ServerSharePermission::Metrics]);

    Livewire::test(MoveToTeam::class, ['project' => $this->sourceProject])
        ->set('teamId', $this->targetTeam->id)
        ->call('move')->assertDispatched('success');

    expect($app->fresh()->destination->server->share_permissions)->toBe(ServerSharePermission::values())
        ->and($otherApp->fresh()->destination->server->is($restricted))->toBeTrue()
        ->and($restricted->fresh()->share_permissions)->toBe(['metrics', 'deploy']);
});
