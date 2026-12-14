<?php

use App\Actions\Server\ShareServer;
use App\Enums\ServerSharePermission;
use App\Jobs\RestartProxyJob;
use App\Livewire\Server\Charts;
use App\Livewire\Server\DockerCleanup;
use App\Livewire\Server\Navbar;
use App\Livewire\Server\Sharing;
use App\Models\Application;
use App\Models\Environment;
use App\Models\InstanceSettings;
use App\Models\PrivateKey;
use App\Models\Project;
use App\Models\Server;
use App\Models\Team;
use App\Models\User;
use App\Services\TerminalSessionService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Process\PendingProcess;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;

uses(RefreshDatabase::class);

beforeEach(function () {
    Process::fake();
    Cache::flush();
    Server::flushIdentityMap();
    $this->withoutVite();
    config(['constants.ssh.mux_enabled' => false, 'constants.ssh.host_key_checking' => 'off']);
    InstanceSettings::forceCreate(['id' => 0, 'is_api_enabled' => true]);

    $this->rootTeam = Team::factory()->create(['id' => 0, 'show_boarding' => false]);
    $this->rootAdmin = User::factory()->create();
    $this->rootTeam->members()->attach($this->rootAdmin->id, ['role' => 'owner']);
    $this->source = Server::factory()->create([
        'name' => 'root-server',
        'ip' => '203.0.113.10',
        'user' => 'deploy',
        'team_id' => 0,
        'private_key_id' => PrivateKey::factory()->create(['team_id' => 0])->id,
        'proxy' => ['type' => 'TRAEFIK', 'status' => 'running'],
    ]);
    // Saved quietly: a change of the metrics setting restarts Sentinel on the server.
    $this->source->settings->forceFill(['is_reachable' => true, 'is_usable' => true, 'is_metrics_enabled' => true])->saveQuietly();

    $this->team = Team::factory()->create(['show_boarding' => false]);
    $this->teamAdmin = User::factory()->create();
    $this->teamMember = User::factory()->create();
    $this->team->members()->attach($this->teamAdmin->id, ['role' => 'admin']);
    $this->team->members()->attach($this->teamMember->id, ['role' => 'member']);
});

/**
 * Share the server of the root team with the team, with these permissions only.
 */
function sharedCopyWith(ServerSharePermission ...$permissions): Server
{
    return ShareServer::run(test()->source, test()->team, $permissions);
}

function actAs(User $user, Team $team): void
{
    test()->actingAs($user);
    session(['currentTeam' => $team]);
}

it('shares a server with the access that the instance admin chooses, and changes it later', function () {
    actAs($this->rootAdmin, $this->rootTeam);

    Livewire::test(Sharing::class, ['server' => $this->source])
        ->set('teamId', $this->team->id)
        ->set('permissions', ['metrics'])
        ->call('share')
        ->assertDispatched('success');
    $copy = Server::where('team_id', $this->team->id)->sole();
    expect($copy->share_permissions)->toBe(['metrics']);

    // Selecting the team again shows what it has, so a save keeps what the admin does not touch.
    Livewire::test(Sharing::class, ['server' => $this->source])
        ->set('teamId', $this->team->id)
        ->assertSet('permissions', ['metrics'])
        ->set('permissions', ['manage', 'metrics', 'deploy'])
        ->call('share')
        ->assertDispatched('success');

    expect(Server::where('team_id', $this->team->id)->sole()->share_permissions)->toBe(['deploy', 'metrics', 'manage']);
});

it('refuses an unknown permission and sharing with the team that owns the server', function (array $input, string $field) {
    actAs($this->rootAdmin, $this->rootTeam);

    Livewire::test(Sharing::class, ['server' => $this->source])
        ->set('teamId', $input['teamId'] ?? $this->team->id)
        ->set('permissions', $input['permissions'] ?? ['deploy'])
        ->call('share')
        ->assertHasErrors($field);

    expect(Server::whereNotNull('shared_from_server_id')->exists())->toBeFalse();
})->with([
    'unknown permission' => [['permissions' => ['root']], 'permissions.0'],
    'owner team' => [['teamId' => 0], 'teamId'],
]);

