<?php

use App\Actions\Application\CleanupPreviewDeployment;
use App\Enums\ApplicationDeploymentStatus;
use App\Jobs\DeleteResourceJob;
use App\Models\Application;
use App\Models\ApplicationDeploymentQueue;
use App\Models\ApplicationPreview;
use App\Models\Environment;
use App\Models\PrivateKey;
use App\Models\Project;
use App\Models\Server;
use App\Models\Team;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Process\PendingProcess;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Queue;

uses(RefreshDatabase::class);

it('does not deploy the preview of a merge request that closed while the server was unreachable', function () {
    Server::flushIdentityMap();
    Queue::fake();
    $team = Team::factory()->create();
    $project = Project::factory()->create(['team_id' => $team->id]);
    $environment = Environment::factory()->create(['project_id' => $project->id]);
    $server = Server::factory()->create(['team_id' => $team->id]);
    $server->settings->update(['is_reachable' => true, 'is_usable' => true, 'force_disabled' => false]);
    $destination = $server->standaloneDockers()->firstOrFail();
    $application = Application::create([
        'name' => 'gitlab-mr-unreachable-app',
        'git_repository' => 'https://gitlab.com/test-org/test-repo',
        'git_branch' => 'main',
        'build_pack' => 'nixpacks',
        'ports_exposes' => '3000',
        'environment_id' => $environment->id,
        'destination_id' => $destination->id,
        'destination_type' => $destination->getMorphClass(),
    ]);
    ApplicationPreview::create([
        'application_id' => $application->id,
        'pull_request_id' => 42,
        'pull_request_html_url' => 'https://gitlab.com/test-org/test-repo/-/merge_requests/42',
        'git_type' => 'gitlab',
    ]);
    // The last push to the merge request queued a preview deployment that waits for a build slot.
    $previewDeployment = ApplicationDeploymentQueue::create([
        'application_id' => $application->id,
        'deployment_uuid' => 'closedmrpreview000000001',
        'server_id' => $server->id,
        'destination_id' => $destination->id,
        'commit' => 'abc1234def5678',
        'pull_request_id' => 42,
        'is_webhook' => true,
        'status' => ApplicationDeploymentStatus::QUEUED->value,
    ]);

    // The server is unreachable for a moment when the merge request is merged.
    $server->settings->update(['is_reachable' => false]);
    $this->postJson('/webhooks/source/gitlab/events/manual', [
        'object_kind' => 'merge_request',
        'project' => ['id' => 987654321, 'path_with_namespace' => 'test-org/test-repo'],
        'object_attributes' => [
            'action' => 'merge',
            'iid' => 42,
            'url' => 'https://gitlab.com/test-org/test-repo/-/merge_requests/42',
            'title' => 'Change',
            'source_branch' => 'feature/x',
            'target_branch' => 'main',
            'source_project_id' => 987654321,
            'target_project_id' => 987654321,
            'last_commit' => ['id' => 'abc1234def5678', 'message' => 'Change'],
        ],
    ], [
        'X-Gitlab-Event' => 'Merge Request Hook',
        'X-Gitlab-Token' => $application->manual_webhook_secret_gitlab,
    ])->assertOk();

    // The server is back, and the queue of the application advances (any deployment on it ends).
    $server->settings->update(['is_reachable' => true]);
    queue_next_deployment($application->fresh());

    expect($previewDeployment->fresh()->status)->not->toBeIn([
        ApplicationDeploymentStatus::QUEUED->value,
        ApplicationDeploymentStatus::IN_PROGRESS->value,
    ]);
});

