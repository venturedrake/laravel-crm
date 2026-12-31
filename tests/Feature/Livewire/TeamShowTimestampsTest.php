<?php

/*
 * Issue #181. The team page labelled both of its timestamps "Created", so a
 * renamed team seemed to have two creation dates. The view is rendered for
 * real here: TeamAuthorizationTest stubs render(), so it cannot see the labels.
 */

use Livewire\Livewire;
use VentureDrake\LaravelCrm\Livewire\Teams\TeamEdit;
use VentureDrake\LaravelCrm\Livewire\Teams\TeamShow;
use VentureDrake\LaravelCrm\Models\Team;

class TimestampsTeamEdit extends TeamEdit
{
    public function render()
    {
        return '<div></div>';
    }
}

it('labels the creation time as Created and the update time as Updated', function () {
    $this->freezeSecond();
    $this->actingAsUserWithPermissions(['view crm teams', 'edit crm teams']);

    $team = Team::create(['name' => 'Original name', 'user_id' => auth()->id()]);

    $this->travel(7)->seconds();

    Livewire::test(TimestampsTeamEdit::class, ['team' => $team])
        ->set('name', 'Renamed team')
        ->call('save')
        ->assertHasNoErrors();

    $assertTimestamps = function (string $created, string $updated) use ($team) {
        $html = Livewire::test(TeamShow::class, ['team' => $team->fresh()])
            ->assertSee('Renamed team')
            ->assertSeeHtmlInOrder([
                '<strong>Created</strong>',
                "<span>{$created}</span>",
                '<strong>Updated</strong>',
                "<span>{$updated}</span>",
            ])
            ->html();

        expect(substr_count($html, '<strong>Created</strong>'))->toBe(1)
            ->and(substr_count($html, '<strong>Updated</strong>'))->toBe(1);
    };

    $assertTimestamps('7 seconds ago', '0 seconds ago');

    // A later page load keeps the labels with the right times.
    $this->travel(5)->seconds();

    $assertTimestamps('12 seconds ago', '5 seconds ago');
});
