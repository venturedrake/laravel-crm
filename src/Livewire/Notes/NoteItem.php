<?php

namespace VentureDrake\LaravelCrm\Livewire\Notes;

use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Livewire\Attributes\On;
use Livewire\Component;
use Mary\Traits\Toast;
use VentureDrake\LaravelCrm\Models\Note;

class NoteItem extends Component
{
    use AuthorizesRequests, Toast;

    public Note $note;

    public bool $related = false;

    public bool $editing = false;

    public string $content = '';

    public ?string $noted_at = null;

    /**
     * Another copy of this note on the page was saved while this one was being edited.
     */
    public bool $changedElsewhere = false;

    public function mount(Note $note, bool $related = false): void
    {
        $this->note = $note;
        $this->related = $related;

        $this->hydrateFromRecord();
    }

    /**
     * Fill the form fields from the stored record.
     *
     * Livewire re-queries $note on every request, but the form fields are set once and
     * then kept, so they go stale when another copy of the note on the page is saved.
     * edit() therefore always starts from the record, and refreshFromRecord() reloads a
     * copy that is not being edited. Cancelling restores from the record rather than
     * from a snapshot taken in edit(): edit() and cancel() are separate requests, so a
     * snapshot would have to survive the round trip on a public property. Reading the
     * record back is both cheaper and correct when someone else has edited it in the
     * meantime.
     */
    private function hydrateFromRecord(): void
    {
        $this->content = $this->note->content ?? '';
        $this->noted_at = $this->note->noted_at?->toDateTimeString();
    }

    public function edit(): void
    {
        $this->hydrateFromRecord();
        $this->changedElsewhere = false;
        $this->editing = true;
    }

    public function cancel(): void
    {
        $this->hydrateFromRecord();
        $this->changedElsewhere = false;
        $this->editing = false;
    }

    /**
     * One note can be mounted several times on a record page (pinned panel, Notes tab,
     * Activity tab). Livewire never re-renders a mounted keyed child when its parent
     * re-renders, so each copy listens for changes to its own note and refreshes itself.
     */
    #[On('note-item-changed.{note.id}')]
    public function refreshFromRecord(?string $origin = null, bool $contentChanged = true): void
    {
        // The copy that made the change is already up to date.
        if ($origin === $this->getId()) {
            $this->skipRender();

            return;
        }

        // Keep the user's unsaved work. Warn only when the fields being edited changed:
        // a pin or unpin re-renders the menu, but saving would not undo it.
        if ($this->editing) {
            if ($contentChanged) {
                $this->changedElsewhere = true;
            }

            return;
        }

        $this->hydrateFromRecord();
    }

    /**
     * @param  bool  $contentChanged  Whether the stored content or noted-at time changed,
     *                                which an open editor on another copy would overwrite.
     */
    private function broadcastChange(bool $contentChanged): void
    {
        $this->dispatch(
            'note-item-changed.'.$this->note->id,
            origin: $this->getId(),
            contentChanged: $contentChanged,
        );
    }

    public function update(): void
    {
        $this->authorize('update', $this->note);

        $this->validate([
            'content' => 'required',
        ]);

        $this->note->update([
            'content' => $this->content,
            'noted_at' => $this->noted_at,
        ]);

        $this->dispatch('note-updated');
        $this->dispatch('activity-logged');
        $this->broadcastChange($this->note->wasChanged(['content', 'noted_at']));

        $this->success(
            ucfirst(trans('laravel-crm::lang.note_updated'))
        );

        $this->changedElsewhere = false;
        $this->editing = false;
    }

    public function pin(): void
    {
        $this->authorize('update', $this->note);

        $this->note->update(['pinned' => 1]);

        $this->success(
            ucfirst(trans('laravel-crm::lang.note_pinned'))
        );

        $this->dispatch('note-updated-pin');
        $this->broadcastChange(contentChanged: false);
    }

    public function unpin(): void
    {
        $this->authorize('update', $this->note);

        $this->note->update(['pinned' => 0]);

        $this->success(
            ucfirst(trans('laravel-crm::lang.note_unpinned'))
        );

        $this->dispatch('note-updated-pin');
        $this->broadcastChange(contentChanged: false);
    }

    public function delete(): void
    {
        $this->authorize('delete', $this->note);

        $this->note->delete();

        $this->success(ucfirst(trans('laravel-crm::lang.note_deleted')));

        $this->dispatch('note-updated');
        $this->dispatch('activity-logged');
    }

    public function render()
    {
        return view('laravel-crm::livewire.notes.note-item');
    }
}
