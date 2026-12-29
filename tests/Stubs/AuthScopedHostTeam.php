<?php

namespace VentureDrake\LaravelCrm\Tests\Stubs;

/**
 * A team model that decides when it boots whether it needs its scope.
 */
class AuthScopedHostTeam extends HostTeam
{
    protected static function booted(): void
    {
        if (auth()->check()) {
            static::addGlobalScope('own', fn ($query) => $query->where('user_id', auth()->id()));
        }
    }
}
