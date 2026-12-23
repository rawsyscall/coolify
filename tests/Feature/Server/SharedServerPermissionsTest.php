<?php

use App\Actions\Server\ShareServer;
use App\Enums\ServerSharePermission;
use App\Jobs\RestartProxyJob;
use App\Livewire\Project\New\GithubPrivateRepositoryDeployKey;
use App\Livewire\Project\Shared\GetLogs;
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
use Illuminate\Support\Facades\DB;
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

/**
 * @return list<ServerSharePermission> every permission except these
 */
function permissionsExcept(ServerSharePermission ...$without): array
{
    return array_values(array_filter(ServerSharePermission::cases(), fn (ServerSharePermission $permission) => ! in_array($permission, $without, true)));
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
        ->set('permissions', ['log_drains', 'metrics', 'deploy'])
        ->call('share')
        ->assertDispatched('success');

    expect(Server::where('team_id', $this->team->id)->sole()->share_permissions)->toBe(['deploy', 'metrics', 'log_drains']);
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
    'unknown permission' => [['permissions' => ['manage']], 'permissions.0'],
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

it('gives a shared copy that could manage the host every host permission when the instance upgrades', function () {
    $withManage = sharedCopyWith(ServerSharePermission::Deploy);
    $withoutManage = ShareServer::run($this->source, Team::factory()->create(), [ServerSharePermission::Terminal]);
    DB::table('servers')->where('id', $withManage->id)->update(['share_permissions' => json_encode(['deploy', 'manage'])]);

    (require database_path('migrations/2026_12_14_144740_split_manage_share_permission_on_servers_table.php'))->up();

    expect($withManage->fresh()->share_permissions)->toBe(['deploy', 'proxy', 'sentinel', 'docker', 'patches', 'log_drains', 'ca_certificate'])
        ->and($withoutManage->fresh()->share_permissions)->toBe(['terminal'])
        ->and($this->source->fresh()->share_permissions)->toBeNull();
});

it('lets a team place resources on a shared server only with the Deploy permission', function (array $permissions, bool $allowed) {
    $copy = sharedCopyWith(...$permissions);

    expect(Gate::forUser($this->teamAdmin)->allows('placeResource', $copy))->toBe($allowed);
})->with([
    'with Deploy' => [[ServerSharePermission::Deploy], true],
    'without Deploy' => [permissionsExcept(ServerSharePermission::Deploy), false],
]);

it('scans the repository of a new application on a shared server only with the Deploy permission', function (array $permissions, bool $scans) {
    $copy = sharedCopyWith(...$permissions);
    $project = Project::factory()->create(['team_id' => $this->team->id]);
    $environment = Environment::factory()->create(['project_id' => $project->id]);
    $deployKey = PrivateKey::factory()->create(['team_id' => $this->team->id]);
    actAs($this->teamAdmin, $this->team);

    $component = Livewire::test(GithubPrivateRepositoryDeployKey::class, ['type' => 'private-deploy-key'])
        ->set('parameters', ['project_uuid' => $project->uuid, 'environment_uuid' => $environment->uuid])
        ->set('query', ['destination' => $copy->standaloneDockers()->sole()->uuid])
        ->call('setPrivateKey', $deployKey->id)
        ->set('repository_url', 'git@github.com:acme/web.git')
        ->set('branch', 'main')
        ->call('detectRepository');

    $ranScan = fn (PendingProcess $process): bool => str_contains(remoteProcessScript($process), 'ls-tree')
        && str_contains(remoteProcessScript($process), "'deploy'@'203.0.113.10'");
    if ($scans) {
        $component->assertOk();
        Process::assertRan($ranScan);
    } else {
        $component->assertForbidden();
        Process::assertDidntRun($ranScan);
    }
})->with([
    'with Deploy' => [[ServerSharePermission::Deploy], true],
    'without Deploy' => [permissionsExcept(ServerSharePermission::Deploy), false],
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
    'without Terminal' => [permissionsExcept(ServerSharePermission::Terminal), false],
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
    'without Monitoring' => [permissionsExcept(ServerSharePermission::Metrics), 404],
]);

it('reads the metrics of a shared server from Sentinel of the owner', function () {
    $copy = sharedCopyWith(ServerSharePermission::Metrics);
    $token = $this->source->settings->sentinel_token;
    Process::fake(fn () => Process::result(output: '[{"time":"1700000000000","percent":"12.5"}]'));

    expect($copy->getCpuMetrics())->not->toBeEmpty();
    Process::assertRan(fn (PendingProcess $process): bool => str_contains(remoteProcessScript($process), "Bearer {$token}"));
});

it('does not let a team with Monitoring change the metrics settings of the owner', function (array $permissions) {
    $copy = sharedCopyWith(...$permissions);
    actAs($this->teamAdmin, $this->team);

    Livewire::test(Charts::class, ['server_uuid' => $copy->uuid])->call('toggleMetrics');

    expect($this->source->settings->fresh()->is_metrics_enabled)->toBeTruthy();
})->with([
    'Monitoring only' => [[ServerSharePermission::Metrics]],
    'Monitoring and another host function' => [[ServerSharePermission::Metrics, ServerSharePermission::LogDrains]],
]);

it('opens each host page of a shared server only with the permission of that page', function (string $route, ServerSharePermission $permission, int $denied) {
    $copy = sharedCopyWith($permission);
    $other = ShareServer::run($this->source, $otherTeam = Team::factory()->create(['show_boarding' => false]), permissionsExcept($permission));
    $otherTeam->members()->attach($this->teamAdmin->id, ['role' => 'admin']);

    actAs($this->teamAdmin, $this->team);
    $this->get(route($route, ['server_uuid' => $copy->uuid]))->assertOk();

    // A team with every other permission does not get the page.
    actAs($this->teamAdmin, $otherTeam);
    $this->get(route($route, ['server_uuid' => $other->uuid]))->assertStatus($denied);
})->with([
    'proxy' => ['server.proxy', ServerSharePermission::Proxy, 404],
    'proxy logs' => ['server.proxy.logs', ServerSharePermission::Proxy, 404],
    'Sentinel' => ['server.sentinel', ServerSharePermission::Sentinel, 404],
    // These two pages send an unknown server to the list of servers.
    'Docker cleanup' => ['server.docker-cleanup', ServerSharePermission::Docker, 302],
    'patches' => ['server.security.patches', ServerSharePermission::Patches, 403],
    'log drains' => ['server.log-drains', ServerSharePermission::LogDrains, 404],
    'CA certificate' => ['server.ca-certificate', ServerSharePermission::CaCertificate, 302],
]);

it('keeps the security settings of the owner server closed for a team with every permission', function () {
    $copy = sharedCopyWith(...ServerSharePermission::cases());
    actAs($this->teamAdmin, $this->team);

    $this->get(route('server.security', ['server_uuid' => $copy->uuid]))->assertForbidden();
});

it('restarts the proxy of the owner server from a shared copy with the Proxy permission', function (string $user, array $permissions, bool $restarts) {
    Queue::fake();
    $copy = sharedCopyWith(...$permissions);
    actAs($this->{$user}, $this->team);

    Livewire::test(Navbar::class, ['server' => $copy])->call('restart');

    $restarts
        ? Queue::assertPushed(RestartProxyJob::class, fn (RestartProxyJob $job) => $job->server->is($this->source))
        : Queue::assertNotPushed(RestartProxyJob::class);
})->with([
    'admin with Proxy' => ['teamAdmin', [ServerSharePermission::Proxy], true],
    'member with Proxy' => ['teamMember', [ServerSharePermission::Proxy], false],
    'admin without Proxy' => ['teamAdmin', permissionsExcept(ServerSharePermission::Proxy), false],
]);

it('reads the logs of the proxy of the owner server only with the Proxy permission', function (array $permissions, bool $reads) {
    sharedCopyWith(...$permissions);
    actAs($this->teamAdmin, $this->team);

    Livewire::test(GetLogs::class, ['server' => $this->source, 'container' => 'coolify-proxy'])->call('getLogs');

    $reads
        ? Process::assertRan(fn (PendingProcess $process): bool => str_contains(remoteProcessScript($process), 'coolify-proxy'))
        : Process::assertNothingRan();
})->with([
    'with Proxy' => [[ServerSharePermission::Proxy], true],
    'without Proxy' => [permissionsExcept(ServerSharePermission::Proxy), false],
]);

it('saves host settings on the owner server when a team with the permission changes them', function () {
    $copy = sharedCopyWith(ServerSharePermission::Docker);
    actAs($this->teamAdmin, $this->team);

    Livewire::test(DockerCleanup::class, ['server_uuid' => $copy->uuid])
        ->set('dockerCleanupThreshold', 55)
        ->call('submit')
        ->assertDispatched('success');

    expect($this->source->settings->fresh()->docker_cleanup_threshold)->toBe(55)
        ->and($copy->settings->fresh()->docker_cleanup_threshold)->not->toBe(55);
});

it('stops an open host page when the permission is taken away from the team', function (string $component, ServerSharePermission $permission, array $input, string $action) {
    $copy = sharedCopyWith($permission);
    actAs($this->teamAdmin, $this->team);
    $page = Livewire::test($component, ['server_uuid' => $copy->uuid]);
    foreach ($input as $property => $value) {
        $page->set($property, $value);
    }
    Process::fake();

    // The team keeps every other permission.
    $copy->forceFill(['share_permissions' => array_column(permissionsExcept($permission), 'value')])->save();
    $page->call($action);

    Process::assertNothingRan();
    expect($this->source->settings->fresh()->docker_cleanup_threshold)->not->toBe(55);
})->with([
    'metrics' => [Charts::class, ServerSharePermission::Metrics, [], 'loadData'],
    'Docker cleanup' => [DockerCleanup::class, ServerSharePermission::Docker, ['dockerCleanupThreshold' => 55], 'submit'],
]);

it('does not combine the admin role in one team with the permission of another team', function () {
    $copy = sharedCopyWith(ServerSharePermission::Docker);
    ShareServer::run($this->source, $adminTeam = Team::factory()->create(), permissionsExcept(ServerSharePermission::Docker));
    $adminTeam->members()->attach($this->teamMember->id, ['role' => 'admin']);
    actAs($this->teamMember, $this->team);

    Livewire::test(DockerCleanup::class, ['server_uuid' => $copy->uuid])
        ->set('dockerCleanupThreshold', 55)
        ->call('submit');

    expect($this->source->settings->fresh()->docker_cleanup_threshold)->not->toBe(55);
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
    $copy = sharedCopyWith(ServerSharePermission::Metrics, ServerSharePermission::Proxy, ServerSharePermission::Docker, ServerSharePermission::Patches);
    actAs($this->teamAdmin, $this->team);
    $base = '/server/'.$copy->uuid;

    foreach (['server.show', 'server.proxy'] as $route) {
        $html = $this->get(route($route, ['server_uuid' => $copy->uuid]))->assertOk()->getContent();

        expect($html)->toContain($base.'/proxy"', $base.'/metrics"', $base.'/docker-cleanup"', $base.'/security/patches"');
        // One by one: a negated toContain() with several values passes when any of them is missing.
        foreach (['terminal', 'destinations', 'private-key', 'security', 'transfer', 'sentinel', 'log-drains', 'ca-certificate'] as $hidden) {
            expect($html)->not->toContain($base.'/'.$hidden.'"');
        }
        expect($html)->not->toContain('/server/'.$this->source->uuid);
    }
});
