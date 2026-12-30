<?php

namespace VentureDrake\LaravelCrm\Services;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Spatie\Permission\Guard;
use Spatie\Permission\PermissionRegistrar;
use VentureDrake\LaravelCrm\Exceptions\RoleStillReferenced;
use VentureDrake\LaravelCrm\Models\Permission;
use VentureDrake\LaravelCrm\Models\Role;
use VentureDrake\LaravelCrm\Support\SharedRoles;

/**
 * Creates, changes and deletes CRM roles for the signed-in user.
 *
 * With teams on, the default roles are shared by all teams. Changing one gives
 * the team a copy of its own, and deleting that copy puts the team back on the
 * shared role. Authorise with RolePolicy first; what is refused here throws a
 * ValidationException.
 */
class RoleService
{
    /**
     * @param  array{name: string, description: ?string, permissions: array<int|string>}  $data
     */
    public function create(array $data): Role
    {
        if (! config('laravel-crm.teams')) {
            $names = $this->permissionNames($data['permissions']);

            $this->forgetCache();

            $role = Role::create([
                'name' => $data['name'],
                'description' => $data['description'],
                'crm_role' => 1,
            ]);

            return $role->syncPermissions($names);
        }

        $teamId = $this->teamId();
        $guard = $this->guard();

        $role = DB::transaction(function () use ($data, $teamId, $guard) {
            $this->checkName($data['name'], $teamId);
            $permissions = $this->permissionsToSave($data['permissions'], $guard);

            // Not Role::create(), which looks for the name in the team that
            // Spatie is set to.
            $role = Role::query()->create([
                'name' => $data['name'],
                'guard_name' => $guard,
                'description' => $data['description'],
                'crm_role' => 1,
                'team_id' => $teamId,
            ]);
            $role->permissions()->sync($permissions);

            return $role;
        });

        $this->forgetCache();

        return $role;
    }

    /**
     * Returns the role that has the changes, which is a new one when the team
     * has customised a shared role.
     *
     * @param  array{name: string, description: ?string, permissions: array<int|string>}  $data
     */
    public function update(Role $role, array $data): Role
    {
        if (! config('laravel-crm.teams')) {
            if (! $role->isEditable() || $role->users->count() > 0) {
                $this->refuse('role', 'role_cant_be_updated');
            }

            $names = $this->permissionNames($data['permissions']);

            $this->forgetCache();

            $role->update(['name' => $data['name'], 'description' => $data['description']]);

            return $role->syncPermissions($names);
        }

        $teamId = $this->teamId();

        $role = DB::transaction(function () use ($role, $data, $teamId) {
            // Two people of the team may be customising it at once. The second
            // waits here, and then changes the copy that the first has made.
            $locked = Role::query()->whereKey($role->getKey())->lockForUpdate()->first();
            $role = $locked?->isShared() ? Role::resolveForTeam($locked->name, $teamId, $locked->guard_name) : $locked;

            if (! $role?->isEditable() || ($role->team_id !== null && (string) $role->team_id !== (string) $teamId)) {
                $this->refuse('role', 'role_cant_be_updated');
            }

            $shared = $role->sharedVersion();

            if ($data['name'] !== $role->name) {
                $this->checkName($data['name'], $teamId, $role);

                // Under another name it no longer stands in for the shared role,
                // which the team then sees and can give out again.
                if ($shared) {
                    $this->checkHeldByCaller($this->heldBy($shared)->diff($this->heldBy($role)), 'name', 'role_rename_not_held');
                }
            }

            $permissions = $this->permissionsToSave($data['permissions'], $role->guard_name, $role);

            $role->fill(['name' => $data['name'], 'description' => $data['description'] ?: null]);

            if ($role->isShared()) {
                // Saved without a change, it stays shared.
                if (! $role->isDirty() && $permissions->diff($this->heldBy($role))->isEmpty() && $this->heldBy($role)->diff($permissions)->isEmpty()) {
                    return $role;
                }

                // The application may have a role of this name for the team, which
                // the CRM does not show.
                if ($this->isTaken(Role::query()->where(['team_id' => $teamId, 'guard_name' => $role->guard_name]), $role->name)) {
                    $this->refuse('name', 'role_name_taken');
                }

                $role = Role::findOrFail(SharedRoles::copyForTeam($locked, $teamId, $role->name))->fill($role->getDirty());
            }

            $role->save();
            $role->permissions()->sync($permissions);

            // Up to 2.7.9 a user could be given the shared role in a team with a
            // copy. The change is meant for them too, unless it gives them more
            // than the caller may give.
            if ($shared
                && $shared->name === $role->name
                && $this->notHeldByCaller($permissions->diff($this->heldBy($shared)))->isEmpty()
                && SharedRoles::countUsers($shared->getKey(), $teamId) > 0) {
                SharedRoles::moveToCopy($shared->getKey(), $role->getKey(), $teamId);
            }

            return $role;
        });

        $this->forgetCache();

        return $role->unsetRelations();
    }