it('keeps the Deploy permission of a team that has resources on the server', function () {
    $copy = sharedCopyWith(ServerSharePermission::Deploy, ServerSharePermission::Terminal);
    $destination = $copy->standaloneDockers()->sole();
    Application::factory()->create([
        'environment_id' => Environment::factory()->create(['project_id' => Project::factory()->create(['team_id' => $this->team->id])->id])->id,
        'destination_id' => $destination->id,
        'destination_type' => $destination->getMorphClass(),
    ]);
    actAs($this->rootAdmin, $this->rootTeam);

    Livewire::test(Sharing::class, ['server' => $this->source])
        ->set('teamId', $this->team->id)
        ->set('permissions', ['terminal'])
        ->call('share')
        ->assertDispatched('error');

    expect($copy->fresh()->share_permissions)->toBe(['deploy', 'terminal']);
});

it('lets a team place resources on a shared server only with the Deploy permission', function (array $permissions, bool $allowed) {
    $copy = sharedCopyWith(...$permissions);

    expect(Gate::forUser($this->teamAdmin)->allows('placeResource', $copy))->toBe($allowed);
})->with([
    'with Deploy' => [[ServerSharePermission::Deploy], true],
    'without Deploy' => [[ServerSharePermission::Terminal, ServerSharePermission::Metrics, ServerSharePermission::Manage], false],
]);

it('opens a terminal on a shared server with the SSH key of the owner only with the Terminal permission', function (array $permissions, bool $allowed) {
    $copy = sharedCopyWith(...$permissions);
    actAs($this->teamAdmin, $this->team);
    $token = app(TerminalSessionService::class)->issue($this->teamAdmin, $copy);

    $response = $this->postJson('/terminal/session', ['token' => $token]);

    if ($allowed) {
        $response->assertOk();
        expect($response->json('command'))
            ->toContain($this->source->privateKey->getKeyLocation())
            ->toContain("'deploy'@'203.0.113.10'");
    } else {
        $response->assertForbidden();
    }
    $this->postJson('/terminal/auth/ips')->assertOk()->assertJsonPath('ipAddresses', $allowed ? ['203.0.113.10'] : []);
})->with([
    'with Terminal' => [[ServerSharePermission::Terminal], true],
    'without Terminal' => [[ServerSharePermission::Deploy, ServerSharePermission::Metrics, ServerSharePermission::Manage], false],
]);

it('turns the terminal of a shared server off when the owner turns it off on the server', function () {
    $copy = sharedCopyWith(ServerSharePermission::Terminal);
    $this->source->settings->forceFill(['is_terminal_enabled' => false])->saveQuietly();
    actAs($this->teamAdmin, $this->team);
    $token = app(TerminalSessionService::class)->issue($this->teamAdmin, $copy);

    $this->postJson('/terminal/session', ['token' => $token])->assertForbidden();
});

it('shows the metrics of a shared server only with the Monitoring permission', function (array $permissions, int $status) {
    $copy = sharedCopyWith(...$permissions);
    actAs($this->teamMember, $this->team);

    $this->get(route('server.metrics', ['server_uuid' => $copy->uuid]))->assertStatus($status);
    expect($copy->fresh()->isMetricsEnabled())->toBe($status === 200);
})->with([
    'with Monitoring' => [[ServerSharePermission::Metrics], 200],
    'without Monitoring' => [[ServerSharePermission::Deploy, ServerSharePermission::Terminal, ServerSharePermission::Manage], 404],
]);

it('reads the metrics of a shared server from Sentinel of the owner', function () {
    $copy = sharedCopyWith(ServerSharePermission::Metrics);
    $token = $this->source->settings->sentinel_token;
    Process::fake(fn () => Process::result(output: '[{"time":"1700000000000","percent":"12.5"}]'));

    expect($copy->getCpuMetrics())->not->toBeEmpty();
    Process::assertRan(fn (PendingProcess $process): bool => str_contains(remoteProcessScript($process), "Bearer {$token}"));
});

it('does not let a team with Monitoring only change the metrics settings of the owner', function () {
    $copy = sharedCopyWith(ServerSharePermission::Metrics);
    actAs($this->teamAdmin, $this->team);

    Livewire::test(Charts::class, ['server_uuid' => $copy->uuid])->call('toggleMetrics');

    expect($this->source->settings->fresh()->is_metrics_enabled)->toBeTruthy();
});

