<?php

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;
use VentureDrake\LaravelCrm\Events\RoleReplaced;
use VentureDrake\LaravelCrm\Support\SharedRoles;
use VentureDrake\LaravelCrm\Tests\Stubs\PermissionRegistrarWithoutFullLoad;
use VentureDrake\LaravelCrm\Tests\Stubs\UserWithSpatieRoles;

/*
 * laravelcrm:consolidate-roles on what releases up to 2.7.9 left behind: a copy
 * of every default role for every team.
 */
beforeEach(function () {
    $this->enableTeams();
    config(['auth.providers.users.model' => UserWithSpatieRoles::class]);
    $this->installCrm();
    DB::statement('PRAGMA foreign_keys = ON');

    $this->acme = $this->createTeam('Acme');
    $this->globex = $this->createTeam('Globex');
    $this->shared = DB::table('roles')->whereNull('team_id')->pluck('id', 'name')->all();

    $this->consolidate = function (array $options = ['--force' => true]): int {
        $exitCode = Artisan::call('laravelcrm:consolidate-roles', $options);
        $this->output = Artisan::output();

        return $exitCode;
    };
    $this->teamRoles = fn (int $team) => DB::table('roles')->where('team_id', $team)->orderBy('name')->pluck('name')->all();
    $this->invite = fn (int $team, int $role, ?string $accepted = null) => DB::table('crm_user_invitations')->insertGetId([
        'external_id' => uniqid(), 'code' => uniqid(), 'email' => 'invited@example.com', 'team_id' => $team, 'role_id' => $role, 'accepted_at' => $accepted,
    ]);
    $this->invitedTo = fn (int $id) => DB::table('crm_user_invitations')->where('id', $id)->value('role_id');
});

test('identical copies are replaced by the shared roles, and their users keep their rights', function () {
    $acme = $this->copyRolesToTeam($this->acme);
    $this->copyRolesToTeam($this->globex);
    $user = $this->createMember($this->acme, 'Manager');
    $links = DB::table('role_has_permissions')->whereIn('role_id', DB::table('roles')->whereNotNull('team_id')->select('id'))->count();

    expect($this->assignedRoles($user, $this->acme))->toBe([$acme['Manager']])
        ->and(($this->consolidate)())->toBe(0, $this->output)
        ->and(DB::table('roles')->whereNotNull('team_id')->count())->toBe(0)
        ->and(DB::table('role_has_permissions')->whereNotIn('role_id', $this->shared)->count())->toBe(0)
        ->and($this->assignedRoles($user, $this->acme))->toBe([$this->shared['Manager']])
        ->and($this->output)->toMatch('/Copies replaced by a shared role\W+8\b/')
        ->and($this->output)->toMatch('/Permission links removed\W+'.$links.'\b/')
        ->and($this->output)->toMatch('/User assignments moved to a shared role\W+1\b/')
        ->and($this->output)->toMatch('/Customised copies kept\W+0\b/');

    $user = $this->actingInTeam($user);
    expect($user->hasRole('Manager'))->toBeTrue()
        ->and($user->can('view crm leads'))->toBeTrue()
        ->and($user->can('view crm roles'))->toBeFalse();

    // Nothing left to do.
    expect(($this->consolidate)())->toBe(0)
        ->and($this->output)->toMatch('/Copies replaced by a shared role\W+0\b/');
});

test('nothing changes without --force, and --dry-run wins over it', function (array $options) {
    $this->copyRolesToTeam($this->acme);
    $this->createMember($this->acme, 'Manager');
    Event::fake([RoleReplaced::class]);
    $before = $this->databaseRows();

    expect(($this->consolidate)($options))->toBe(0)
        ->and($this->databaseRows())->toEqual($before)
        ->and($this->output)->toContain('Nothing was changed')
        ->and($this->output)->toMatch('/Copies replaced by a shared role\W+4\b/')
        ->and($this->output)->toMatch('/User assignments moved to a shared role\W+1\b/');
    Event::assertNotDispatched(RoleReplaced::class);
})->with([
    'no options' => [[]],
    '--dry-run' => [['--dry-run' => true]],
    'both' => [['--dry-run' => true, '--force' => true]],
    'with --remove-app-permissions' => [['--remove-app-permissions' => true]],
]);