    /**
     * Delete a role, or with teams on put the team back on the shared role that
     * this is a copy of.
     */
    public function delete(Role $role): void
    {
        if (config('laravel-crm.teams') && (! $role->isDeletable() || (string) $role->team_id !== (string) $this->teamId())) {
            $this->refuse('role', 'role_cant_be_deleted');
        }

        if ($shared = $role->sharedVersion()) {
            try {
                $this->reset($role, $shared);
            } catch (RoleStillReferenced $e) {
                // Something for the application's developer, not for the team.
                report($e);

                $this->refuse('role', 'role_cant_be_deleted');
            }

            $this->forgetCache();

            return;
        }

        if (! $role->isDeletable() || $role->users()->count() > 0) {
            $this->refuse('role', 'role_cant_be_deleted');
        }

        DB::transaction(function () use ($role) {
            if (config('laravel-crm.teams')) {
                SharedRoles::clearInvitations($role->getKey());
            }

            // Detaches its permissions as well.
            $role->delete();
        });
    }

    /**
     * Put a team back on the shared role that its role is a copy of.
     */
    protected function reset(Role $role, Role $shared): void
    {
        DB::transaction(function () use ($role, $shared) {
            // Both roles that update() may have locked, in its order, and then
            // read again: someone may have changed the copy meanwhile.
            Role::query()->whereKey($shared->getKey())->lockForUpdate()->first();
            SharedRoles::lockTeam($role->team_id);

            if (! $role->fresh()?->sharedVersion()?->is($shared)) {
                $this->refuse('role', 'role_cant_be_deleted');
            }

            // The users may get permissions back that the copy did not have.
            $this->checkHeldByCaller($this->heldBy($shared)->diff($this->heldBy($role)), 'role');

            SharedRoles::replaceCopies([$role->getKey() => $shared->getKey()], $role->team_id);
        });
    }

    /**
     * The permissions to choose from for a role, or for a new one.
     *
     * With teams on only the CRM's. The application's own are not a tenant's to
     * hand out.
     *
     * @return Collection<int, Permission>
     */
    public function permissionOptions(?Role $role = null): Collection
    {
        return config('laravel-crm.teams')
            ? Permission::crm()->where('guard_name', $role->guard_name ?? $this->guard())->get()
            : Permission::all();
    }

    /**
     * Whether the signed-in user may give a permission to a role that does not
     * have it: an Owner any, and others only what they hold themselves.
     */
    public function canGrant(Permission $permission): bool
    {
        $user = auth()->user();

        return ! config('laravel-crm.teams')
            || $user->hasRole('Owner')
            || $user->checkPermissionTo($permission->name, $permission->guard_name);
    }

