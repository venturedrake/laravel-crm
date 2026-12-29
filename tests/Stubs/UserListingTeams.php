<?php

namespace VentureDrake\LaravelCrm\Tests\Stubs;

class UserListingTeams extends User
{
    /** Not a relation. */
    public function ownedTeams()
    {
        return HostTeam::where('user_id', $this->id)->get();
    }
}