test('a customised copy is kept and reported', function () {
    $acme = $this->copyRolesToTeam($this->acme);
    $this->revokeFromRole('Manager', 'delete crm leads', $this->acme);
    DB::table('role_has_permissions')->insert([
        'role_id' => $acme['Employee'], 'permission_id' => DB::table('permissions')->where('name', 'view crm roles')->value('id'),
    ]);
    $user = $this->createMember($this->acme, 'Manager');
    $own = DB::table('roles')->insertGetId(['name' => 'Support', 'guard_name' => 'web', 'crm_role' => 1, 'team_id' => $this->acme]);

    expect(($this->consolidate)())->toBe(0)
        ->and(($this->teamRoles)($this->acme))->toBe(['Employee', 'Manager', 'Support'])
        ->and($this->assignedRoles($user, $this->acme))->toBe([$acme['Manager']])
        ->and($this->output)->toContain("team #{$this->acme}, role Manager lacks delete crm leads")
        ->and($this->output)->toContain("team #{$this->acme}, role Employee has extra view crm roles")
        ->and($this->output)->toMatch('/Customised copies kept\W+2\b/')
        ->and(DB::table('roles')->where('id', $own)->exists())->toBeTrue();
});

test('a copy with as many permissions, but not the same ones, is kept', function () {
    $this->copyRolesToTeam($this->acme);
    $this->revokeFromRole('Manager', 'delete crm leads', $this->acme);
    DB::table('role_has_permissions')->insert([
        'role_id' => DB::table('roles')->where(['team_id' => $this->acme, 'name' => 'Manager'])->value('id'),
        'permission_id' => DB::table('permissions')->where('name', 'view crm roles')->value('id'),
    ]);

    expect(($this->consolidate)())->toBe(0)
        ->and(($this->teamRoles)($this->acme))->toBe(['Manager'])
        ->and($this->output)->toContain('lacks delete crm leads; has extra view crm roles');
});

test('a role of the host is not a copy', function () {
    DB::table('roles')->insert(['name' => 'Admin', 'guard_name' => 'web', 'crm_role' => 0, 'team_id' => $this->acme]);
    DB::table('roles')->insert(['name' => 'Manager', 'guard_name' => 'admin', 'crm_role' => 1, 'team_id' => $this->acme]);
    DB::table('roles')->insert(['name' => 'owner', 'guard_name' => 'web', 'crm_role' => 1, 'team_id' => $this->acme]);

    expect(($this->consolidate)())->toBe(0)
        ->and(($this->teamRoles)($this->acme))->toBe(['Admin', 'Manager', 'owner']);
});

test('a user who holds the copy and the shared role keeps one assignment', function () {
    $acme = $this->copyRolesToTeam($this->acme);
    $user = $this->createMember($this->acme, 'Manager');
    $this->assignRoleId($user, $this->shared['Manager'], $this->acme);

    expect($this->assignedRoles($user, $this->acme))->toHaveCount(2)
        ->and(($this->consolidate)())->toBe(0, $this->output)
        ->and($this->assignedRoles($user, $this->acme))->toBe([$this->shared['Manager']]);
});

test('an assignment in another team is dropped, not switched on', function () {
    $acme = $this->copyRolesToTeam($this->acme);
    $user = $this->createMember($this->globex);
    $this->assignRoleId($user, $acme['Owner'], $this->globex);
    $invitation = ($this->invite)($this->globex, $acme['Owner']);

    expect($this->actingInTeam($user)->hasRole('Owner'))->toBeFalse()
        ->and(($this->consolidate)())->toBe(0, $this->output)
        ->and($this->actingInTeam($user)->hasRole('Owner'))->toBeFalse()
        ->and($this->assignedRoles($user, $this->globex))->toBe([])
        ->and(($this->invitedTo)($invitation))->toBeNull()
        ->and($this->output)->toContain('1 user assignments were removed');
});

test('open and accepted invitations move to the shared role', function () {
    $acme = $this->copyRolesToTeam($this->acme);
    $open = ($this->invite)($this->acme, $acme['Manager']);
    $accepted = ($this->invite)($this->acme, $acme['Employee'], '2026-01-01');

    expect(($this->consolidate)())->toBe(0, $this->output)
        ->and(($this->invitedTo)($open))->toBe($this->shared['Manager'])
        ->and(($this->invitedTo)($accepted))->toBe($this->shared['Employee']);
});

test('columns of the host are changed too, and names in them are left alone', function () {
    $acme = $this->copyRolesToTeam($this->acme);
    Schema::create('team_user', function (Blueprint $table) {
        $table->id();
        $table->string('role')->nullable();
    });
    DB::table('team_user')->insert([['role' => (string) $acme['Manager']], ['role' => 'editor'], ['role' => null]]);
    config(['laravel-crm.role_id_columns' => ['team_user.role']]);

    expect(($this->consolidate)())->toBe(0, $this->output)
        ->and(DB::table('team_user')->orderBy('id')->pluck('role')->all())->toBe([(string) $this->shared['Manager'], 'editor', null]);
});

