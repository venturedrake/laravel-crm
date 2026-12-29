<?php

namespace VentureDrake\LaravelCrm\Tests\Stubs;

class UserOwningHostTeams extends User
{
    public function ownedTeams()
    {
        return $this->hasMany(HostTeam::class, 'user_id');
    }
}
