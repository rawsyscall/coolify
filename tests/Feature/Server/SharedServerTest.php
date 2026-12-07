<?php

use App\Actions\Proxy\CheckProxy;
use App\Actions\Proxy\StartProxy;
use App\Actions\Proxy\StopProxy;
use App\Actions\Server\DeleteServer;
use App\Actions\Server\ShareServer;
use App\Actions\Server\StartSentinel;
use App\Jobs\ServerConnectionCheckJob;
use App\Livewire\Server\Advanced;
use App\Livewire\Server\Delete;
use App\Livewire\Server\Sharing;
use App\Livewire\Server\Show;
use App\Models\Application;
use App\Models\Environment;
use App\Models\InstanceSettings;
use App\Models\PrivateKey;
use App\Models\Project;
use App\Models\Server;
use App\Models\SslCertificate;
use App\Models\Team;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Process\PendingProcess;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;

uses(RefreshDatabase::class);

const SHARED_PINNED_HOST_KEY = 'ssh-ed25519 AAAAC3NzaC1lZDI1NTE5AAAAIKgKlP9E2JBLjQ8DDxZUaI5vOJlvo8Uv06UAyqDbyC2I';
const SHARED_CHANGED_HOST_KEY = 'ssh-ed25519 AAAAC3NzaC1lZDI1NTE5AAAAIHjaL3Lqt0tZl4iVZw8x1v2b9fM8r6Yq0nH0bUq3dQ0h';

beforeEach(function () {
    Process::fake();
    Server::flushIdentityMap();
    InstanceSettings::forceCreate(['id' => 0, 'is_api_enabled' => true]);

    $this->rootTeam = Team::factory()->create(['id' => 0]);
    $this->rootAdmin = User::factory()->create();
    $this->rootTeam->members()->attach($this->rootAdmin->id, ['role' => 'owner']);
    $this->source = Server::factory()->create([
        'name' => 'root-server',
        'ip' => '203.0.113.10',
        'port' => 2222,
        'user' => 'deploy',
        'team_id' => 0,
        'private_key_id' => PrivateKey::factory()->create(['team_id' => 0])->id,
        'proxy' => ['type' => 'TRAEFIK', 'status' => 'running'],
    ]);
    $this->source->settings->update([
        'is_reachable' => true,
        'is_usable' => true,
        'wildcard_domain' => 'https://root.example.com',
    ]);

    $this->team = Team::factory()->create();
    $this->teamAdmin = User::factory()->create();
    $this->team->members()->attach($this->teamAdmin->id, ['role' => 'admin']);
});

function actingInTeam(User $user, Team $team): void
{
    test()->actingAs($user);
    session(['currentTeam' => $team]);
}

function ranOnHost(string $needle): Closure
{
    return fn (PendingProcess $process): bool => str_contains(remoteProcessScript($process), $needle);
}

it('gives a team its own record of the host when an instance admin shares a server', function () {
    actingInTeam($this->rootAdmin, $this->rootTeam);

    Livewire::test(Sharing::class, ['server' => $this->source])
        ->set('teamId', $this->team->id)
        ->call('share')
        ->assertDispatched('success');

    $copy = Server::where('team_id', $this->team->id)->sole();
    expect($copy->only(['ip', 'port', 'user', 'private_key_id', 'shared_from_server_id']))->toBe([
        'ip' => '203.0.113.10',
        'port' => 2222,
        'user' => 'deploy',
        'private_key_id' => $this->source->private_key_id,
        'shared_from_server_id' => $this->source->id,
    ])
        ->and($copy->proxyType())->toBe('TRAEFIK')
        ->and($copy->uuid)->not->toBe($this->source->uuid)
        ->and($copy->standaloneDockers()->pluck('network')->all())->toBe(['coolify'])
        ->and($copy->isFunctional())->toBeTrue()
        ->and($copy->settings->wildcard_domain)->toBe('https://root.example.com')
        ->and($this->source->fresh()->team_id)->toBe(0);
});

it('forbids sharing a server to a user who is not an instance admin', function () {
    $ownServer = Server::factory()->create([
        'team_id' => $this->team->id,
        'private_key_id' => PrivateKey::factory()->create(['team_id' => $this->team->id])->id,
    ]);
    actingInTeam($this->teamAdmin, $this->team);
    $this->withoutVite();

    Livewire::test(Sharing::class, ['server' => $ownServer])->assertForbidden();

    expect(Server::where('shared_from_server_id', $ownServer->id)->exists())->toBeFalse();
});

it('keeps one record for each team, also when a shared copy is shared again', function () {
    $otherTeam = Team::factory()->create();

    $copy = ShareServer::run($this->source, $this->team);
    $again = ShareServer::run($this->source, $this->team);
    $fromCopy = ShareServer::run($copy, $otherTeam);

    expect($again->id)->toBe($copy->id)
        ->and(Server::where('team_id', $this->team->id)->count())->toBe(1)
        ->and($fromCopy->shared_from_server_id)->toBe($this->source->id)
        ->and(ShareServer::run($copy, $this->rootTeam)->id)->toBe($this->source->id);
});

