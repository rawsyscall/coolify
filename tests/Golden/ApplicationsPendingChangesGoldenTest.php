<?php

/**
 * A deployment records the configuration that it used. When nobody saves a setting while it runs, the
 * application has no pending change afterwards. Runs every application fixture of the golden test.
 */

use App\Enums\ApplicationDeploymentStatus;
use App\Models\ApplicationDeploymentQueue;
use App\Models\Server;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Golden\Support\GoldenHarness;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

beforeEach(function () {
    Server::flushIdentityMap();
});

it('leaves no pending configuration change after a deployment', function (string $path, ?string $variant) {
    GoldenHarness::run(GoldenHarness::load($path, $variant));

    $deployment = ApplicationDeploymentQueue::query()->latest('id')->first();
    if ($deployment?->status !== ApplicationDeploymentStatus::FINISHED->value || (int) $deployment->pull_request_id !== 0) {
        $this->markTestSkipped('The fixture is a preview deployment or a deployment that fails.');
    }

    expect($deployment->configuration_snapshot)->not->toBeNull()
        ->and($deployment->application->pendingDeploymentConfigurationDiff()->toArray()['changes'] ?? [])->toBe([]);
})->with(fn () => GoldenHarness::cases('applications'));