it('cleans up a pull request that a manual webhook closes while the server is down', function (string $provider, string $host, array $headers, array $payload) {
    Server::flushIdentityMap();
    // The GitHub handler works in a queued job, so only the deletion job is faked.
    Queue::fake([DeleteResourceJob::class]);
    Process::fake();
    $team = Team::factory()->create();
    $environment = Environment::factory()->create(['project_id' => Project::factory()->create(['team_id' => $team->id])->id]);
    $server = Server::factory()->create(['team_id' => $team->id]);
    $server->settings->update(['is_reachable' => false, 'is_usable' => true, 'force_disabled' => false]);
    $destination = $server->standaloneDockers()->firstOrFail();
    $application = Application::create([
        'name' => "{$provider}-closed-pr-app",
        'git_repository' => "https://{$host}/test-org/test-repo",
        'git_branch' => 'main',
        'build_pack' => 'nixpacks',
        'ports_exposes' => '3000',
        'environment_id' => $environment->id,
        'destination_id' => $destination->id,
        'destination_type' => $destination->getMorphClass(),
    ]);
    $preview = ApplicationPreview::create([
        'application_id' => $application->id,
        'pull_request_id' => 42,
        'pull_request_html_url' => "https://{$host}/test-org/test-repo/pull/42",
        'git_type' => $provider,
    ]);
    $deployment = ApplicationDeploymentQueue::create([
        'application_id' => $application->id,
        'deployment_uuid' => 'closedprwebhook000000042',
        'server_id' => $server->id,
        'destination_id' => $destination->id,
        'commit' => 'abc1234def5678',
        'pull_request_id' => 42,
        'is_webhook' => true,
        'status' => ApplicationDeploymentStatus::QUEUED->value,
    ]);

    $body = json_encode($payload, JSON_THROW_ON_ERROR);
    $signature = 'sha256='.hash_hmac('sha256', $body, $application->{"manual_webhook_secret_{$provider}"});
    $this->call('POST', "/webhooks/source/{$provider}/events/manual", [], [], [], [
        ...array_map(fn (string $value) => $value === '{signature}' ? $signature : $value, $headers),
        'CONTENT_TYPE' => 'application/json',
    ], $body)->assertOk();

    expect($deployment->fresh()->status)->toBe(ApplicationDeploymentStatus::CANCELLED_BY_USER->value);
    Queue::assertPushed(DeleteResourceJob::class, fn (DeleteResourceJob $job) => $job->resource->is($preview));
    Process::assertNothingRan();
})->with([
    'GitHub' => ['github', 'github.com', ['HTTP_X-GitHub-Event' => 'pull_request', 'HTTP_X-Hub-Signature-256' => '{signature}'], [
        'action' => 'closed',
        'number' => 42,
        'repository' => ['id' => 987654321, 'full_name' => 'test-org/test-repo'],
        'pull_request' => [
            'html_url' => 'https://github.com/test-org/test-repo/pull/42',
            'title' => 'Change',
            'author_association' => 'OWNER',
            'head' => ['ref' => 'feature/x', 'sha' => 'e83c5163316f89bfbde7d9ab23ca2e25604af290'],
            'base' => ['ref' => 'main'],
        ],
    ]],
    'Gitea' => ['gitea', 'gitea.example.com', ['HTTP_X-Gitea-Event' => 'pull_request', 'HTTP_X-Hub-Signature-256' => '{signature}'], [
        'action' => 'closed',
        'number' => 42,
        'repository' => ['id' => 987654321, 'full_name' => 'test-org/test-repo'],
        'pull_request' => [
            'html_url' => 'https://gitea.example.com/test-org/test-repo/pulls/42',
            'title' => 'Change',
            'head' => ['ref' => 'feature/x', 'sha' => 'abc1234def5678', 'repo' => ['id' => 987654321]],
            'base' => ['ref' => 'main', 'repo' => ['id' => 987654321]],
        ],
    ]],
    'Bitbucket' => ['bitbucket', 'bitbucket.org', ['HTTP_X-Event-Key' => 'pullrequest:fulfilled', 'HTTP_X-Hub-Signature' => '{signature}'], [
        'repository' => ['full_name' => 'test-org/test-repo', 'uuid' => '{repository-uuid}'],
        'pullrequest' => [
            'id' => 42,
            'title' => 'Change',
            'links' => ['html' => ['href' => 'https://bitbucket.org/test-org/test-repo/pull-requests/42']],
            'source' => ['branch' => ['name' => 'feature/x'], 'commit' => ['hash' => 'abc1234def5678'], 'repository' => ['uuid' => '{repository-uuid}']],
            'destination' => ['branch' => ['name' => 'main'], 'repository' => ['uuid' => '{repository-uuid}']],
        ],
    ]],
]);

