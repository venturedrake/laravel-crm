<?php

namespace VentureDrake\LaravelCrm\Livewire\Settings\Permissions\Traits;

use Illuminate\Support\Collection;
use Mary\Traits\Toast;
use VentureDrake\LaravelCrm\Models\Permission;
use VentureDrake\LaravelCrm\Models\Role;
use VentureDrake\LaravelCrm\Services\RoleService;

trait HasRoleCommon
{
    use Toast;

    public $name;

    public $description;

    public array $permissions = [];

    protected function rules()
    {
        return [
            'name' => 'required|max:255',
        ];
    }

    protected function roleData(): array
    {
        return [
            'name' => $this->name,
            'description' => $this->description,
            'permissions' => $this->permissions,
        ];
    }

    /**
     * The permissions to list in the form. One that the user may not add is
     * locked, unless the role has it already.
     */
    protected function permissionOptions(?Role $role = null): Collection
    {
        $service = app(RoleService::class);
        $held = $role?->permissions()->allRelatedIds() ?? collect();

        return $service->permissionOptions($role)->map(fn (Permission $permission) => [
            'id' => $permission->id,
            'name' => $permission->name,
            'locked' => ! $held->contains($permission->id) && ! $service->canGrant($permission),
        ]);
    }
}
