<?php

namespace VentureDrake\LaravelCrm\Models;

use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Spatie\Permission\Models\Role as SpatieRole;
use Spatie\Permission\PermissionRegistrar;
use VentureDrake\LaravelCrm\Support\CrmSchema;
use VentureDrake\LaravelCrm\Support\SharedRoles;

/**
 * With teams on, the default roles are shared: one row each, with no team_id.
 * A team has a copy only of a role it has customised, and that copy is used
 * instead of the shared role. Look a role up by name with resolveForTeam(), and
 * list a team's roles with visibleToTeam().
 */
class Role extends SpatieRole
{
    /**
     * The CRM role a name stands for in a team: its own, or else the shared one.
     *
     * Null when the CRM has teams and Spatie does not. An assignment has no team
     * then, so the role would count in every team.
     */
    public static function resolveForTeam(string $name, int|string|null $teamId, ?string $guard = null): ?static
    {
        $teams = config('laravel-crm.teams');

        if ($teams && ! SharedRoles::enabled()) {
            return null;
        }

        return static::crm()
            ->where('name', $name)
            ->when($guard !== null, fn ($query) => $query->where('guard_name', $guard))
            ->when(config('permission.teams'), fn ($query) => $query->where(fn ($query) => $query
                ->whereNull('team_id')
                ->when($teams && $teamId !== null, fn ($query) => $query->orWhere('team_id', $teamId))))
            ->orderBy('id')
            ->get()
            // MySQL also matches "owner", which no Owner check does.
            ->filter(fn (self $role) => $role->name === $name)
            ->sortBy(fn (self $role) => $role->team_id === null)
            ->first();
    }

    /**
     * The id a form means by a role id. With teams on, a form may still hold the
     * id of a shared role that the team has customised since it was opened: the
     * team's copy is meant then.
     */
    public static function idForTeam(mixed $id): mixed
    {
        $role = config('laravel-crm.teams') && is_scalar($id) && $id !== '' ? static::crm()->find($id) : null;

        return $role ? $role->versionFor(auth()->user()?->currentTeam?->id)->getKey() : $id;
    }

    /**
     * Null also where the roles table has no team_id, because Spatie's teams
     * have never been on. An application may forbid reading a missing attribute.
     */
    public function getTeamIdAttribute(mixed $value): mixed
    {
        return $value;
    }

    /**
     * Whether this is a default role that all teams use.
     */
    public function isShared(): bool
    {
        return config('laravel-crm.teams') && $this->crm_role && $this->team_id === null;
    }

    /**
     * The shared role that this team's role is a customised copy of.
     */
    public function sharedVersion(): ?static
    {
        return config('laravel-crm.teams') && $this->team_id !== null
            ? static::resolveForTeam($this->name, null, $this->guard_name)
            : null;
    }

    public function isCustomised(): bool
    {
        return $this->sharedVersion() !== null;
    }

    /**
     * The role a team uses for this one: its copy, when this is a shared role
     * that it has customised.
     */
    public function versionFor(int|string|null $teamId): static
    {
        return $this->isShared()
            ? static::resolveForTeam($this->name, $teamId, $this->guard_name) ?? $this
            : $this;
    }

    /**
     * Whether a team uses this role: it is the team's own, or a shared one that
     * the team has no copy of. Never without a team.
     */
    public function isUsedByTeam(int|string|null $teamId): bool
    {
        if ($teamId === null || ! $this->crm_role) {
            return false;
        }

        return $this->team_id === null
            ? static::crm()->visibleToTeam($teamId)->whereKey($this->getKey())->exists()
            : (string) $this->team_id === (string) $teamId;
    }

    /**
     * Whether the CRM lets anyone change this role. With teams on, that is every
     * role but Owner: a change to a shared role is made to a copy of the team's.
     */
    public function isEditable(): bool
    {
        return ! in_array($this->name, config('laravel-crm.teams') ? ['Owner'] : ['Owner', 'Admin'], true);
    }

    /**
     * Whether the CRM lets anyone delete this role. With teams on a shared role
     * belongs to every team, and deleting a team's copy of one is a reset.
     */
    public function isDeletable(): bool
    {
        return $this->isEditable() && ! $this->isShared();
    }

