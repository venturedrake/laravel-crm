<?php

use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

/**
 * laravelcrm:update grants CRM permissions only, and does not hand back a
 * permission the host has taken away from a role.
 */
test('a new install gives each role its full default set', function () {
    $this->installCrm();

    $all = DB::table('permissions')->where('crm_permission', 1)->orderBy('name')->pluck('name')->all();

    expect($this->rolePermissions('Owner'))->toBe($all)
        ->and($this->rolePermissions('Admin'))->toBe($all)
        ->and($this->rolePermissions('Manager'))->toContain('manage crm feature statuses')
        ->and($this->rolePermissions('Manager'))->not->toContain('delete crm roles')
        ->and($this->rolePermissions('Employee'))->toContain('reply crm chat')
        ->and($this->rolePermissions('Employee'))->not->toContain('manage crm feature statuses');
});

test('a host permission is not granted to the CRM roles', function () {
    $this->installCrm();
    Permission::create(['name' => 'manage payroll']);

    expect($this->runUpdate())->toBe(0, $this->output)
        ->and($this->rolePermissions('Owner'))->not->toContain('manage payroll')
        ->and($this->rolePermissions('Admin'))->not->toContain('manage payroll');
});

test('a host permission that exists before the CRM is installed is not granted', function () {
    $this->installCrm();
    DB::table('role_has_permissions')->delete();
    DB::table('roles')->delete();
    Permission::create(['name' => 'manage payroll']);

    expect($this->runUpdate())->toBe(0, $this->output)
        ->and($this->rolePermissions('Owner'))->not->toContain('manage payroll')
        ->and($this->rolePermissions('Admin'))->toContain('view crm leads')
        ->and($this->rolePermissions('Admin'))->not->toContain('manage payroll');
});

test('a host permission on a second guard does not break the update', function () {
    $this->installCrm();
    Permission::create(['name' => 'manage payroll', 'guard_name' => 'api']);

    expect($this->runUpdate())->toBe(0, $this->output)
        ->and($this->rolePermissions('Owner'))->not->toContain('manage payroll');
});

test('a CRM permission removed from a role stays removed', function (string $role) {
    $this->installCrm();
    $this->revokeFromRole($role, 'delete crm leads');

    expect($this->runUpdate())->toBe(0, $this->output)
        ->and($this->rolePermissions($role))->not->toContain('delete crm leads')
        ->and($this->rolePermissions($role))->toContain('view crm leads');
})->with(['Admin', 'Manager', 'Employee']);

test('the owner always gets every CRM permission back', function () {
    $this->installCrm();
    $this->revokeFromRole('Owner', 'delete crm leads');

    expect($this->runUpdate())->toBe(0, $this->output)
        ->and($this->rolePermissions('Owner'))->toContain('delete crm leads');
});

test('a permission added by a release reaches the roles that hold it by default', function () {
    $this->installCrm();
    $this->forgetPermission('manage crm feature statuses');

    expect($this->runUpdate())->toBe(0, $this->output)
        ->and($this->rolePermissions('Owner'))->toContain('manage crm feature statuses')
        ->and($this->rolePermissions('Admin'))->toContain('manage crm feature statuses')
        ->and($this->rolePermissions('Manager'))->toContain('manage crm feature statuses')
        ->and($this->rolePermissions('Employee'))->not->toContain('manage crm feature statuses');
});

test('a seeder failure after the permissions are created does not strand them', function () {
    $this->installCrm();
    $this->forgetPermission('manage crm feature statuses');

    $fail = true;
    Role::retrieved(function () use (&$fail) {
        if ($fail) {
            throw new RuntimeException('Simulated role failure');
        }
    });

    expect($this->runUpdate())->toBe(1);

    $fail = false;

    expect($this->runUpdate())->toBe(0, $this->output)
        ->and($this->rolePermissions('Manager'))->toContain('manage crm feature statuses');
});

test('permissions that a failed update created but never granted are handed out', function () {
    $this->installCrm();
    // Up to 2.7.9 the seeder created them, then failed before the first grant.
    $id = DB::table('permissions')->where('name', 'manage crm feature statuses')->value('id');
    DB::table('role_has_permissions')->where('permission_id', $id)->delete();

    expect($this->runUpdate())->toBe(0, $this->output)
        ->and($this->rolePermissions('Owner'))->toContain('manage crm feature statuses')
        ->and($this->rolePermissions('Admin'))->toContain('manage crm feature statuses')
        ->and($this->rolePermissions('Manager'))->toContain('manage crm feature statuses')
        ->and($this->rolePermissions('Employee'))->not->toContain('manage crm feature statuses');
});

