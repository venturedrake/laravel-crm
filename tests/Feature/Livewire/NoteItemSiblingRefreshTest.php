<?php

/*
 * Issue #166. One note can be mounted as up to three crm-note-item components
 * on a record page: the pinned panel, the Notes tab and the Activity tab.
 * Livewire never re-renders a mounted keyed child, so saving one copy left the
 * others showing the old text, and their Edit offered that old text, which a
 * save would then write back over the newer revision. Each copy now listens
 * for changes to its own note, and Edit always starts from the record.
 */

use Livewire\Exceptions\EventHandlerDoesNotExist;
use Livewire\Features\SupportEvents\SupportEvents;
use Livewire\Livewire;
use VentureDrake\LaravelCrm\Livewire\Notes\NoteItem;
use VentureDrake\LaravelCrm\Models\Person;

beforeEach(function () {
    $this->actingAsUserWithPermissions(['view crm notes', 'edit crm notes', 'view crm people']);
    $this->person = Person::create(['first_name' => 'Note Parent']);
    $this->note = $this->person->notes()->create([
        'content' => 'Revision one',
        'noted_at' => '2026-08-08 09:00:00',
        'pinned' => 1,
        'user_created_id' => auth()->id(),
    ]);
    $this->event = 'note-item-changed.'.$this->note->id;
});

/**
 * Save a new revision of the note through its own mounted copy.
 */
function saveRevisionThroughCopy($note, string $content, string $notedAt)
{
    return Livewire::test(NoteItem::class, ['note' => $note])
        ->call('edit')
        ->set('content', $content)
        ->set('noted_at', $notedAt)
        ->call('update');
}

it('tells the other copies of the note when one is saved', function () {
    $copy = saveRevisionThroughCopy($this->note, 'Revision two', '2026-09-09 10:30:00');

    $copy->assertHasNoErrors()
        ->assertDispatched($this->event, origin: $copy->id(), contentChanged: true)
        ->assertDispatched('note-updated')
        ->assertDispatched('activity-logged');
});

it('refreshes a copy that is not being edited', function () {
    $sibling = Livewire::test(NoteItem::class, ['note' => $this->note])
        ->assertSee('Revision one');

    saveRevisionThroughCopy($this->note, 'Revision two', '2026-09-09 10:30:00');

    $sibling->dispatch($this->event)
        ->assertSet('content', 'Revision two')
        ->assertSet('noted_at', '2026-09-09 10:30:00')
        ->assertSet('changedElsewhere', false)
        ->assertSee('Revision two')
        ->assertDontSee('Revision one')
        ->assertSee('10:30 AM on Sep 9, 2026');
});

it('opens the editor with the stored note, not the one it was mounted with', function () {
    $stale = Livewire::test(NoteItem::class, ['note' => $this->note]);

    $this->note->update(['content' => 'Revision two', 'noted_at' => '2026-09-09 10:30:00']);

    $stale->call('edit')
        ->assertSet('editing', true)
        ->assertSet('content', 'Revision two')
        ->assertSet('noted_at', '2026-09-09 10:30:00');
});

it('keeps unsaved text in a copy being edited and warns that the note changed', function () {
    $warning = __('laravel-crm::lang.note_changed_elsewhere');

    $sibling = Livewire::test(NoteItem::class, ['note' => $this->note])
        ->call('edit')
        ->set('content', 'Unsaved draft')
        ->assertDontSee($warning);

    saveRevisionThroughCopy($this->note, 'Revision two', '2026-09-09 10:30:00');

    $sibling->dispatch($this->event)
        ->assertSet('editing', true)
        ->assertSet('content', 'Unsaved draft')
        ->assertSet('changedElsewhere', true)
        ->assertSee($warning);

    // Cancelling shows the latest revision and clears the warning.
    $sibling->call('cancel')
        ->assertSet('editing', false)
        ->assertSet('content', 'Revision two')
        ->assertSet('changedElsewhere', false)
        ->assertSee('Revision two')
        ->assertDontSee($warning);
});

it('clears the warning once the copy being edited is saved', function () {
    $sibling = Livewire::test(NoteItem::class, ['note' => $this->note])
        ->call('edit')
        ->set('content', 'Unsaved draft');

    saveRevisionThroughCopy($this->note, 'Revision two', '2026-09-09 10:30:00');

    $sibling->dispatch($this->event)
        ->assertSet('changedElsewhere', true)
        ->call('update')
        ->assertHasNoErrors()
        ->assertSet('editing', false)
        ->assertSet('changedElsewhere', false)
        ->assertSee('Unsaved draft');

    expect($this->note->fresh()->content)->toBe('Unsaved draft');
});