it('keeps the connection and the proxy of a shared copy the same as on the source server', function () {
    $copy = ShareServer::run($this->source, $this->team);
    $copy->settings->update(['wildcard_domain' => 'https://team.example.com']);

    $this->source->proxy->set('type', 'CADDY');
    $this->source->update(['ip' => '203.0.113.99', 'port' => 22, 'user' => 'root']);
    $this->source->settings->update(['public_ipv4' => '198.51.100.7', 'wildcard_domain' => 'https://new-root.example.com']);

    $copy->refresh();
    expect($copy->only(['ip', 'port', 'user']))->toBe(['ip' => '203.0.113.99', 'port' => 22, 'user' => 'root'])
        ->and($copy->proxyType())->toBe('CADDY')
        ->and($copy->settings->public_ipv4)->toBe('198.51.100.7')
        ->and($copy->settings->wildcard_domain)->toBe('https://team.example.com');
});

it('lets a team admin change the name and wildcard domain of a shared copy, but not its connection', function () {
    $copy = ShareServer::run($this->source, $this->team);
    actingInTeam($this->teamAdmin, $this->team);

    Livewire::test(Show::class, ['server_uuid' => $copy->uuid])
        ->set('name', 'team-server')
        ->set('wildcardDomain', 'https://team.example.com')
        ->set('ip', '198.51.100.1')
        ->set('port', 22)
        ->call('submit')
        ->assertDispatched('success');

    $copy->refresh();
    expect($copy->name)->toBe('team-server')
        ->and($copy->settings->wildcard_domain)->toBe('https://team.example.com')
        ->and($copy->only(['ip', 'port']))->toBe(['ip' => '203.0.113.10', 'port' => 2222])
        ->and($this->source->fresh()->name)->toBe('root-server')
        ->and($this->source->settings->fresh()->wildcard_domain)->toBe('https://root.example.com');
});

it('lets a team admin set the build limits of a shared copy', function () {
    $copy = ShareServer::run($this->source, $this->team);
    $sourceLimit = $this->source->settings->concurrent_builds;
    actingInTeam($this->teamAdmin, $this->team);

    Livewire::test(Advanced::class, ['server_uuid' => $copy->uuid])
        ->set('concurrentBuilds', $sourceLimit + 3)
        ->call('submit')
        ->assertDispatched('success');

    expect($copy->settings->fresh()->concurrent_builds)->toBe($sourceLimit + 3)
        ->and($this->source->settings->fresh()->concurrent_builds)->toBe($sourceLimit);
});

it('refuses a host-level update of a shared copy through the API', function () {
    $copy = ShareServer::run($this->source, $this->team);
    session(['currentTeam' => $this->team]);
    $token = $this->teamAdmin->createToken('write-token', ['write']);
    Auth::forgetGuards();

    $this->withToken($token->plainTextToken)
        ->patchJson('/api/v1/servers/'.$copy->uuid, ['user' => 'attacker'])
        ->assertForbidden();

    expect($copy->fresh()->user)->toBe('deploy')
        ->and($this->source->fresh()->user)->toBe('deploy');
});

it('connects to the host of a shared copy with the SSH key of the source server', function () {
    $copy = ShareServer::run($this->source, $this->team);
    $keyLocation = $this->source->privateKey->getKeyLocation();

    instant_remote_process(['echo shared'], $copy);

    Process::assertRan(fn (PendingProcess $process): bool => str_contains(remoteProcessScript($process), $keyLocation)
        && str_contains(remoteProcessScript($process), "'deploy'@'203.0.113.10'"));
});

/**
 * The source server pins a host key and enforces the check after the copy exists, so a copy that kept the
 * trust settings of the day it was made would not have them.
 */
function sharedCopyOfServerWithEnforcedHostKey(): Server
{
    config(['constants.ssh.mux_enabled' => false, 'constants.ssh.host_key_checking' => 'warn']);
    Cache::flush();
    $copy = ShareServer::run(test()->source, test()->team);
    test()->source->settings->forceFill([
        'ssh_host_key' => SHARED_PINNED_HOST_KEY,
        'ssh_host_key_source' => 'manual',
        'ssh_host_key_trusted_at' => now(),
        'is_ssh_host_key_check_enforced' => true,
    ])->save();

    return $copy->fresh();
}

it('checks the host key of a shared copy with the pinned key and the mode of the source server', function () {
    $copy = sharedCopyOfServerWithEnforcedHostKey();

    instant_remote_process(['echo shared'], $copy);

    Process::assertRan(fn (PendingProcess $process): bool => str_contains(remoteProcessScript($process), "HostKeyAlias='coolify-{$this->source->uuid}'")
        && str_contains(remoteProcessScript($process), 'StrictHostKeyChecking=yes'));
    Process::assertDidntRun(ranOnHost('StrictHostKeyChecking=no'));
});