test('managers and employees last seeded before 0.15.0 get the invoice permissions', function () {
    $this->installCrm();
    // 0.14.1: no delivery permissions, and invoices for Owner and Admin only.
    foreach (['create', 'view', 'edit', 'delete'] as $ability) {
        $this->forgetPermission("{$ability} crm deliveries");
        $this->revokeFromRole('Manager', "{$ability} crm invoices");
        $this->revokeFromRole('Employee', "{$ability} crm invoices");
    }

    expect($this->runUpdate())->toBe(0, $this->output)
        ->and($this->rolePermissions('Manager'))->toContain('view crm invoices', 'delete crm invoices', 'view crm deliveries')
        ->and($this->rolePermissions('Employee'))->toContain('view crm invoices', 'delete crm invoices');

    // Once: taking it away afterwards sticks.
    $this->revokeFromRole('Manager', 'delete crm invoices');
    expect($this->runUpdate())->toBe(0, $this->output)
        ->and($this->rolePermissions('Manager'))->not->toContain('delete crm invoices');
});

test('a host that has renamed the pivot keys can update', function (array $keys) {
    config(array_combine(array_map(fn ($key) => 'permission.column_names.'.$key, array_keys($keys)), $keys));
    app()->forgetInstance(PermissionRegistrar::class);

    $this->installCrm();
    $manager = Role::findByName('Manager');
    $manager->revokePermissionTo('delete crm leads');

    expect($this->runUpdate())->toBe(0, $this->output)
        ->and($manager->fresh()->hasPermissionTo('view crm leads'))->toBeTrue()
        ->and($manager->fresh()->hasPermissionTo('delete crm leads'))->toBeFalse();
})->with([
    'role' => [['role_pivot_key' => 'role_key']],
    'permission' => [['permission_pivot_key' => 'permission_key']],
    'both' => [['role_pivot_key' => 'role_key', 'permission_pivot_key' => 'permission_key']],
]);

test('a new permission reaches the roles after the default guard has changed', function (bool $stranded) {
    $this->installCrm();
    $this->forgetPermission('manage crm feature statuses');

    config(['auth.guards.admin' => ['driver' => 'session', 'provider' => 'users'], 'auth.defaults.guard' => 'admin']);

    if ($stranded) {
        // What a failed 2.7.9 update leaves behind.
        Permission::create(['name' => 'manage crm feature statuses', 'crm_permission' => 1]);
    }

    expect($this->runUpdate())->toBe(0, $this->output)
        ->and(DB::table('permissions')->where('name', 'manage crm feature statuses')->pluck('guard_name')->all())->toBe(['web'])
        ->and($this->rolePermissions('Owner'))->toContain('manage crm feature statuses')
        ->and($this->rolePermissions('Manager'))->toContain('manage crm feature statuses')
        ->and($this->rolePermissions('Employee'))->not->toContain('manage crm feature statuses')
        ->and(DB::table('roles')->pluck('guard_name')->unique()->all())->toBe(['web']);
})->with(['created now' => false, 'created by a failed update' => true]);

test('a CRM permission in use on another guard stays there', function () {
    $this->installCrm();
    $this->forgetPermission('manage crm feature statuses');
    config(['auth.guards.admin' => ['driver' => 'session', 'provider' => 'users']]);
    $permission = Permission::create(['name' => 'manage crm feature statuses', 'crm_permission' => 1, 'guard_name' => 'admin']);
    Role::create(['name' => 'Back office', 'guard_name' => 'admin'])->givePermissionTo($permission);

    expect($this->runUpdate())->toBe(0, $this->output)
        ->and($permission->fresh()->guard_name)->toBe('admin');
});

test('a new install uses the default guard', function () {
    config(['auth.guards.admin' => ['driver' => 'session', 'provider' => 'users'], 'auth.defaults.guard' => 'admin']);

    $this->installCrm();

    expect(DB::table('roles')->pluck('guard_name')->unique()->all())->toBe(['admin'])
        ->and(DB::table('permissions')->pluck('guard_name')->unique()->all())->toBe(['admin'])
        ->and($this->rolePermissions('Owner'))->not->toBeEmpty();
});
