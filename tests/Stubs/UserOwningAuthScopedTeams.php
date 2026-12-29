<?php

namespace VentureDrake\LaravelCrm\Tests\Stubs;

class UserOwningAuthScopedTeams extends User
{
    public function ownedTeams()
    {
        return $this->hasMany(AuthScopedHostTeam::class, 'user_id');
    }
}
