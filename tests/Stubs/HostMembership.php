<?php

namespace VentureDrake\LaravelCrm\Tests\Stubs;

use Illuminate\Database\Eloquent\Model;

/**
 * A user's membership of a team, in a host that calls those the user's teams.
 */
class HostMembership extends Model
{
    protected $table = 'memberships';

    protected $guarded = [];
}