it('listens only for changes to its own note', function () {
    $other = $this->person->notes()->create(['content' => 'Other note', 'user_created_id' => auth()->id()]);

    $sibling = Livewire::test(NoteItem::class, ['note' => $this->note]);
    $listeners = SupportEvents::getListenerEventNames($sibling->instance());

    // The browser only sends an event to components listening for its name,
    // so copies of other notes never make the round trip.
    expect($listeners)->toContain($this->event)
        ->and($listeners)->not->toContain('note-item-changed.'.$other->id);

    $this->note->update(['content' => 'Revision two']);

    expect(fn () => $sibling->dispatch('note-item-changed.'.$other->id))
        ->toThrow(EventHandlerDoesNotExist::class);
    $sibling->assertSet('content', 'Revision one');
});

it('ignores its own change coming back', function () {
    $copy = Livewire::test(NoteItem::class, ['note' => $this->note])
        ->call('edit')
        ->set('content', 'Unsaved draft');

    $copy->dispatch($this->event, origin: $copy->id())
        ->assertSet('content', 'Unsaved draft')
        ->assertSet('changedElsewhere', false);
});

it('flips the pin menu on the other copies when the note is pinned or unpinned', function () {
    $sibling = Livewire::test(NoteItem::class, ['note' => $this->note])
        ->assertSee('Unpin this note');

    $copy = Livewire::test(NoteItem::class, ['note' => $this->note])->call('unpin');
    $copy->assertDispatched($this->event, origin: $copy->id(), contentChanged: false)
        ->assertDispatched('note-updated-pin');

    $sibling->dispatch($this->event, contentChanged: false)
        ->assertSee('Pin this note')
        ->assertDontSee('Unpin this note');

    $copy = Livewire::test(NoteItem::class, ['note' => $this->note])->call('pin');
    $copy->assertDispatched($this->event, origin: $copy->id(), contentChanged: false);

    $sibling->dispatch($this->event, contentChanged: false)
        ->assertSee('Unpin this note');
});

it('does not warn a copy being edited when the note is only pinned or unpinned', function () {
    $warning = __('laravel-crm::lang.note_changed_elsewhere');

    $sibling = Livewire::test(NoteItem::class, ['note' => $this->note])
        ->call('edit')
        ->set('content', 'Unsaved draft');

    $copy = Livewire::test(NoteItem::class, ['note' => $this->note])->call('unpin');
    $copy->assertDispatched($this->event, contentChanged: false);

    // Saving writes only the content and noted-at time, so it cannot undo the unpin.
    $sibling->dispatch($this->event, contentChanged: false)
        ->assertSet('editing', true)
        ->assertSet('content', 'Unsaved draft')
        ->assertSet('changedElsewhere', false)
        ->assertDontSee($warning)
        ->assertSee('Pin this note')
        ->assertDontSee('Unpin this note');
});

it('does not warn the other copies when a save leaves the note unchanged', function () {
    $warning = __('laravel-crm::lang.note_changed_elsewhere');

    $sibling = Livewire::test(NoteItem::class, ['note' => $this->note])
        ->call('edit')
        ->set('content', 'Unsaved draft');

    $copy = saveRevisionThroughCopy($this->note, 'Revision one', '2026-08-08 09:00:00');
    $copy->assertHasNoErrors()
        ->assertDispatched($this->event, contentChanged: false);

    $sibling->dispatch($this->event, contentChanged: false)
        ->assertSet('content', 'Unsaved draft')
        ->assertSet('changedElsewhere', false)
        ->assertDontSee($warning);
});

it('warns a copy being edited when only the noted-at time changed', function () {
    $sibling = Livewire::test(NoteItem::class, ['note' => $this->note])
        ->call('edit')
        ->set('content', 'Unsaved draft');

    $copy = saveRevisionThroughCopy($this->note, 'Revision one', '2026-09-09 10:30:00');
    $copy->assertDispatched($this->event, contentChanged: true);

    $sibling->dispatch($this->event, contentChanged: true)
        ->assertSet('changedElsewhere', true);
});
