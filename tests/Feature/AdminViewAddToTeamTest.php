<?php

use App\Livewire\Team\AdminView;
use App\Models\InstanceSettings;
use App\Models\Team;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Livewire\Livewire;

uses(RefreshDatabase::class);

beforeEach(function () {
    InstanceSettings::forceCreate(['id' => 0]);

    $this->rootTeam = Team::factory()->create(['id' => 0]);
    $this->rootAdmin = User::factory()->create();
    $this->rootTeam->members()->attach($this->rootAdmin->id, ['role' => 'admin']);

    $this->actingAs($this->rootAdmin);
    session(['currentTeam' => $this->rootTeam]);
});

test('an instance admin can add another user as an owner of a team they do not belong to', function () {
    $team = Team::factory()->create();
    $user = User::factory()->create(['email' => 'teammate@example.com']);
    Cache::put("team:{$user->id}", 'obsolete');
    Cache::put("user:{$user->id}:team:{$team->id}", 'obsolete');

    Livewire::test(AdminView::class)
        ->set('memberEmail', 'TEAMMATE@example.com')
        ->set('memberTeamId', $team->id)
        ->set('memberRole', 'owner')
        ->call('addToTeam')
        ->assertDispatched('success')
        ->assertSet('memberEmail', '');

    $this->assertDatabaseHas('team_user', [
        'team_id' => $team->id,
        'user_id' => $user->id,
        'role' => 'owner',
        'access' => null,
    ]);
    expect(Cache::has("team:{$user->id}"))->toBeFalse()
        ->and(Cache::has("user:{$user->id}:team:{$team->id}"))->toBeFalse();
});

test('an instance admin can add themselves using their prefilled email and the default role', function () {
    $team = Team::factory()->create();

    Livewire::test(AdminView::class)
        ->set('memberTeamId', $team->id)
        ->call('addToTeam')
        ->assertDispatched('success');

    $this->assertDatabaseHas('team_user', [
        'team_id' => $team->id,
        'user_id' => $this->rootAdmin->id,
        'role' => 'member',
    ]);
});

test('a root team member cannot add a user even if the admin form was already opened', function () {
    $this->withoutVite();

    $team = Team::factory()->create();
    $user = User::factory()->create();
    $component = Livewire::test(AdminView::class)
        ->set('memberEmail', $user->email)
        ->set('memberTeamId', $team->id);

    $this->rootTeam->members()->updateExistingPivot($this->rootAdmin->id, ['role' => 'member']);
    $this->actingAs($this->rootAdmin->fresh());

    $component->call('addToTeam');

    $this->assertDatabaseMissing('team_user', ['team_id' => $team->id, 'user_id' => $user->id]);
    $component->assertRedirect(route('dashboard'));
});

test('adding an existing team member reports an error and leaves their role unchanged', function () {
    $team = Team::factory()->create();
    $user = User::factory()->create();
    $team->members()->attach($user->id, ['role' => 'member']);

    Livewire::test(AdminView::class)
        ->set('memberEmail', $user->email)
        ->set('memberTeamId', $team->id)
        ->set('memberRole', 'admin')
        ->call('addToTeam')
        ->assertDispatched('error');

    $this->assertDatabaseHas('team_user', ['team_id' => $team->id, 'user_id' => $user->id, 'role' => 'member']);
    $this->assertDatabaseMissing('team_user', ['team_id' => $team->id, 'user_id' => $user->id, 'role' => 'admin']);
});

test('a root team admin cannot add a root team owner', function () {
    $user = User::factory()->create();

    $component = Livewire::test(AdminView::class)
        ->set('memberEmail', $user->email)
        ->set('memberTeamId', 0)
        ->set('memberRole', 'owner')
        ->call('addToTeam');

    $this->assertDatabaseMissing('team_user', ['team_id' => 0, 'user_id' => $user->id]);
    $component->assertDispatched('error');
});

test('a root team owner can add another root team owner', function () {
    $owner = User::factory()->create();
    $this->rootTeam->members()->attach($owner->id, ['role' => 'owner']);
    $this->actingAs($owner);
    $user = User::factory()->create();

    Livewire::test(AdminView::class)
        ->set('memberEmail', $user->email)
        ->set('memberTeamId', 0)
        ->set('memberRole', 'owner')
        ->call('addToTeam')
        ->assertDispatched('success');

    $this->assertDatabaseHas('team_user', ['team_id' => 0, 'user_id' => $user->id, 'role' => 'owner']);
});

test('an unknown email gets a field error and does not add a team member', function () {
    $team = Team::factory()->create();

    Livewire::test(AdminView::class)
        ->set('memberEmail', 'unknown@example.com')
        ->set('memberTeamId', $team->id)
        ->call('addToTeam')
        ->assertHasErrors(['memberEmail' => 'No user has this email address.']);

    $this->assertDatabaseMissing('team_user', ['team_id' => $team->id]);
});
