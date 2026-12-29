<?php

namespace VentureDrake\LaravelCrm\Tests\Stubs;

/**
 * A team model with a create() of its own, as a host may have to add a
 * membership or a slug.
 */
class HostTeamWithOwnCreate extends HostTeam
{
    public static function create(array $attributes = [])
    {
        return static::query()->create(['name' => $attributes['name'].' Ltd'] + $attributes);
    }
}
