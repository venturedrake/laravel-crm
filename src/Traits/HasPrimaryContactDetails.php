<?php

namespace VentureDrake\LaravelCrm\Traits;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\MorphOne;
use Illuminate\Database\Query\Builder as QueryBuilder;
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
 * The morphOne relations below can be eager loaded. The getters keep their
 * signatures but prefer the loaded relation when the calling query loaded it,
 * so every existing caller — show pages, PDF templates, services — gets the
 * saving without being touched.
 *
 * An email or phone is the primary one if it is flagged so, or if it is the
 * only one: nothing makes a user tick Primary, and a contact's sole address is
 * not ambiguous (#187). With several and no flag there is no primary. An
 * address is primary only if it is flagged.
 */
trait HasPrimaryContactDetails
{
    public function primaryEmail(): MorphOne
    {
        return $this->primaryOrOnly($this->morphOne(Email::class, 'emailable'), 'address');
    }

    public function primaryPhone(): MorphOne
    {
        return $this->primaryOrOnly($this->morphOne(Phone::class, 'phoneable'), 'number');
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

    /**
     * Limit a relation to the row flagged primary, or else the contact's only
     * row.
     *
     * Blank rows never count, on either side: clearing a detail on the edit
     * form leaves an empty row behind. They can be told apart in SQL with
     * encrypt_db_fields on too, because a blank value is stored as it is.
     *
     * @param  string  $value  the column holding the detail, e.g. address
     */
    private function primaryOrOnly(MorphOne $relation, string $value): MorphOne
    {
        $table = $relation->getRelated()->getTable();
        $type = $relation->getMorphType();
        $id = $relation->getForeignKeyName();

        return $relation
            ->whereNotNull($table.'.'.$value)
            ->where($table.'.'.$value, '!=', '')
            ->where(fn (Builder $query) => $query
                ->where($table.'.primary', 1)
                ->orWhereNotExists(fn (QueryBuilder $others) => $others
                    ->selectRaw('1')
                    ->from($table.' as others')
                    ->whereColumn('others.'.$type, $table.'.'.$type)
                    ->whereColumn('others.'.$id, $table.'.'.$id)
                    ->whereColumn('others.id', '!=', $table.'.id')
                    ->whereNull('others.deleted_at')
                    ->whereNotNull('others.'.$value)
                    ->where('others.'.$value, '!=', '')));
    }
}
