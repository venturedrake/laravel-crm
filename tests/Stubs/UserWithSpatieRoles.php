<?php

namespace VentureDrake\LaravelCrm\Tests\Stubs;

use Spatie\Permission\Traits\HasRoles;
use VentureDrake\LaravelCrm\Traits\HasCrmAccess;
use VentureDrake\LaravelCrm\Traits\HasCrmTeams;

/**
 * A user as laravelcrm:install leaves it: Spatie's own roles and permissions,
 * which replace the stand-ins of the User stub. A member of every team.
 */
class UserWithSpatieRoles extends User
{
    use HasCrmAccess;
    use HasCrmTeams;
    use HasRoles;

    protected $guard_name = 'web';

    public function getCurrentTeamAttribute()
    {
        if (! array_key_exists('currentTeam', $this->relations)) {
            $this->setRelation('currentTeam', HostTeam::find($this->attributes['current_team_id'] ?? null));
        }

        return $this->relations['currentTeam'];
    }

    public function allTeams()
    {
        return HostTeam::all();
    }
}
