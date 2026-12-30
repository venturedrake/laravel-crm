<?php

namespace VentureDrake\LaravelCrm\Events;

use Illuminate\Foundation\Events\Dispatchable;

/**
 * The CRM has moved a team's users from one role to another, for a host that
 * stores role ids of its own, such as in team_user.
 *
 * Fired when a team customises a shared role ($fromRoleId is the shared role,
 * which other teams still use), when it saves its copy while some of its users
 * still hold the shared role, when it goes back to the shared role, and by
 * laravelcrm:consolidate-roles.
 *
 * Fired inside the transaction and before the old role is deleted, so change
 * only rows of $teamId, and do it here rather than on a queue. An exception
 * undoes the whole change for that team.
 */
class RoleReplaced
{
    use Dispatchable;

    public function __construct(
        public int|string $fromRoleId,
        public int|string $toRoleId,
        public int|string $teamId,
    ) {}
}