    /**
     * The permissions a role is to have: the ones chosen, and any it holds that
     * are the application's own, which are not among the options.
     *
     * @param  array<int|string>  $chosen
     * @return Collection<int, int>
     */
    protected function permissionsToSave(array $chosen, string $guard, ?Role $role = null): Collection
    {
        $held = $role ? $this->heldBy($role) : collect();
        $offered = Permission::crm()->where('guard_name', $guard)->pluck('id');
        $chosen = collect($chosen)->map(fn ($id) => (int) $id)->unique();

        if ($chosen->diff($offered)->diff($held)->isNotEmpty()) {
            $this->refuse('permissions', 'role_permission_invalid');
        }

        $this->checkHeldByCaller($chosen->diff($held), 'permissions');

        return $chosen->intersect($offered)->merge($held->diff($offered))->values();
    }

    /**
     * @param  Collection<int, int>  $permissionIds
     */
    protected function checkHeldByCaller(Collection $permissionIds, string $field, string $message = 'role_permission_not_held'): void
    {
        $missing = $this->notHeldByCaller($permissionIds);

        if ($missing->isNotEmpty()) {
            $this->refuse($field, $message, ['permissions' => $missing->pluck('name')->implode(', ')]);
        }
    }

    /**
     * Those of the permissions that the signed-in user may not give.
     *
     * @param  Collection<int, int>  $permissionIds
     * @return Collection<int, Permission>
     */
    protected function notHeldByCaller(Collection $permissionIds): Collection
    {
        return Permission::whereIn('id', $permissionIds)
            ->orderBy('name')
            ->get()
            ->reject(fn (Permission $permission) => $this->canGrant($permission));
    }

    /**
     * Refuse a name that a shared role or another role of the team has, in any
     * case. Owner is always reserved, because being an Owner is a matter of
     * holding a role of that name.
     */
    protected function checkName(string $name, int|string $teamId, ?Role $except = null): void
    {
        $roles = Role::query()
            ->where(fn ($query) => $query->whereNull('team_id')->orWhere('team_id', $teamId))
            ->when($except?->team_id !== null, fn ($query) => $query->whereKeyNot($except->getKey()));

        if (Str::lower(trim($name)) === 'owner' || $this->isTaken($roles, $name)) {
            $this->refuse('name', 'role_name_taken');
        }
    }

    /**
     * Whether one of these roles has a name, in any case. The database is asked
     * as well, because MySQL ignores accents too, also in the table's unique key.
     *
     * @param  Builder<Role>  $roles
     */
    protected function isTaken(Builder $roles, string $name): bool
    {
        $name = trim($name);

        return $roles->clone()->where('name', $name)->exists()
            || $roles->pluck('name')->contains(fn ($taken) => Str::lower(trim($taken)) === Str::lower($name));
    }

    /**
     * @return Collection<int, int>
     */
    protected function heldBy(Role $role): Collection
    {
        return $role->permissions()->allRelatedIds()->map(fn ($id) => (int) $id);
    }

    /**
     * The guard of the shared roles. The application's default may have changed
     * since the CRM was installed.
     */
    protected function guard(): string
    {
        return Role::crm()->visibleToTeam(null)->orderBy('id')->value('guard_name') ?? Guard::getDefaultName(Role::class);
    }

    protected function teamId(): int|string
    {
        return auth()->user()?->currentTeam?->id ?? abort(403);
    }

    /**
     * @param  array<int|string>  $ids
     * @return list<string>
     */
    protected function permissionNames(array $ids): array
    {
        return Permission::whereIn('id', $ids)->pluck('name')->all();
    }

    protected function forgetCache(): void
    {
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        // The signed-in user may hold the role, and the rest of the request
        // checks what they may do.
        auth()->user()?->unsetRelation('roles')->unsetRelation('permissions');
    }

    protected function refuse(string $field, string $key, array $replace = []): never
    {
        throw ValidationException::withMessages([$field => ucfirst(__('laravel-crm::lang.'.$key, $replace))]);
    }
}
