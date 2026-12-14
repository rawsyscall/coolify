<?php

use App\Actions\Server\ShareServer;
use App\Actions\Server\TransferServerOwnership;
use App\Enums\ServerSharePermission;
use App\Livewire\Server\Sharing;
use App\Models\Application;
use App\Models\AuditEvent;
use App\Models\Environment;
use App\Models\InstanceSettings;
use App\Models\PrivateKey;
use App\Models\Project;
use App\Models\Server;
use App\Models\Service;
use App\Models\SharedEnvironmentVariable;
use App\Models\StandaloneDocker;
use App\Models\Team;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Process;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use phpseclib3\Crypt\EC;

uses(RefreshDatabase::class);

beforeEach(function () {
    Process::fake();
    Cache::flush();
    Server::flushIdentityMap();
    $this->withoutVite();
    config(['constants.ssh.mux_enabled' => false, 'constants.ssh.host_key_checking' => 'off']);
    InstanceSettings::forceCreate(['id' => 0]);

    // An instance admin who also owns the personal team that has the server now.
    $this->rootTeam = Team::factory()->create(['id' => 0, 'name' => 'Root Team', 'show_boarding' => false]);
    $this->oldTeam = Team::factory()->create(['name' => 'Personal Team', 'show_boarding' => false]);
    $this->admin = User::factory()->create();
    $this->rootTeam->members()->attach($this->admin->id, ['role' => 'admin']);
    $this->oldTeam->members()->attach($this->admin->id, ['role' => 'owner']);
    $this->oldTeamAdmin = User::factory()->create();
    $this->oldTeam->members()->attach($this->oldTeamAdmin->id, ['role' => 'admin']);
    $this->rootTeamAdmin = User::factory()->create();
    $this->rootTeam->members()->attach($this->rootTeamAdmin->id, ['role' => 'admin']);

    $this->key = PrivateKey::factory()->create([
        'team_id' => $this->oldTeam->id,
        'private_key' => EC::createKey('Ed25519')->toString('OpenSSH'),
    ]);
    $this->server = Server::factory()->create([
        'name' => 'personal-node',
        'ip' => '203.0.113.20',
        'team_id' => $this->oldTeam->id,
        'private_key_id' => $this->key->id,
        'proxy' => ['type' => 'TRAEFIK', 'status' => 'running'],
    ]);
    $this->server->settings->forceFill(['wildcard_domain' => 'https://personal.example.com', 'docker_cleanup_threshold' => 42])->saveQuietly();
    $this->destination = $this->server->standaloneDockers()->firstOrFail();
    $this->application = Application::factory()->create([
        'environment_id' => Environment::factory()->create(['project_id' => Project::factory()->create(['team_id' => $this->oldTeam->id])->id])->id,
        'destination_id' => $this->destination->id,
        'destination_type' => $this->destination->getMorphClass(),
    ]);

    $this->actingAs($this->admin);
    session(['currentTeam' => $this->oldTeam]);
});

function makeOwner(Team $team): Testable
{
    return Livewire::test(Sharing::class, ['server' => test()->server])
        ->set('teamId', $team->id)
        ->call('transferOwnership');
}

it('makes another team the owner of the host, and leaves the old owner a shared server with its resources', function () {
    $variable = SharedEnvironmentVariable::create(['key' => 'REGION', 'value' => 'eu', 'type' => 'server', 'server_id' => $this->server->id, 'team_id' => $this->oldTeam->id]);
    $service = Service::factory()->create([
        'environment_id' => $this->application->environment_id,
        'server_id' => $this->server->id,
        'destination_id' => $this->destination->id,
        'destination_type' => $this->destination->getMorphClass(),
    ]);

    $recordOfOldTeam = fn () => Server::where('team_id', $this->oldTeam->id)->sole();
    makeOwner($this->rootTeam)->assertRedirect(route('server.show', ['server_uuid' => $recordOfOldTeam()->uuid]));

    $owner = $this->server->fresh();
    $shared = $recordOfOldTeam();
    expect($owner->team_id)->toBe(0)
        ->and($owner->isShared())->toBeFalse()
        ->and($owner->ip)->toBe('203.0.113.20')
        // Host settings stay with the host, team settings stay with the team.
        ->and($owner->settings->docker_cleanup_threshold)->toBe(42)
        ->and($shared->settings->wildcard_domain)->toBe('https://personal.example.com')
        ->and($shared->shared_from_server_id)->toBe($owner->id)
        ->and($shared->share_permissions)->toBe(ServerSharePermission::values())
        ->and($shared->name)->toBe('personal-node')
        // The resources of the old owner did not move: same destination, same network, now on its shared record.
        ->and($this->application->fresh()->destination_id)->toBe($this->destination->id)
        ->and($this->destination->fresh()->server_id)->toBe($shared->id)
        ->and($this->destination->fresh()->network)->toBe($this->destination->network)
        ->and($service->fresh()->server_id)->toBe($shared->id)
        ->and($variable->fresh()->server_id)->toBe($shared->id)
        ->and($owner->standaloneDockers()->count())->toBe(1)
        // The SSH key goes to the new owner, because nothing else of the old team uses it.
        ->and($owner->private_key_id)->toBe($this->key->id)
        ->and($this->key->fresh()->team_id)->toBe(0);

    $audit = AuditEvent::where('event', 'ui.server.ownership_transferred')->sole();
    expect($audit->metadata['old_owner_team_id'])->toBe($this->oldTeam->id);

    // The connection of the host is now managed by the admins of the new owner team only.
    expect(Gate::forUser($this->rootTeamAdmin)->allows('update', $owner))->toBeTrue()
        ->and(Gate::forUser($this->oldTeamAdmin)->allows('update', $owner))->toBeFalse()
        ->and(Gate::forUser($this->oldTeamAdmin)->allows('update', $shared))->toBeFalse()
        ->and(Gate::forUser($this->oldTeamAdmin)->allows('placeResource', $shared))->toBeTrue();
});