it('opens the host pages of a shared server only with the Manage host permission', function (string $route, array $permissions, int $status) {
    $copy = sharedCopyWith(...$permissions);
    actAs($this->teamAdmin, $this->team);

    $this->get(route($route, ['server_uuid' => $copy->uuid]))->assertStatus($status);
})->with([
    'proxy with Manage' => ['server.proxy', [ServerSharePermission::Manage], 200],
    'proxy without Manage' => ['server.proxy', [ServerSharePermission::Deploy, ServerSharePermission::Terminal, ServerSharePermission::Metrics], 404],
    'Docker cleanup with Manage' => ['server.docker-cleanup', [ServerSharePermission::Manage], 200],
    'log drains without Manage' => ['server.log-drains', [ServerSharePermission::Deploy], 404],
    'patches with Manage' => ['server.security.patches', [ServerSharePermission::Manage], 200],
    'patches without Manage' => ['server.security.patches', [ServerSharePermission::Deploy], 403],
    'security settings with Manage' => ['server.security', [ServerSharePermission::Manage], 403],
]);

it('restarts the proxy of the owner server from a shared copy with the Manage host permission', function (string $user, array $permissions, bool $restarts) {
    Queue::fake();
    $copy = sharedCopyWith(...$permissions);
    actAs($this->{$user}, $this->team);

    Livewire::test(Navbar::class, ['server' => $copy])->call('restart');

    $restarts
        ? Queue::assertPushed(RestartProxyJob::class, fn (RestartProxyJob $job) => $job->server->is($this->source))
        : Queue::assertNotPushed(RestartProxyJob::class);
})->with([
    'admin with Manage' => ['teamAdmin', [ServerSharePermission::Manage], true],
    'member with Manage' => ['teamMember', [ServerSharePermission::Manage], false],
    'admin without Manage' => ['teamAdmin', [ServerSharePermission::Deploy, ServerSharePermission::Terminal, ServerSharePermission::Metrics], false],
]);

it('saves host settings on the owner server when a team with Manage host changes them', function () {
    $copy = sharedCopyWith(ServerSharePermission::Manage);
    actAs($this->teamAdmin, $this->team);

    Livewire::test(DockerCleanup::class, ['server_uuid' => $copy->uuid])
        ->set('dockerCleanupThreshold', 55)
        ->call('submit')
        ->assertDispatched('success');

    expect($this->source->settings->fresh()->docker_cleanup_threshold)->toBe(55)
        ->and($copy->settings->fresh()->docker_cleanup_threshold)->not->toBe(55);
});

it('keeps the connection, the deletion, and the API of the owner server closed for a team with full access', function () {
    $copy = sharedCopyWith(...ServerSharePermission::cases());
    actAs($this->teamAdmin, $this->team);
    $token = $this->teamAdmin->createToken('write-token', ['write'])->plainTextToken;

    $this->get(route('server.show', ['server_uuid' => $this->source->uuid]))->assertNotFound();
    $this->get(route('server.private-key', ['server_uuid' => $this->source->uuid]))->assertNotFound();
    $this->get(route('server.delete', ['server_uuid' => $this->source->uuid]))->assertNotFound();
    Auth::forgetGuards();
    $this->withToken($token)->patchJson('/api/v1/servers/'.$this->source->uuid, ['user' => 'attacker'])->assertNotFound();
    $this->withToken($token)->patchJson('/api/v1/servers/'.$copy->uuid, ['user' => 'attacker'])->assertForbidden();

    expect($this->source->fresh())->not->toBeNull()
        ->and($this->source->fresh()->trashed())->toBeFalse()
        ->and($this->source->fresh()->user)->toBe('deploy')
        ->and($copy->fresh()->user)->toBe('deploy');
});

it('links the pages of a shared server with the record of the team, and shows only what its access allows', function () {
    $copy = sharedCopyWith(ServerSharePermission::Metrics, ServerSharePermission::Manage);
    actAs($this->teamAdmin, $this->team);
    $base = '/server/'.$copy->uuid;

    foreach (['server.show', 'server.proxy'] as $route) {
        $html = $this->get(route($route, ['server_uuid' => $copy->uuid]))->assertOk()->getContent();

        expect($html)
            ->toContain($base.'/proxy"', $base.'/sentinel"', $base.'/metrics"', $base.'/docker-cleanup"', $base.'/security/patches"')
            ->not->toContain($base.'/terminal"', $base.'/destinations"', $base.'/private-key"', $base.'/security"', $base.'/transfer"')
            ->not->toContain('/server/'.$this->source->uuid);
    }
});