test('a host column that does not exist is refused before anything changes', function (mixed $column) {
    $this->copyRolesToTeam($this->acme);
    config(['laravel-crm.role_id_columns' => [$column]]);
    $before = $this->databaseRows();

    expect(($this->consolidate)())->toBe(1)
        ->and($this->output)->toContain('role_id_columns')
        ->and($this->databaseRows())->toEqual($before);
})->with(['no such table' => 'memberships.role', 'no such column' => 'users.role', 'no table' => 'role', 'not text' => [['a']]]);

test('the event tells the host which role replaced which, before the old one is deleted', function () {
    $acme = $this->copyRolesToTeam($this->acme, ['Manager']);
    $seen = [];
    Event::listen(RoleReplaced::class, function (RoleReplaced $event) use (&$seen) {
        $seen[] = [$event->fromRoleId, $event->toRoleId, $event->teamId, DB::table('roles')->where('id', $event->fromRoleId)->exists(), DB::transactionLevel() > 0];
    });

    expect(($this->consolidate)())->toBe(0)
        ->and($seen)->toBe([[$acme['Manager'], $this->shared['Manager'], $this->acme, true, true]]);
});

test('a team whose roles cannot be deleted is left whole, and the others are done', function () {
    $acme = $this->copyRolesToTeam($this->acme);
    $this->copyRolesToTeam($this->globex);
    $user = $this->createMember($this->acme, 'Owner');
    Schema::create('memberships', function (Blueprint $table) {
        $table->foreignId('role_id')->constrained('roles');
    });
    DB::table('memberships')->insert(['role_id' => $acme['Manager']]);

    expect(($this->consolidate)())->toBe(1)
        ->and(($this->teamRoles)($this->acme))->toBe(['Admin', 'Employee', 'Manager', 'Owner'])
        ->and($this->rolePermissions('Owner', $this->acme))->toBe($this->rolePermissions('Owner'))
        ->and($this->assignedRoles($user, $this->acme))->toBe([$acme['Owner']])
        ->and(($this->teamRoles)($this->globex))->toBe([])
        ->and($this->output)->toContain("Team #{$this->acme} was not changed")
        ->and($this->output)->toContain('role_id_columns');

    config(['laravel-crm.role_id_columns' => ['memberships.role_id']]);
    expect(($this->consolidate)())->toBe(0, $this->output)
        ->and(($this->teamRoles)($this->acme))->toBe([]);
});

test('application permissions on a shared role are reported, and removed only when asked', function () {
    // Up to 2.7.9 the shared Owner and Admin got these, and the copies did not.
    $payroll = Permission::create(['name' => 'manage payroll'])->id;
    DB::table('role_has_permissions')->insert(['permission_id' => $payroll, 'role_id' => $this->shared['Admin']]);
    $acme = $this->copyRolesToTeam($this->acme);
    // The host gave it to this team's copy as well.
    $globex = $this->copyRolesToTeam($this->globex);
    DB::table('role_has_permissions')->insert(['permission_id' => $payroll, 'role_id' => $globex['Admin']]);

    expect(($this->consolidate)())->toBe(0)
        ->and(($this->teamRoles)($this->acme))->toBe(['Admin'])
        ->and(($this->teamRoles)($this->globex))->toBe([])
        ->and($this->output)->toContain('role Admin lacks manage payroll')
        ->and($this->output)->toContain('--remove-app-permissions')
        ->and($this->rolePermissions('Admin'))->toContain('manage payroll');

    expect(($this->consolidate)(['--remove-app-permissions' => true]))->toBe(0)
        ->and($this->output)->toMatch('/Copies replaced by a shared role\W+1\b/')
        ->and($this->output)->toContain('would lose')
        ->and($this->rolePermissions('Admin'))->toContain('manage payroll');

    expect(($this->consolidate)(['--force' => true, '--remove-app-permissions' => true]))->toBe(0)
        ->and(($this->teamRoles)($this->acme))->toBe([])
        ->and($this->rolePermissions('Admin'))->toContain('view crm leads')->not->toContain('manage payroll')
        ->and(DB::table('permissions')->where('id', $payroll)->exists())->toBeTrue();
});

test('renamed pivot keys are used', function () {
    $shared = SharedRoles::all()->first();
    Schema::table('role_has_permissions', function (Blueprint $table) {
        $table->renameColumn('role_id', 'role_key');
        $table->renameColumn('permission_id', 'permission_key');
    });
    Schema::table('model_has_roles', fn (Blueprint $table) => $table->renameColumn('role_id', 'role_key'));
    config(['permission.column_names.role_pivot_key' => 'role_key', 'permission.column_names.permission_pivot_key' => 'permission_key']);
    app()->forgetInstance(PermissionRegistrar::class);
    $this->copyRolesToTeam($this->acme);

    expect(($this->consolidate)())->toBe(0, $this->output)
        ->and(($this->teamRoles)($this->acme))->toBe([])
        ->and(DB::table('role_has_permissions')->where('role_key', $shared->id)->count())->toBeGreaterThan(0);
});

