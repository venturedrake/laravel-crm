<?php

namespace VentureDrake\LaravelCrm\Tests\Stubs;

/**
 * A team whose name cannot be read once its owner is gone.
 */
class HostTeamNamedAfterOwner extends HostTeam
{
    public function owner()
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function getNameAttribute($value): string
    {
        return $value.' of '.$this->owner->name;
    }
}