it('swaps the records when the new owner team has the server as a shared server already', function () {
    $copy = ShareServer::run($this->server, $this->rootTeam, [ServerSharePermission::Deploy]);
    $copy->forceFill(['name' => 'root-view'])->save();
    $copy->settings->forceFill(['wildcard_domain' => 'https://root.example.com'])->saveQuietly();
    $rootDestination = $copy->standaloneDockers()->firstOrFail();
    $extraNetwork = StandaloneDocker::forceCreate(['uuid' => 'root-extra-network', 'name' => 'extra', 'network' => 'extra', 'server_id' => $copy->id]);
    $rootApplication = Application::factory()->create([
        'environment_id' => Environment::factory()->create(['project_id' => Project::factory()->create(['team_id' => 0])->id])->id,
        'destination_id' => $rootDestination->id,
        'destination_type' => $rootDestination->getMorphClass(),
    ]);
    // Both records have the default network, which is unique for each server.
    expect($rootDestination->network)->toBe($this->destination->network);

    makeOwner($this->rootTeam)->assertHasNoErrors();

    $owner = $this->server->fresh();
    $shared = $copy->fresh();
    expect(Server::count())->toBe(2)
        ->and($owner->team_id)->toBe(0)
        ->and($owner->name)->toBe('root-view')
        ->and($owner->settings->wildcard_domain)->toBe('https://root.example.com')
        ->and($rootApplication->fresh()->destination->server_id)->toBe($owner->id)
        ->and($extraNetwork->fresh()->server_id)->toBe($owner->id)
        ->and($shared->team_id)->toBe($this->oldTeam->id)
        ->and($shared->name)->toBe('personal-node')
        ->and($shared->share_permissions)->toBe(ServerSharePermission::values())
        ->and($this->application->fresh()->destination->server_id)->toBe($shared->id)
        ->and($this->destination->fresh()->network)->toBe($rootDestination->fresh()->network);
});

it('copies the SSH key when the old owner team still uses it, and gives the new key to every team that has the server', function () {
    $other = Server::factory()->create(['team_id' => $this->oldTeam->id, 'private_key_id' => $this->key->id]);
    $thirdTeamRecord = ShareServer::run($this->server, Team::factory()->create(), [ServerSharePermission::Deploy, ServerSharePermission::Terminal]);
    expect($thirdTeamRecord->private_key_id)->toBe($this->key->id);

    makeOwner($this->rootTeam)->assertHasNoErrors();

    $newKey = $this->server->fresh()->privateKey;
    expect($newKey->id)->not->toBe($this->key->id)
        ->and($newKey->team_id)->toBe(0)
        ->and($newKey->fingerprint)->toBe($this->key->fingerprint)
        ->and($this->key->fresh()->team_id)->toBe($this->oldTeam->id)
        ->and($other->fresh()->private_key_id)->toBe($this->key->id)
        // Every shared record follows the key of the host: the one of the old owner, and the one of a team
        // that had the server before. That team keeps its own access.
        ->and(Server::where('team_id', $this->oldTeam->id)->whereNotNull('shared_from_server_id')->sole()->private_key_id)->toBe($newKey->id)
        ->and($thirdTeamRecord->fresh()->private_key_id)->toBe($newKey->id)
        ->and($thirdTeamRecord->fresh()->shared_from_server_id)->toBe($this->server->id)
        ->and($thirdTeamRecord->fresh()->share_permissions)->toBe(['deploy', 'terminal']);
});

it('refuses to change the owner', function (Closure $arrange, string $expected) {
    $teamId = $arrange($this);

    $page = Livewire::test(Sharing::class, ['server' => $this->server])->set('teamId', $teamId)->call('transferOwnership');

    $expected === 'validation' ? $page->assertHasErrors('teamId') : $page->assertDispatched('error');
    expect($this->server->fresh()->team_id)->toBe($this->oldTeam->id)
        ->and($this->key->fresh()->team_id)->toBe($this->oldTeam->id)
        ->and($this->destination->fresh()->server_id)->toBe($this->server->id);
})->with([
    'to the team that owns the server' => [fn ($test) => $test->oldTeam->id, 'validation'],
    'to a team that does not exist' => [fn ($test) => 999999, 'validation'],
    'of the server that runs Coolify' => [function ($test) {
        $test->server->forceFill(['ip' => 'host.docker.internal'])->saveQuietly();

        return 0;
    }, 'error'],
]);

it('lets only an instance admin change the owner', function () {
    $this->actingAs($this->oldTeamAdmin);
    session(['currentTeam' => $this->oldTeam]);

    Livewire::test(Sharing::class, ['server' => $this->server])->assertForbidden();

    expect($this->server->fresh()->team_id)->toBe($this->oldTeam->id);
});

it('does not swap the records again for a request that still sees the old owner', function () {
    $seenBefore = Server::findOrFail($this->server->id);
    TransferServerOwnership::run($this->server, $this->rootTeam);

    expect(fn () => TransferServerOwnership::run($seenBefore, $this->rootTeam))->toThrow(RuntimeException::class, 'This team owns the server already.');

    expect(Server::count())->toBe(2)
        ->and($this->server->fresh()->team_id)->toBe(0)
        ->and(Server::where('team_id', $this->oldTeam->id)->sole()->shared_from_server_id)->toBe($this->server->id)
        ->and($this->destination->fresh()->server->team_id)->toBe($this->oldTeam->id);
});
