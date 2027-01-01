<?php

namespace VentureDrake\LaravelCrm\Traits;

use Illuminate\Database\Eloquent\Relations\MorphOne;
use Illuminate\Database\Query\Builder;
use VentureDrake\LaravelCrm\Models\Address;
use VentureDrake\LaravelCrm\Models\Email;
use VentureDrake\LaravelCrm\Models\Phone;

/**
 * Eager-loadable counterparts to getPrimaryEmail()/getPrimaryPhone()/
 * getPrimaryAddress().
 *
 * Those three are plain methods that build a fresh query every call, so `with()`
 * cannot reach them and an index page pays one query per row per detail — 50 of
 * the 125 row queries on /people came from the email and phone columns alone.
 *
 * The morphOne relations below express the same rule and can be eager loaded.
 * The getters keep their signatures but prefer the loaded relation when the
 * calling query loaded it, so every existing caller — show pages, PDF
 * templates, services — gets the saving without being touched.
 */
trait HasPrimaryContactDetails
{
    /**
     * The email flagged primary, or the contact's only email when none is.
     * Several emails with no primary resolve to none rather than to a guess.
     */
    public function primaryEmail(): MorphOne
    {
        $table = (new Email)->getTable();

        return $this->morphOne(Email::class, 'emailable')->where(fn ($query) => $query
            ->where('primary', 1)
            ->orWhereNotExists(fn (Builder $query) => $query
                ->from($table, 'other_emails')
                ->whereColumn('other_emails.emailable_type', $table.'.emailable_type')
                ->whereColumn('other_emails.emailable_id', $table.'.emailable_id')
                ->whereColumn('other_emails.id', '!=', $table.'.id')
                ->whereNull('other_emails.deleted_at')));
    }

    public function primaryPhone(): MorphOne
    {
        return $this->morphOne(Phone::class, 'phoneable')->where('primary', 1);
    }

    public function primaryAddress(): MorphOne
    {
        return $this->morphOne(Address::class, 'addressable')->where('primary', 1);
    }

    public function getPrimaryEmail()
    {
        return $this->primaryContactDetail('primaryEmail');
    }

    public function getPrimaryPhone()
    {
        return $this->primaryContactDetail('primaryPhone');
    }

    public function getPrimaryAddress()
    {
        return $this->primaryContactDetail('primaryAddress');
    }

    /**
     * The primary record for a detail, off the eager-loaded relation when one
     * is there and out of the database when it isn't.
     *
     * relationLoaded() rather than a null check, because "loaded and empty" is
     * a real answer — a contact with no primary email should not fall through
     * to a query that will return the same null.
     *
     * @param  string  $relation  the morphOne on this model, e.g. primaryEmail
     */
    protected function primaryContactDetail(string $relation)
    {
        if ($this->relationLoaded($relation)) {
            return $this->getRelation($relation);
        }

        return $this->{$relation}()->first();
    }
}
