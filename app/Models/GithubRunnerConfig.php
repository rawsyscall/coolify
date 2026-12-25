<?php

namespace App\Models;

use App\Enums\GithubRunnerDockerMode;
use App\Enums\GithubRunnerStatus;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class GithubRunnerConfig extends BaseModel
{
    /**
     * Labels that every Coolify runner registers in addition to the custom labels.
     */
    public const DEFAULT_LABELS = ['self-hosted', 'linux'];

    /**
     * Architecture label of GitHub for each `uname -m` value that the official runner image supports.
     */
    private const ARCHITECTURE_LABELS = ['x86_64' => 'x64', 'aarch64' => 'arm64'];

    protected $fillable = [
        'server_id',
        'github_app_id',
        'labels',
        'is_enabled',
        'is_dedicated',
        'allow_pull_requests',
        'max_runners',
        'docker_mode',
        'runner_image',
        'cpu_limit',
        'memory_limit',
        'capacity_wait_timeout',
        'idle_timeout',
        'job_timeout',
    ];

    protected function casts(): array
    {
        return [
            'labels' => 'array',
            'is_enabled' => 'boolean',
            'is_dedicated' => 'boolean',
            'allow_pull_requests' => 'boolean',
            'max_runners' => 'integer',
            'docker_mode' => GithubRunnerDockerMode::class,
            'capacity_wait_timeout' => 'integer',
            'idle_timeout' => 'integer',
            'job_timeout' => 'integer',
        ];
    }

    public function server(): BelongsTo
    {
        return $this->belongsTo(Server::class);
    }

    public function githubApp(): BelongsTo
    {
        return $this->belongsTo(GithubApp::class);
    }

    public function executions(): HasMany
    {
        return $this->hasMany(GithubRunnerExecution::class);
    }

    /**
     * Labels sent to GitHub when a runner is registered. A server whose architecture is unknown or not
     * supported gets no architecture label, so it never runs a job that asks for one.
     *
     * @return array<int, string>
     */
    public function registeredLabels(): array
    {
        $architecture = self::ARCHITECTURE_LABELS[data_get($this->server, 'server_metadata.arch', '')] ?? null;

        return array_values(array_unique([
            ...self::DEFAULT_LABELS,
            ...array_filter([$architecture]),
            ...array_map('strtolower', $this->labels ?? []),
        ]));
    }

    /**
     * A job matches when it asks for at least one custom label and every label it asks for is registered.
     * Jobs that only ask for generic labels such as "self-hosted" are left for other runners.
     *
     * @param  array<int, string>  $requestedLabels
     */
    public function matchesLabels(array $requestedLabels): bool
    {
        $requested = array_map(fn ($label) => strtolower((string) $label), $requestedLabels);
        $custom = array_map('strtolower', $this->labels ?? []);

        if (array_intersect($requested, $custom) === []) {
            return false;
        }

        return array_diff($requested, $this->registeredLabels()) === [];
    }

    /**
     * Also accepts a job whose only open question is the architecture of a server that is not detected yet.
     * GitHub announces a queued job once, so a job refused before the detection would never start.
     * Provisioning uses matchesLabels(), so the job waits in the queue until the architecture is known.
     * If it does not match then, the job is dropped after the queue wait timeout.
     *
     * @param  array<int, string>  $requestedLabels
     */
    public function canQueueLabels(array $requestedLabels): bool
    {
        if ($this->matchesLabels($requestedLabels)) {
            return true;
        }
        if ($this->server === null || $this->server->hasKnownArchitecture()) {
            return false;
        }

        return collect(self::ARCHITECTURE_LABELS)->contains(fn (string $architecture) => $this->matchesLabels(
            array_filter($requestedLabels, fn (string $label) => strtolower($label) !== $architecture)
        ));
    }

    public function occupiedRunnerCount(): int
    {
        return $this->executions()->whereIn('status', GithubRunnerStatus::occupying())->count();
    }

    public function runnerImage(): string
    {
        return filled($this->runner_image) ? $this->runner_image : config('constants.github_runner.image');
    }
}
