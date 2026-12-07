<?php

namespace App\Livewire\Project\Shared;

use App\Models\Environment;
use App\Models\Project;
use App\Models\Scopes\VisibleThroughAccessGrants;
use App\Models\Team;
use App\Services\ResourceTeamMover;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\QueryException;
use Illuminate\Support\Collection;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;
use Livewire\Component;
use RuntimeException;

class MoveToTeam extends Component
{
    #[Locked]
    public ?Project $project = null;

    #[Locked]
    public ?Environment $environment = null;

    #[Locked]
    public ?Model $resource = null;

    #[Locked]
    public ?string $movedToTeam = null;

    /** @var list<string> */
    #[Locked]
    public array $warnings = [];

    public ?int $teamId = null;

    public ?int $targetProjectId = null;

    public ?int $targetEnvironmentId = null;

    public function mount($project = null, $environment = null, $resource = null): void
    {
        abort_unless(isInstanceAdmin(), 403);
        abort_unless(count(array_filter([$project, $environment, $resource])) === 1, 400);

        $this->project = $project;
        $this->environment = $environment;
        $this->resource = $resource;
    }

    public function updatedTeamId(): void
    {
        abort_unless(isInstanceAdmin(), 403);
        $this->reset('targetProjectId', 'targetEnvironmentId');
        $this->resetValidation();
    }

    public function updatedTargetProjectId(): void
    {
        abort_unless(isInstanceAdmin(), 403);
        $this->reset('targetEnvironmentId');
        $this->resetValidation(['targetProjectId', 'targetEnvironmentId']);
    }

    public function move(ResourceTeamMover $mover): void
    {
        abort_unless(isInstanceAdmin(), 403);
        if ($this->movedToTeam !== null) {
            return;
        }

        $sourceTeamId = $this->sourceTeamId();
        $this->resetValidation();
        $rules = ['teamId' => ['required', 'integer', Rule::notIn([$sourceTeamId]), Rule::exists('teams', 'id')]];
        if (! $this->project) {
            $rules['targetProjectId'] = ['required', 'integer', Rule::exists('projects', 'id')->where('team_id', $this->teamId)];
        }
        if ($this->resource) {
            $rules['targetEnvironmentId'] = ['required', 'integer', Rule::exists('environments', 'id')->where('project_id', $this->targetProjectId)];
        }
        $this->validate($rules, [
            'teamId.not_in' => 'Choose a different team.',
            'teamId.exists' => 'Choose an existing team.',
            'targetProjectId.exists' => 'Choose a project in the selected team.',
            'targetEnvironmentId.exists' => 'Choose an environment in the selected project.',
        ], ['teamId' => 'team', 'targetProjectId' => 'project', 'targetEnvironmentId' => 'environment']);

        $team = Team::find($this->teamId);
        $targetProject = $this->project ? null : Project::withoutGlobalScope(VisibleThroughAccessGrants::class)
            ->where('team_id', $this->teamId)->find($this->targetProjectId);
        $targetEnvironment = $this->resource ? $targetProject?->environments()->withoutGlobalScope(VisibleThroughAccessGrants::class)->find($this->targetEnvironmentId) : null;
        if (! $team || (! $this->project && ! $targetProject) || ($this->resource && ! $targetEnvironment)) {
            $this->addError('move', 'The move destination changed. Select a destination again.');

            return;
        }

        try {
            $this->warnings = match (true) {
                $this->project !== null => $mover->moveProject($this->project, $team),
                $this->environment !== null => $mover->moveEnvironment($this->environment, $targetProject),
                default => $mover->moveResource($this->resource, $targetEnvironment),
            };
        } catch (QueryException $exception) {
            report($exception);
            $this->addError('move', 'The move could not be saved. Nothing was moved.');

            return;
        } catch (ValidationException|RuntimeException $exception) {
            $message = $exception instanceof ValidationException ? collect($exception->errors())->flatten()->first() : $exception->getMessage();
            $this->addError('move', $message);
            $this->dispatch('error', $message);

            return;
        }

        $this->movedToTeam = $team->name;
        $this->dispatch('success', "Moved to team {$team->name}.");
    }

    private function sourceTeamId(): int
    {
        // A team switch in another tab must not filter the source or change its owner.
        $environment = $this->environment ?? $this->resource?->environment()->withoutGlobalScope(VisibleThroughAccessGrants::class)->firstOrFail();
        $project = $this->project ?? $environment->project()->withoutGlobalScope(VisibleThroughAccessGrants::class)->firstOrFail();

        return $project->team_id;
    }

    private function options(Collection $models): array
    {
        return $models->map(fn (Model $model): array => ['value' => $model->id, 'label' => $model->name])->all();
    }

    public function render()
    {
        abort_unless(isInstanceAdmin(), 403);
        $teams = $projects = $environments = collect();
        if ($this->movedToTeam === null) {
            $sourceTeamId = $this->sourceTeamId();
            // shortcut: loads every team of the instance, switch to a searchable select when instances have thousands of teams
            $teams = Team::whereKeyNot($sourceTeamId)->orderBy('name')->get(['id', 'name']);
            // This instance-admin action deliberately looks outside the session team's grants.
            if (! $this->project && $this->teamId !== null && $teams->contains('id', $this->teamId)) {
                $projects = Project::withoutGlobalScope(VisibleThroughAccessGrants::class)
                    ->where('team_id', $this->teamId)->orderBy('name')->get(['id', 'name']);
            }
            if ($this->resource && $this->targetProjectId !== null && $projects->contains('id', $this->targetProjectId)) {
                $environments = Environment::withoutGlobalScope(VisibleThroughAccessGrants::class)
                    ->where('project_id', $this->targetProjectId)->orderBy('name')->get(['id', 'name']);
            }
        }

        return view('livewire.project.shared.move-to-team', [
            'teams' => $this->options($teams),
            'projects' => $this->options($projects),
            'environments' => $this->options($environments),
        ]);
    }
}
