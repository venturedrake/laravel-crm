<?php

namespace VentureDrake\LaravelCrm\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Validation\ValidationException;
use VentureDrake\LaravelCrm\Http\Requests\StoreRoleRequest;
use VentureDrake\LaravelCrm\Http\Requests\UpdateRoleRequest;
use VentureDrake\LaravelCrm\Models\Role;
use VentureDrake\LaravelCrm\Services\RoleService;

class RoleController extends Controller
{
    public function __construct(protected RoleService $roles) {}

    /**
     * Display a listing of the resource.
     *
     * @return Response
     */
    public function index()
    {
        return view('laravel-crm::settings.permissions.role-index');
    }

    /**
     * Show the form for creating a new resource.
     *
     * @return Response
     */
    public function create()
    {
        return view('laravel-crm::settings.permissions.role-create', [
            'permissions' => $this->roles->permissionOptions(),
        ]);
    }

    /**
     * Store a newly created resource in storage.
     *
     * @param  Request  $request
     * @return Response
     */
    public function store(StoreRoleRequest $request)
    {
        $this->roles->create($this->data($request));

        flash()->success(ucfirst(trans('laravel-crm::lang.role_stored')));

        return redirect(route('laravel-crm.roles.index'));
    }

    /**
     * Display the specified resource.
     *
     * @param  int  $id
     * @return Response
     */
    public function show(Role $role)
    {
        return view('laravel-crm::settings.permissions.role-show', [
            'role' => $role,
        ]);
    }

    /**
     * Show the form for editing the specified resource.
     *
     * @param  int  $id
     * @return Response
     */
    public function edit(Role $role)
    {
        return view('laravel-crm::settings.permissions.role-edit', [
            'role' => $role,
            'permissions' => $this->roles->permissionOptions($role),
        ]);
    }

    /**
     * Update the specified resource in storage.
     *
     * @param  Request  $request
     * @param  int  $id
     * @return Response
     */
    public function update(UpdateRoleRequest $request, Role $role)
    {
        try {
            $role = $this->roles->update($role, $this->data($request));
            flash()->success(ucfirst(trans('laravel-crm::lang.role_updated')));
        } catch (ValidationException $e) {
            flash()->error($e->getMessage());
        }

        return redirect(route('laravel-crm.roles.show', $role));
    }

    /**
     * Remove the specified resource from storage.
     *
     * @param  int  $id
     * @return Response
     */
    public function destroy(Role $role)
    {
        $isReset = $role->isCustomised();

        try {
            $this->roles->delete($role);
            flash()->success(ucfirst(trans('laravel-crm::lang.'.($isReset ? 'role_reset' : 'role_deleted'))));
        } catch (ValidationException $e) {
            flash()->error($e->getMessage());
        }

        return redirect(route('laravel-crm.roles.index'));
    }

    /**
     * The form posts the permissions as `permission[id] => on`.
     */
    protected function data(Request $request): array
    {
        return [
            'name' => $request->name,
            'description' => $request->description,
            'permissions' => array_keys((array) $request->permission),
        ];
    }
}
