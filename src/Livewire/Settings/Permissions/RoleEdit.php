<?php

namespace VentureDrake\LaravelCrm\Livewire\Settings\Permissions;

use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Validation\ValidationException;
use Livewire\Component;
use VentureDrake\LaravelCrm\Livewire\Settings\Permissions\Traits\HasRoleCommon;
use VentureDrake\LaravelCrm\Models\Role;
use VentureDrake\LaravelCrm\Services\RoleService;

class RoleEdit extends Component
{
    use AuthorizesRequests;
    use HasRoleCommon;

    public Role $role;

    public function mount()
    {
        $this->name = $this->role->name;
        $this->description = $this->role->description;
        $this->permissions = $this->role->permissions->pluck('id')->toArray();
    }

    public function save()
    {
        $this->authorize('update', $this->role);

        $this->validate();

        try {
            $role = app(RoleService::class)->update($this->role, $this->roleData());
        } catch (ValidationException $e) {
            if (isset($e->errors()['role'])) {
                $this->error($e->getMessage());

                return;
            }

            throw $e;
        }

        $this->success(
            ucfirst(trans('laravel-crm::lang.role_updated')),
            redirectTo: route('laravel-crm.roles.show', $role)
        );
    }

    public function render()
    {
        return view('laravel-crm::livewire.settings.permissions.role-edit', [
            'permissionOptions' => $this->permissionOptions($this->role),
        ]);
    }
}
