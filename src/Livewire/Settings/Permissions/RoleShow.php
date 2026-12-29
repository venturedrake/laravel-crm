<?php

namespace VentureDrake\LaravelCrm\Livewire\Settings\Permissions;

use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Validation\ValidationException;
use Livewire\Component;
use Mary\Traits\Toast;
use VentureDrake\LaravelCrm\Models\Role;
use VentureDrake\LaravelCrm\Services\RoleService;

class RoleShow extends Component
{
    use AuthorizesRequests;
    use Toast;

    public Role $role;

    public function delete($id)
    {
        if ($role = Role::find($id)) {
            $this->authorize('delete', $role);

            $isReset = $role->isCustomised();

            try {
                app(RoleService::class)->delete($role);
            } catch (ValidationException $e) {
                $this->error($e->getMessage());

                return;
            }

            $this->success(ucfirst(trans('laravel-crm::lang.'.($isReset ? 'role_reset' : 'role_deleted'))), redirectTo: route('laravel-crm.roles.index'));
        }
    }

    public function render()
    {
        return view('laravel-crm::livewire.settings.permissions.role-show');
    }
}
