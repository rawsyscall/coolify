<?php

use App\Livewire\SwitchTeam;
use App\Models\InstanceSettings;
use App\Models\Team;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;

uses(RefreshDatabase::class);

beforeEach(function () {
    InstanceSettings::forceCreate(['id' => 0]);

    $this->user = User::factory()->create();
    $this->currentTeam = $this->user->teams()->first();
    $this->otherTeam = Team::factory()->create();
    $this->otherTeam->members()->attach($this->user->id, ['role' => 'owner']);

    $this->actingAs($this->user);
    session(['currentTeam' => $this->currentTeam]);
});

test('switching teams always redirects to the dashboard', function () {
    $currentUrl = route('security.api-tokens', ['page' => 2]);

    Livewire::test(SwitchTeam::class)
        ->assertDontSee('window.location.href', false)
        ->call('switch_to', $this->otherTeam->id, $currentUrl)
        ->assertRedirect(route('dashboard'));

    expect(session('currentTeam')->is($this->otherTeam))->toBeTrue();
});

/**
 * The team ids of the switcher list, from top to bottom.
 *
 * @return list<int>
 */
function switcherTeamIds(): array
{
    preg_match_all('/data-team-id="(\d+)"/', Livewire::test(SwitchTeam::class)->html(), $matches);

    return array_map('intval', $matches[1]);
}

test('the switcher lists the teams in the order that the user saved', function () {
    $thirdTeam = Team::factory()->create();
    $thirdTeam->members()->attach($this->user->id, ['role' => 'member']);
    $order = [$thirdTeam->id, $this->currentTeam->id, $this->otherTeam->id];

    Livewire::test(SwitchTeam::class)->call('reorderTeams', $order);

    expect(switcherTeamIds())->toBe($order);
});

test('a team that the user joins later comes last in the switcher', function () {
    Livewire::test(SwitchTeam::class)->call('reorderTeams', [$this->otherTeam->id, $this->currentTeam->id]);
    $newTeam = Team::factory()->create();
    $newTeam->members()->attach($this->user->id, ['role' => 'member']);
    $this->user->unsetRelation('teams');

    expect(switcherTeamIds())->toBe([$this->otherTeam->id, $this->currentTeam->id, $newTeam->id]);
});

test('the order of the switcher belongs to the user, and teams of other users are ignored', function () {
    $otherMember = User::factory()->create();
    $this->otherTeam->members()->attach($otherMember->id, ['role' => 'member']);
    $foreignTeam = Team::factory()->create();

    Livewire::test(SwitchTeam::class)
        ->call('reorderTeams', [$foreignTeam->id, 'not-a-team', $this->otherTeam->id, $this->otherTeam->id, $this->currentTeam->id]);

    expect(switcherTeamIds())->toBe([$this->otherTeam->id, $this->currentTeam->id]);
    $this->assertDatabaseMissing('team_user', ['team_id' => $foreignTeam->id]);
    $this->assertDatabaseHas('team_user', ['team_id' => $this->otherTeam->id, 'user_id' => $otherMember->id, 'position' => null]);
});
