<?php

use App\Models\Team;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

beforeEach(function () {
    seedBrowserResourceStack();
    $this->user = User::findOrFail(0);
    $this->alpha = Team::factory()->create(['name' => 'Alpha Team']);
    $this->beta = Team::factory()->create(['name' => 'Beta Team']);
    $this->alpha->members()->attach($this->user->id, ['role' => 'owner']);
    $this->beta->members()->attach($this->user->id, ['role' => 'owner']);
    // A user of several teams without a saved team gets the team selection page after the login.
    $this->user->forceFill(['current_team_id' => 0])->save();
});

/**
 * The tests call visit() in an own statement: only then the browser plugin starts its server for the test.
 */
function openTeamSwitcher(mixed $loginPage): mixed
{
    $page = $loginPage
        ->fill('email', 'test@example.com')
        ->fill('password', 'password')
        ->click('Login')
        ->assertSee('Dashboard');
    $page->click('[title="Switch team"]:visible');

    return $page;
}

/**
 * @return list<int>
 */
function savedSwitcherOrder(User $user): array
{
    return $user->fresh()->teamsInSwitcherOrder()->modelKeys();
}

it('moves a team up in the switcher with the arrow keys and keeps the order after a reload', function () {
    $page = visit('/login');
    openTeamSwitcher($page);

    $page->keys('[aria-label^="Move Beta Team"]:visible', 'ArrowUp')
        ->wait(1)
        ->assertNoJavaScriptErrors()
        ->screenshot(filename: 'team-switcher-order-keyboard');

    expect(savedSwitcherOrder($this->user))->toBe([0, $this->beta->id, $this->alpha->id]);

    $page->navigate('/')
        ->click('[title="Switch team"]:visible')
        ->assertSeeIn('[data-team-id]:visible >> nth=0', Team::find(0)->name)
        ->assertSeeIn('[data-team-id]:visible >> nth=1', 'Beta Team')
        ->assertSeeIn('[data-team-id]:visible >> nth=2', 'Alpha Team');
});

it('moves a team to the top of the switcher with a drag, and the list stays open', function () {
    $page = visit('/login');
    openTeamSwitcher($page);

    $page->drag('[aria-label^="Move Beta Team"]:visible', '[data-team-id="0"]:visible')
        ->wait(1)
        ->assertNoJavaScriptErrors()
        ->assertVisible('[aria-label^="Move Beta Team"]:visible')
        ->screenshot(filename: 'team-switcher-order-drag');

    expect(savedSwitcherOrder($this->user))->toBe([$this->beta->id, 0, $this->alpha->id]);
});
