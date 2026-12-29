<?php

namespace VentureDrake\LaravelCrm\Support;

use Illuminate\Support\Facades\DB;
use Spatie\Permission\PermissionRegistrar;

/**
 * Which of the CRM's permissions have been handed out.
 */
class CrmPermissions
{
    /**
     * The permissions that a global CRM role holds, to be read before a seed.
     *
     * Any other CRM permission is still to be given to the roles that hold it
     * by default: a release has just added it, or a failed update created it
     * and never granted it. Owner holds every CRM permission after a successful
     * update, so one that nobody holds was not taken away.
     *
     * Releases 0.12.2 to 0.14.1 created the invoice permissions but gave them
     * to Owner and Admin only. A database last seeded by one of those, which is
     * one that does not have the delivery permissions of 0.15.0, counts them as
     * not handed out. No other permission was given to more roles later on.
     *
     * @return list<int>
     */
    public static function granted(): array
    {
        $tables = config('permission.table_names');

        if (! $tables || ! CrmSchema::hasColumns($tables['roles'], ['crm_role'])) {
            return [];
        }

        // Spatie lets the host rename both columns.
        $registrar = app(PermissionRegistrar::class);
        $roleKey = $tables['role_has_permissions'].'.'.$registrar->pivotRole;
        $permissionKey = $tables['role_has_permissions'].'.'.$registrar->pivotPermission;

        return DB::table($tables['role_has_permissions'])
            ->join($tables['roles'], $tables['roles'].'.id', '=', $roleKey)
            ->where($tables['roles'].'.crm_role', 1)
            ->when(config('permission.teams'), fn ($query) => $query->whereNull($tables['roles'].'.team_id'))
            ->when(
                ! DB::table($tables['permissions'])->where('name', 'view crm deliveries')->exists(),
                fn ($query) => $query->whereNotIn(
                    $permissionKey,
                    DB::table($tables['permissions'])->where('name', 'like', '% crm invoices')->select('id')
                )
            )
            ->distinct()
            ->pluck($permissionKey)
            ->all();
    }
}