test('there is nothing to do with teams off', function (array $config) {
    $this->copyRolesToTeam($this->acme);
    config($config);
    $before = $this->databaseRows();

    expect(($this->consolidate)())->toBe(0)
        ->and($this->output)->toContain('nothing to consolidate')
        ->and($this->databaseRows())->toEqual($before);
})->with([
    'in the CRM' => [['laravel-crm.teams' => false]],
    'in Spatie' => [['permission.teams' => false]],
]);

// -----------------------------------------------------------------------
// laravelcrm:update and laravelcrm:permissions
// -----------------------------------------------------------------------

test('an update with too many copies stops before it changes anything', function () {
    foreach (range(501, 526) as $team) {
        $this->copyRolesToTeam($team);
    }
    $this->forgetPermission('manage crm feature statuses');
    $before = $this->databaseRows();

    expect($this->runUpdate())->toBe(1)
        ->and($this->output)->toContain('104 copies')
        ->and($this->output)->toContain('laravelcrm:consolidate-roles --force')
        ->and($this->output)->toContain('NOT been updated')
        ->and($this->databaseRows())->toEqual($before)
        ->and(($this->consolidate)())->toBe(0)
        ->and($this->runUpdate())->toBe(0, $this->output)
        ->and($this->rolePermissions('Manager'))->toContain('manage crm feature statuses')
        ->and(DB::table('roles')->whereNotNull('team_id')->count())->toBe(0);
});

test('customised copies never stop an update', function () {
    foreach (range(501, 601) as $team) {
        $this->copyRolesToTeam($team, ['Employee']);
        $this->revokeFromRole('Employee', 'view crm leads', $team);
    }

    expect($this->runUpdate())->toBe(0, $this->output)
        ->and($this->output)->not->toContain('consolidate-roles');
});

test('an update mentions a few copies, and application permissions on a shared role', function () {
    $this->copyRolesToTeam($this->acme);
    $payroll = Permission::create(['name' => 'manage payroll'])->id;
    DB::table('role_has_permissions')->insert(['permission_id' => $payroll, 'role_id' => $this->shared['Admin']]);

    expect($this->runUpdate())->toBe(0)
        ->and($this->output)->toContain('3 copies')
        ->and($this->output)->toContain('laravelcrm:consolidate-roles')
        ->and($this->output)->toContain('shared role Admin holds permissions of your application')
        ->and($this->output)->toContain('manage payroll')
        ->and($this->output)->toContain('--remove-app-permissions');

    DB::table('role_has_permissions')->where('permission_id', $payroll)->delete();
    ($this->consolidate)();

    expect($this->runUpdate())->toBe(0)
        ->and($this->output)->not->toContain('consolidate-roles');
});

test('a copy that a failed update left behind can be merged after laravelcrm:permissions', function () {
    $this->copyRolesToTeam($this->acme);
    foreach (['Owner', 'Admin', 'Manager'] as $role) {
        $this->revokeFromRole($role, 'manage crm feature statuses', $this->acme);
    }
    $this->revokeFromRole('Employee', 'view crm leads', $this->acme);

    expect(($this->consolidate)())->toBe(0)
        ->and(($this->teamRoles)($this->acme))->toBe(['Admin', 'Employee', 'Manager', 'Owner'])
        ->and(Artisan::call('laravelcrm:permissions'))->toBe(0)
        ->and(($this->consolidate)())->toBe(0)
        ->and(($this->teamRoles)($this->acme))->toBe(['Employee']);
});

test('no command loads every permission with every role', function () {
    app()->singleton(PermissionRegistrar::class, PermissionRegistrarWithoutFullLoad::class);
    app()->forgetInstance(PermissionRegistrar::class);
    expect(fn () => app(PermissionRegistrar::class)->getPermissions())->toThrow(RuntimeException::class);

    foreach (range(501, 524) as $team) {
        $this->copyRolesToTeam($team);
    }
    $this->forgetPermission('manage crm feature statuses');

    // Below the limit, so the seeder and laravelcrm:permissions run as well.
    expect($this->runUpdate())->toBe(0, $this->output)
        ->and($this->output)->not->toContain('did not finish')
        ->and(Artisan::call('laravelcrm:permissions'))->toBe(0);

    // Ids only. The roles are what counts here, and seeding the pipelines of
    // this many teams takes half a minute.
    foreach (range(1001, 1300) as $team) {
        $this->copyRolesToTeam($team);
    }

    expect($this->runUpdate())->toBe(1)
        ->and(($this->consolidate)([]))->toBe(0)
        ->and(($this->consolidate)())->toBe(0, $this->output)
        ->and($this->runUpdate())->toBe(0, $this->output)
        ->and(DB::table('roles')->count())->toBe(4);
});
