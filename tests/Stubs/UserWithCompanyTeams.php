<?php

namespace VentureDrake\LaravelCrm\Tests\Stubs;

class UserWithCompanyTeams extends User
{
    /** Fails on a user without a company, such as a new one. */
    public function ownedTeams()
    {
        return $this->company->teams();
    }
}
