<?php

namespace VentureDrake\LaravelCrm\Livewire\Settings\Permissions;

use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Livewire\Component;
use VentureDrake\LaravelCrm\Livewire\Settings\Permissions\Traits\HasRoleCommon;
use VentureDrake\LaravelCrm\Models\Role;
use VentureDrake\LaravelCrm\Services\RoleService;

class RoleCreate extends Component
{
    use AuthorizesRequests;
    use HasRoleCommon;

    public function save()
    {
        $this->authorize('create', Role::class);

        $this->validate();

        app(RoleService::class)->create($this->roleData());

        $this->success(
            ucfirst(trans('laravel-crm::lang.role_created')),
            redirectTo: route('laravel-crm.roles.index')
        );
    }

    public function render()
    {
        return view('laravel-crm::livewire.settings.permissions.role-create', [
            'permissionOptions' => $this->permissionOptions(),
        ]);
    }
}
