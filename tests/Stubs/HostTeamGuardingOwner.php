<?php

namespace VentureDrake\LaravelCrm\Tests\Stubs;

/**
 * A team model that leaves its owner column out of $fillable.
 */
class HostTeamGuardingOwner extends HostTeam
{
    protected $guarded = ['*'];

    protected $fillable = ['name'];
}