/**
 * An application with the preview of pull request 7 on a server, and a fake of the server that lists one
 * container of that preview.
 *
 * @return array{0: Server, 1: Application, 2: ApplicationPreview}
 */
function previewOnServerWithContainer(array &$sentToServer): array
{
    Server::flushIdentityMap();
    config(['constants.ssh.mux_enabled' => false, 'constants.ssh.host_key_checking' => 'off']);
    $team = Team::factory()->create();
    $environment = Environment::factory()->create(['project_id' => Project::factory()->create(['team_id' => $team->id])->id]);
    $server = Server::factory()->create(['team_id' => $team->id, 'private_key_id' => PrivateKey::factory()->create(['team_id' => $team->id])->id]);
    $server->settings->update(['is_reachable' => true, 'is_usable' => true, 'force_disabled' => false]);
    $destination = $server->standaloneDockers()->firstOrFail();
    $application = Application::create([
        'name' => 'closed-pr-full-path-app',
        'git_repository' => 'https://github.com/test-org/test-repo',
        'git_branch' => 'main',
        'build_pack' => 'nixpacks',
        'ports_exposes' => '3000',
        'environment_id' => $environment->id,
        'destination_id' => $destination->id,
        'destination_type' => $destination->getMorphClass(),
    ]);
    $preview = ApplicationPreview::create([
        'application_id' => $application->id,
        'pull_request_id' => 7,
        'pull_request_html_url' => 'https://github.com/test-org/test-repo/pull/7',
    ]);
    Process::fake(function (PendingProcess $process) use (&$sentToServer, $application) {
        $script = remoteProcessScript($process);
        $sentToServer[] = $script;

        return Process::result(output: str_contains($script, 'docker ps') ? json_encode([
            'ID' => 'c0ffee000007',
            'Names' => "{$application->uuid}-pr-7",
            'State' => 'running',
            'Labels' => "coolify.managed=true,coolify.applicationUuid={$application->uuid},coolify.pullRequestId=7",
        ]) : '');
    });

    return [$server, $application, $preview];
}

it('keeps the closed preview while the server is down and removes its containers at the next cleanup', function () {
    $sentToServer = [];
    [$server, $application, $preview] = previewOnServerWithContainer($sentToServer);
    $deployment = ApplicationDeploymentQueue::create([
        'application_id' => $application->id,
        'deployment_uuid' => 'closedprfullpath00000007',
        'server_id' => $server->id,
        'destination_id' => $application->destination_id,
        'commit' => 'abc1234',
        'pull_request_id' => 7,
        'status' => ApplicationDeploymentStatus::QUEUED->value,
    ]);

    // The pull request is closed while the server is down. The deletion job runs for real.
    $server->settings->update(['is_reachable' => false]);
    CleanupPreviewDeployment::run($application->fresh(), 7, $preview);

    // The user no longer sees the preview, but its record stays for the cleanup of the server.
    expect($deployment->fresh()->status)->toBe(ApplicationDeploymentStatus::CANCELLED_BY_USER->value)
        ->and(ApplicationPreview::find($preview->id))->toBeNull()
        ->and(ApplicationPreview::withTrashed()->find($preview->id))->not->toBeNull()
        ->and($sentToServer)->toBe([]);

    // The server is back, and the daily cleanup of stuck resources runs.
    $server->settings->update(['is_reachable' => true]);
    Server::flushIdentityMap();
    $this->artisan('cleanup:stucked-resources')->run();

    expect(ApplicationPreview::withTrashed()->find($preview->id))->toBeNull()
        ->and(implode("\n", $sentToServer))->toContain("docker rm -f '{$application->uuid}-pr-7'");
});

