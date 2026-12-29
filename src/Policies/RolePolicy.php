<?php

namespace VentureDrake\LaravelCrm\Policies;

use App\User;
use Illuminate\Auth\Access\HandlesAuthorization;
use VentureDrake\LaravelCrm\Models\Role;

class RolePolicy
{
    use HandlesAuthorization;

    /**
     * Determine whether the user can view any roles.
     *
     * @return mixed
     */
    public function viewAny(User $user)
    {
        if ($user->hasPermissionTo('view crm roles')) {
            return true;
        }
    }

    /**
     * Determine whether the user can view the role.
     *
     * @param  \App\Role  $role
     * @return mixed
     */
    public function view(User $user, Role $role)
    {
        if ($user->hasPermissionTo('view crm roles') && $this->usedByTeam($user, $role)) {
            return true;
        }
    }

    /**
     * Determine whether the user can create roles.
     *
     * @return mixed
     */
    public function create(User $user)
    {
        if ($user->hasPermissionTo('create crm roles')) {
            return true;
        }
    }

    /**
     * Determine whether the user can update the role.
     *
     * @param  \App\Role  $role
     * @return mixed
     */
    public function update(User $user, Role $role)
    {
        if ($user->hasPermissionTo('edit crm roles') && $this->usedByTeam($user, $role) && (! config('laravel-crm.teams') || $role->isEditable())) {
            return true;
        }
    }

    /**
     * Determine whether the user can delete the role.
     *
     * @param  \App\Role  $role
     * @return mixed
     */
    public function delete(User $user, Role $role)
    {
        if ($user->hasPermissionTo('delete crm roles') && $this->usedByTeam($user, $role) && (! config('laravel-crm.teams') || $role->isDeletable())) {
            return true;
        }
    }

    /**
     * Determine whether the user can restore the role.
     *
     * @param  \App\Role  $role
     * @return mixed
     */
    public function restore(User $user, Role $role)
    {
        if ($user->hasPermissionTo('delete crm roles') && $this->usedByTeam($user, $role)) {
            return true;
        }
    }

    /**
     * Determine whether the user can permanently delete the role.
     *
     * @param  \App\Role  $role
     * @return mixed
     */
    public function forceDelete(User $user, Role $role)
    {
        return false;
    }

    /**
     * With teams on, whether the role is one of the user's current team: its
     * own, or a shared one it has not customised.
     */
    protected function usedByTeam(User $user, Role $role): bool
    {
        return ! config('laravel-crm.teams') || $role->isUsedByTeam($user->currentTeam?->id);
    }
}
