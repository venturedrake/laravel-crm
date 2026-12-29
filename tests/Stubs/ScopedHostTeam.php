<?php

namespace VentureDrake\LaravelCrm\Tests\Stubs;

/**
 * A team model that only shows the signed-in user's own teams.
 */
class ScopedHostTeam extends HostTeam
{
    protected static function booted(): void
    {
        static::addGlobalScope('own', fn ($query) => $query->where('user_id', auth()->id()));
    }
}
