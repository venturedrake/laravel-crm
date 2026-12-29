<?php

namespace VentureDrake\LaravelCrm\Tests\Stubs;

use Illuminate\Database\Eloquent\Collection;
use RuntimeException;
use Spatie\Permission\PermissionRegistrar;

/**
 * Fails when Spatie loads every permission with every role of every team.
 */
class PermissionRegistrarWithoutFullLoad extends PermissionRegistrar
{
    protected function getPermissionsWithRoles(): Collection
    {
        throw new RuntimeException('Every permission was loaded with all of its roles.');
    }
}