it('cancels the deployment of a preview that a user deletes while the server is down, without reaching the server', function () {
    $sentToServer = [];
    [$server, $application, $preview] = previewOnServerWithContainer($sentToServer);
    $deployment = ApplicationDeploymentQueue::create([
        'application_id' => $application->id,
        'deployment_uuid' => 'deletedpreview0000000007',
        'server_id' => $server->id,
        'destination_id' => $application->destination_id,
        'commit' => 'abc1234',
        'pull_request_id' => 7,
        'status' => ApplicationDeploymentStatus::IN_PROGRESS->value,
    ]);
    $server->settings->update(['is_reachable' => false]);
    Server::flushIdentityMap();

    (new DeleteResourceJob($preview))->handle();

    expect($deployment->fresh()->status)->toBe(ApplicationDeploymentStatus::CANCELLED_BY_USER->value)
        ->and(ApplicationPreview::withTrashed()->find($preview->id)?->trashed())->toBeTrue()
        ->and($sentToServer)->toBe([]);
});

it('does not touch the containers of a pull request that was opened again before the cleanup ran', function () {
    $sentToServer = [];
    [, $application, $closedPreview] = previewOnServerWithContainer($sentToServer);
    $closedPreview->delete();
    $reopenedPreview = ApplicationPreview::create([
        'application_id' => $application->id,
        'pull_request_id' => 7,
        'pull_request_html_url' => 'https://github.com/test-org/test-repo/pull/7',
    ]);

    $this->artisan('cleanup:stucked-resources')->run();

    expect(ApplicationPreview::withTrashed()->find($closedPreview->id))->toBeNull()
        ->and(ApplicationPreview::find($reopenedPreview->id))->not->toBeNull()
        ->and(implode("\n", $sentToServer))->not->toContain('docker rm')->not->toContain('docker stop');
});

it('cancels the deployments and deletes the preview of a closed pull request while the server is down', function () {
    Server::flushIdentityMap();
    Queue::fake();
    Process::fake();
    $team = Team::factory()->create();
    $environment = Environment::factory()->create(['project_id' => Project::factory()->create(['team_id' => $team->id])->id]);
    $server = Server::factory()->create(['team_id' => $team->id]);
    $server->settings->update(['is_reachable' => false, 'is_usable' => true, 'force_disabled' => false]);
    $destination = $server->standaloneDockers()->firstOrFail();
    $application = Application::create([
        'name' => 'closed-pr-app',
        'git_repository' => 'https://github.com/test-org/test-repo',
        'git_branch' => 'main',
        'build_pack' => 'nixpacks',
        'ports_exposes' => '3000',
        'environment_id' => $environment->id,
        'destination_id' => $destination->id,
        'destination_type' => $destination->getMorphClass(),
    ]);
    $preview = ApplicationPreview::create([
        'application_id' => $application->id,
        'pull_request_id' => 7,
        'pull_request_html_url' => 'https://github.com/test-org/test-repo/pull/7',
    ]);
    $deployment = ApplicationDeploymentQueue::create([
        'application_id' => $application->id,
        'deployment_uuid' => 'closedprpreview000000007',
        'server_id' => $server->id,
        'destination_id' => $destination->id,
        'commit' => 'abc1234',
        'pull_request_id' => 7,
        'status' => ApplicationDeploymentStatus::QUEUED->value,
    ]);

    $result = CleanupPreviewDeployment::run($application->fresh(), 7, $preview);

    expect($result['cancelled_deployments'])->toBe(1)
        ->and($deployment->fresh()->status)->toBe(ApplicationDeploymentStatus::CANCELLED_BY_USER->value);
    Queue::assertPushed(DeleteResourceJob::class, fn (DeleteResourceJob $job) => $job->resource->is($preview));
    // Nothing is sent to the server while it is down.
    Process::assertNothingRan();
});
