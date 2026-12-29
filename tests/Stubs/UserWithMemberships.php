<?php

namespace VentureDrake\LaravelCrm\Tests\Stubs;

/**
 * A user whose ownedTeams() is not a relation to the tenant model.
 */
class UserWithMemberships extends User
{
    public function currentTeam()
    {
        return $this->belongsTo(HostTeam::class, 'current_team_id');
    }

    public function ownedTeams()
    {
        return $this->hasMany(HostMembership::class, 'user_id');
    }
}
