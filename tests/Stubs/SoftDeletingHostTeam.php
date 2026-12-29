<?php

namespace VentureDrake\LaravelCrm\Tests\Stubs;

use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * A team model that is ahead of its table: the tests' teams have no deleted_at.
 */
class SoftDeletingHostTeam extends HostTeam
{
    use SoftDeletes;
}