    /**
     * The users who hold this role. For a CRM role with teams on, only those of
     * its team, or of the current team for a shared role. Spatie returns every
     * team's, and still does for the application's own roles.
     *
     * Spatie turns its teams off while it deletes a role, so that still detaches
     * all of them.
     */
    public function users(): BelongsToMany
    {
        $users = parent::users();
        $registrar = app(PermissionRegistrar::class);

        if (! config('laravel-crm.teams') || ! $registrar->teams) {
            return $users;
        }

        $current = $registrar->getPermissionsTeamId();

        if ($this->exists && array_key_exists('crm_role', $this->attributes) && (! $this->crm_role || array_key_exists('team_id', $this->attributes))) {
            return $this->crm_role ? $users->wherePivot($registrar->teamsKey, $this->team_id ?? $current) : $users;
        }

        // Eager loading and withCount() ask once for many roles, of every kind,
        // on a model that is none of them. So the role's team is read in the query.
        $roles = $this->getTable();
        $pivotRole = $users->qualifyPivotColumn($registrar->pivotRole);
        $pivotTeam = $users->qualifyPivotColumn($registrar->teamsKey);

        return $users->where(fn ($query) => $query
            ->whereNotIn($pivotRole, static::crm()->select($roles.'.'.$this->getKeyName()))
            ->orWhereIn($pivotRole, static::crm()->select($roles.'.'.$this->getKeyName())->where(fn ($query) => $query
                ->whereColumn($roles.'.team_id', $pivotTeam)
                ->orWhere(fn ($query) => $query->whereNull($roles.'.team_id')->where($pivotTeam, $current)))));
    }

    public function scopeCrm($query)
    {
        return $query->where('crm_role', 1);
    }

    public function scopeCrmNotOwner($query)
    {
        return $query->where('crm_role', 1)->where('name', '<>', 'Owner');
    }

    /**
     * The roles a team uses: its own, and the shared ones it has no copy of.
     *
     * All of them when no role can belong to a team, because Spatie's teams have
     * never been on.
     */
    public function scopeVisibleToTeam($query, int|string|null $teamId)
    {
        $roles = $this->getTable();

        if (! CrmSchema::hasColumns($roles, ['team_id'])) {
            return $query;
        }

        $customised = $teamId === null ? [] : SharedRoles::customisedBy($teamId);

        return $query->where(fn ($query) => $query
            ->when($teamId !== null, fn ($query) => $query->where($roles.'.team_id', $teamId))
            ->orWhere(fn ($query) => $query
                ->whereNull($roles.'.team_id')
                ->whereNotIn($roles.'.id', $customised)));
    }

    /**
     * CRM roles the current caller is allowed to hand out.
     *
     * Deliberately NOT `crmNotOwner()` -- excluding Owner here would break
     * legitimate ownership transfer. Use assignableBy() for anything driven by
     * user input; this scope is the team/crm_role filter only.
     *
     * None when the CRM has teams and roles cannot belong to one: as in
     * resolveForTeam(), a role given now would count in every team.
     */
    public function scopeAssignable($query)
    {
        return $query->crm()->when(
            config('laravel-crm.teams'),
            fn ($query) => CrmSchema::hasColumns($this->getTable(), ['team_id'])
                ? $query->visibleToTeam(auth()->user()?->currentTeam?->id)
                : $query->whereKey([])
        );
    }

    /**
     * CRM roles $user is entitled to hand out.
     *
     * assignable() keeps Owner in the set so ownership transfer stays possible;
     * this scope removes it for everyone except an existing Owner. Every site
     * that turns user input into a role assignment must go through here -- the
     * role dropdowns, the AssignableRole validation rule and UserInvite -- so
     * the options offered and the values accepted can never diverge.
     *
     * A null caller (console, queue, unauthenticated) is treated as not an
     * Owner, so the escalation-sensitive role is excluded by default.
     *
     * @param  mixed  $user  defaults to the authenticated caller
     */
    public function scopeAssignableBy($query, $user = null)
    {
        $user = func_num_args() > 1 ? $user : auth()->user();

        return $query->assignable()->unless(
            (bool) $user?->hasRole('Owner'),
            fn ($query) => $query->where('name', '<>', 'Owner')
        );
    }
}