it('refuses a changed host key on a shared copy when the source server enforces the check', function () {
    Queue::fake();
    $copy = sharedCopyOfServerWithEnforcedHostKey();
    $uuid = $this->source->uuid;
    Process::fake(['*' => Process::result(
        errorOutput: "@    WARNING: REMOTE HOST IDENTIFICATION HAS CHANGED!     @\n"
            ."  ssh-keygen -f '/var/www/html/storage/app/ssh/known_hosts/known_hosts_{$uuid}_0' -R 'coolify-{$uuid}'\n"
            ."Host key for coolify-{$uuid} has changed and you have requested strict checking.\nHost key verification failed.\n",
        exitCode: 255,
    )]);

    expect(fn () => instant_remote_process(['ls'], $copy))->toThrow(RuntimeException::class);

    Queue::assertPushed(ServerConnectionCheckJob::class, fn (ServerConnectionCheckJob $job) => $job->server->is($this->source));
});

it('saves a changed host key of a shared copy as pending on the source server', function () {
    Notification::fake();
    $copy = sharedCopyOfServerWithEnforcedHostKey();
    // The host key scan: ssh writes the key that the host sends to the known_hosts file of the scan.
    Process::fake(function (PendingProcess $process) {
        if (preg_match("/UserKnownHostsFile='([^']+)'/", $process->command, $matches)) {
            file_put_contents($matches[1], 'coolify-alias '.SHARED_CHANGED_HOST_KEY."\n");
        }

        return Process::result(errorOutput: 'Permission denied (publickey).', exitCode: 255);
    });

    expect($copy->recordHostKeyMismatch())->toBeTrue()
        ->and($this->source->settings->fresh()->ssh_host_key_pending)->toBe(SHARED_CHANGED_HOST_KEY)
        ->and($copy->settings->fresh()->ssh_host_key_pending)->toBeNull();
});

it('does not start or stop the proxy and Sentinel of the host through a shared copy', function () {
    $copy = ShareServer::run($this->source, $this->team);

    StartProxy::run($copy, async: false);
    StopProxy::run($copy);
    StartSentinel::run($copy);

    expect(CheckProxy::run($copy))->toBeFalse()
        ->and($copy->isSentinelEnabled())->toBeFalse()
        ->and($copy->fresh()->proxy->get('status'))->toBe('running');
    Process::assertDidntRun(ranOnHost('proxy'));
    Process::assertDidntRun(ranOnHost('sentinel'));
});

it('leaves Sentinel on the host running when a shared copy is deleted', function () {
    $copy = ShareServer::run($this->source, $this->team);
    $copy->settings->update(['is_sentinel_enabled' => true]);

    $copy->delete();
    DeleteServer::run($copy->id);

    expect(Server::withTrashed()->find($copy->id))->toBeNull()
        ->and($this->source->fresh())->not->toBeNull();
    Process::assertDidntRun(ranOnHost('coolify-sentinel'));
});

it('refuses to delete a server while it is shared with a team', function () {
    ShareServer::run($this->source, $this->team);
    actingInTeam($this->rootAdmin, $this->rootTeam);

    Livewire::test(Delete::class, ['server_uuid' => $this->source->uuid])
        ->call('delete', 'password')
        ->assertDispatched('error', 'This server is shared with other teams. Stop sharing it first.');

    expect($this->source->fresh())->not->toBeNull()
        ->and($this->source->fresh()->trashed())->toBeFalse();
});

it('removes the record of a team when an instance admin stops sharing', function () {
    $copy = ShareServer::run($this->source, $this->team);
    actingInTeam($this->rootAdmin, $this->rootTeam);

    Livewire::test(Sharing::class, ['server' => $this->source])
        ->call('unshare', $copy->id)
        ->assertDispatched('success');

    expect(Server::withTrashed()->find($copy->id))->toBeNull()
        ->and($this->source->fresh())->not->toBeNull();
});

it('keeps sharing a server while the team has resources on it', function () {
    $copy = ShareServer::run($this->source, $this->team);
    $destination = $copy->standaloneDockers()->sole();
    $environment = Environment::factory()->create([
        'project_id' => Project::factory()->create(['team_id' => $this->team->id])->id,
    ]);
    Application::factory()->create([
        'environment_id' => $environment->id,
        'destination_id' => $destination->id,
        'destination_type' => $destination->getMorphClass(),
    ]);
    actingInTeam($this->rootAdmin, $this->rootTeam);

    Livewire::test(Sharing::class, ['server' => $this->source])
        ->call('unshare', $copy->id)
        ->assertDispatched('error');

    expect($copy->fresh())->not->toBeNull()
        ->and($copy->fresh()->trashed())->toBeFalse();
});

it('uses the CA certificate of the source server for a shared copy', function () {
    $ca = SslCertificate::create([
        'server_id' => $this->source->id,
        'is_ca_certificate' => true,
        'ssl_certificate' => 'ca-certificate',
        'ssl_private_key' => 'ca-key',
        'common_name' => 'Coolify CA Certificate',
        'valid_until' => now()->addYear(),
    ]);
    $copy = ShareServer::run($this->source, $this->team);

    expect($copy->ensureCaCertificate()->id)->toBe($ca->id)
        ->and(SslCertificate::where('server_id', $copy->id)->exists())->toBeFalse();
});
