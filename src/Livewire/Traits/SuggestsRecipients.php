<?php

namespace VentureDrake\LaravelCrm\Livewire\Traits;

use Livewire\Attributes\Computed;
use VentureDrake\LaravelCrm\Models\Person;

/**
 * The addresses a Send drawer offers under its To field when the contact has
 * several and none is marked primary, so there is nothing to pre-fill it with.
 */
trait SuggestsRecipients
{
    abstract protected function recipientPerson(): ?Person;

    /**
     * @return list<string>
     */
    #[Computed]
    public function recipientSuggestions(): array
    {
        $person = $this->recipientPerson();

        if (! $person || $person->getPrimaryEmail()) {
            return [];
        }

        return $person->emails->pluck('address')->filter()->unique()->values()->all();
    }
}
