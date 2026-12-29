<?php

namespace VentureDrake\LaravelCrm\Tests\Stubs;

use Illuminate\Database\Eloquent\Model;

/**
 * A host application's own Team model, under neither App\Models\Team nor App\Team.
 */
class HostTeam extends Model
{
    protected $table = 'teams';

    protected $guarded = [];
}
