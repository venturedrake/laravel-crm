<?php

use Illuminate\Database\Events\TransactionCommitting;
use Illuminate\Database\QueryException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Schema;
use Livewire\Livewire;
use Spatie\Permission\Events\PermissionAttached;
use Spatie\Permission\PermissionRegistrar;
use VentureDrake\LaravelCrm\Events\RoleReplaced;
use VentureDrake\LaravelCrm\LaravelCrmServiceProvider;
use VentureDrake\LaravelCrm\Livewire\Settings\Permissions\RoleCreate;
use VentureDrake\LaravelCrm\Livewire\Settings\Permissions\RoleEdit;
use VentureDrake\LaravelCrm\Models\Role;
use VentureDrake\LaravelCrm\Services\RoleService;
use VentureDrake\LaravelCrm\Tests\Stubs\UserWithSpatieRoles;

/*
 * A name that is in use is an error on the form, not an exception, and nothing
 * is saved. This runs on the real migrations, so with the real unique keys.
 */
beforeEach(function () {
    config(['auth.providers.users.model' => UserWithSpatieRoles::class]);

    $this->install = function () {
        $this->installCrm();
        app()->register(LaravelCrmServiceProvider::class, true);
    };
    $this->signIn = function () {
        $ann = UserWithSpatieRoles::forceCreate(['name' => 'Ann', 'email' => 'ann@example.com', 'password' => 'secret', 'crm_access' => 1]);
        $ann->assignRole(Role::where('name', 'Owner')->first());
        $this->actingAs($ann->fresh());
    };

    $this->role = fn (string $name, ?int $team = null) => Role::where('name', $name)
        ->when(config('laravel-crm.teams'), fn ($query) => $query->where('team_id', $team))
        ->first();
    $this->insertRole = fn (string $name, array $attributes = []) => DB::table('roles')->insertGetId([
        'name' => $name, 'guard_name' => 'web', 'crm_role' => 1, ...$attributes,
    ]);
    $this->permissions = fn (string ...$names) => DB::table('permissions')->whereIn('name', $names)->orderBy('id')->pluck('id')
        ->map(fn ($id) => (string) $id)->all();
    $this->saved = fn () => Arr::only($this->databaseRows(), ['roles', 'role_has_permissions', 'model_has_roles']);

    $this->create = fn (string $name, array $permissions = []) => Livewire::test(RoleCreate::class)
        ->set(['name' => $name, 'permissions' => $permissions])
        ->call('save');
    $this->edit = fn (Role $role, array $fields) => Livewire::test(RoleEdit::class, ['role' => $role])->set($fields)->call('save');

    // Someone else saves the same name after it has been checked.
    $this->takeNameDuring = function (string $event, array $attributes = []) {
        Role::{$event}(fn (Role $role) => ($this->insertRole)($role->name, $attributes));
    };
    $this->taken = ucfirst(__('laravel-crm::lang.role_name_taken'));
});

describe('teams off', function () {
    beforeEach(function () {
        ($this->install)();
        ($this->signIn)();
    });

    test('a new role cannot take a name that is in use', function (string $name) {
        $ticked = ($this->permissions)('view crm leads', 'view crm deals');
        $before = ($this->saved)();

        ($this->create)($name, $ticked)
            ->assertHasErrors(['name' => $this->taken])
            ->assertSee($this->taken)
            ->assertSet('name', $name)
            ->assertSet('permissions', $ticked);

        expect(($this->saved)())->toBe($before);
    })->with(['Manager', 'MANAGER', 'Manager ', 'owner']);

    test('a role cannot be renamed to a name that is in use', function (string $name) {
        $ticked = ($this->permissions)('view crm leads');
        $before = ($this->saved)();

        ($this->edit)(($this->role)('Employee'), ['name' => $name, 'description' => 'New', 'permissions' => $ticked])
            ->assertHasErrors(['name' => $this->taken])
            ->assertSee($this->taken)
            ->assertSet('name', $name)
            ->assertSet('permissions', $ticked);

        expect(($this->saved)())->toBe($before);
    })->with(['Manager', 'MANAGER', 'Manager ', 'owner']);

    test('a role can be saved without another name, and with only the case changed', function () {
        $ticked = ($this->permissions)('view crm leads');

        ($this->edit)(($this->role)('Manager'), ['description' => 'Ours', 'permissions' => $ticked])->assertHasNoErrors();
        expect(($this->role)('Manager')->description)->toBe('Ours')
            ->and($this->rolePermissions('Manager'))->toBe(['view crm leads']);

        ($this->edit)(($this->role)('Manager'), ['name' => 'MANAGER'])->assertHasNoErrors();
        expect(($this->role)('MANAGER'))->not->toBeNull()
            ->and(DB::table('roles')->count())->toBe(4);
    });

    test('a role that already shares its name with another can still be edited', function () {
        // SQLite, like PostgreSQL, tells these apart.
        ($this->insertRole)('manager');

        ($this->edit)(($this->role)('Manager'), ['description' => 'Ours'])->assertHasNoErrors();
        expect(($this->role)('Manager')->description)->toBe('Ours');
    });

    test('an application role blocks a name on its own guard only', function () {
        ($this->insertRole)('Support', ['crm_role' => 0]);
        ($this->insertRole)('Sales', ['crm_role' => 0, 'guard_name' => 'api']);

        ($this->create)('Support')->assertHasErrors('name');
        ($this->edit)(($this->role)('Employee'), ['name' => 'Support'])->assertHasErrors('name');
        ($this->create)('Sales')->assertHasNoErrors();

        expect(DB::table('roles')->where('name', 'Support')->count())->toBe(1)
            ->and(DB::table('roles')->where('name', 'Sales')->orderBy('guard_name')->pluck('guard_name')->all())->toBe(['api', 'web']);
    });

    test('a name that is taken while the role is being saved is refused too', function () {
        $before = ($this->saved)();
        ($this->takeNameDuring)('creating');
        ($this->takeNameDuring)('updating');

        ($this->create)('Support', ($this->permissions)('view crm leads'))->assertHasErrors(['name' => $this->taken]);
        ($this->edit)(($this->role)('Employee'), ['name' => 'Support', 'permissions' => []])->assertHasErrors(['name' => $this->taken]);

        expect(($this->saved)())->toBe($before);
    });

    test('a role is not saved without its permissions', function () {
        // So that both saves have a permission to add.
        $this->revokeFromRole('Employee', 'view crm leads');
        $before = ($this->saved)();
        $data = ['name' => 'Support', 'description' => 'New', 'permissions' => ($this->permissions)('view crm leads')];
        $this->failInserts('role_has_permissions', '1');
        Role::updated(fn () => app(PermissionRegistrar::class)->getPermissions());

        expect(fn () => app(RoleService::class)->create($data))->toThrow(QueryException::class, 'Simulated failure')
            ->and(($this->saved)())->toBe($before)
            ->and(fn () => app(RoleService::class)->update(($this->role)('Employee'), $data))->toThrow(QueryException::class, 'Simulated failure')
            ->and(($this->saved)())->toBe($before);

        // A listener that checks a permission fills the cache during the save, so with the new name.
        $cached = app(PermissionRegistrar::class)->getPermissions(['name' => 'view crm deals'])->first()->roles->pluck('name');
        expect($cached->all())->toContain('Employee')->not->toContain('Support');
    });

    test('saving a role neither clears its permissions first nor fills Spatie\'s cache', function () {
        // On MySQL either one, in a transaction, deadlocks with another save.
        $registrar = app(PermissionRegistrar::class);
        $queries = [];
        DB::listen(function ($query) use (&$queries) {
            $queries[] = $query->sql;
        });

        ($this->create)('Support', ($this->permissions)('view crm leads', 'view crm deals'))->assertHasNoErrors();
        $deletes = array_filter($queries, fn ($sql) => str_starts_with($sql, 'delete from "role_has_permissions"'));

        expect($deletes)->toBe([])
            ->and($this->rolePermissions('Support'))->toBe(['view crm deals', 'view crm leads']);

        $filled = null;
        Event::listen(TransactionCommitting::class, function () use (&$filled, $registrar) {
            $filled ??= $registrar->getCacheRepository()->has($registrar->cacheKey);
        });
        app(RoleService::class)->update(($this->role)('Support'), ['name' => 'Support', 'description' => 'New', 'permissions' => ($this->permissions)('view crm deals')]);

        expect($filled)->toBeFalse()
            ->and($this->rolePermissions('Support'))->toBe(['view crm deals']);
    });

    test('a permission of another guard stands for the one of its name on the role\'s guard', function () {
        $insert = fn (string $name) => (string) DB::table('permissions')->insertGetId(['name' => $name, 'guard_name' => 'api']);

        ($this->create)('Support', [$insert('view crm leads')])->assertHasNoErrors();
        expect(DB::table('role_has_permissions')->where('role_id', ($this->role)('Support')->id)->pluck('permission_id')->map(fn ($id) => (string) $id)->all())
            ->toBe([(string) DB::table('permissions')->where(['name' => 'view crm leads', 'guard_name' => 'web'])->value('id')]);

        $before = ($this->saved)();
        ($this->create)('Sales', [$insert('only on the api')])->assertHasErrors('permissions');
        expect(($this->saved)())->toBe($before);
    });

    test('Spatie\'s event is still sent', function () {
        config(['permission.events_enabled' => true]);
        Event::fake([PermissionAttached::class]);
        $ticked = ($this->permissions)('view crm leads');

        ($this->create)('Support', $ticked)->assertHasNoErrors();

        Event::assertDispatched(PermissionAttached::class, fn ($event) => $event->model->name === 'Support' && array_map('strval', $event->permissionsOrIds) === $ticked);
    });

    test('a duplicate that a listener of the application runs into is not reported as a taken name', function (string $event) {
        $before = ($this->saved)();
        $team = DB::table('teams')->insertGetId(['name' => 'Acme']);
        Role::{$event}(fn () => DB::table('teams')->insert(['id' => $team, 'name' => 'Again']));

        expect(fn () => app(RoleService::class)->create(['name' => 'Support', 'description' => null, 'permissions' => []]))
            ->toThrow(UniqueConstraintViolationException::class)
            ->and(($this->saved)())->toBe($before);
    })->with(['creating', 'created', 'saved']);
});

test('with only Spatie\'s teams on, a name is taken in its own team', function (string $column) {
    config(['permission.teams' => true]);
    app()->forgetInstance(PermissionRegistrar::class);
    ($this->install)();
    // The application may call the column something else.
    if ($column !== 'team_id') {
        Schema::table('roles', fn (Blueprint $table) => $table->renameColumn('team_id', $column));
        Schema::table('model_has_roles', fn (Blueprint $table) => $table->renameColumn('team_id', $column));
        Schema::table('model_has_permissions', fn (Blueprint $table) => $table->renameColumn('team_id', $column));
        config(['permission.column_names.team_foreign_key' => $column]);
        app()->forgetInstance(PermissionRegistrar::class);
        $this->forgetGuardableColumns();
    }
    app(PermissionRegistrar::class)->setPermissionsTeamId(1);
    ($this->signIn)();
    ($this->insertRole)('Ours', [$column => 1]);
    ($this->insertRole)('Theirs', [$column => 2]);
    $own = Role::find(($this->insertRole)('Support', [$column => 1]));

    ($this->create)('Ours')->assertHasErrors('name');
    ($this->create)('Manager')->assertHasErrors('name');
    ($this->edit)($own, ['name' => 'Ours'])->assertHasErrors('name');
    ($this->edit)($own, ['name' => 'Manager'])->assertHasErrors('name');

    ($this->edit)($own, ['name' => 'Theirs'])->assertHasNoErrors();
    ($this->edit)($own->fresh(), ['name' => 'Support'])->assertHasNoErrors();
    ($this->create)('Theirs')->assertHasNoErrors();

    expect(DB::table('roles')->where('name', 'Theirs')->orderBy($column)->pluck($column)->all())->toBe([1, 2])
        ->and($own->fresh()->name)->toBe('Support');
})->with(['team_id', 'tenant_id']);

describe('teams on', function () {
    beforeEach(function () {
        $this->enableTeams();
        ($this->install)();
        $this->acme = $this->createTeam('Acme');
        $this->actingInTeam($this->createMember($this->acme, 'Owner'));
    });

    test('a name that is taken while the role is being saved is refused', function () {
        ($this->insertRole)('Sales', ['team_id' => $this->acme]);
        $before = ($this->saved)();
        ($this->takeNameDuring)('creating', ['team_id' => $this->acme]);
        ($this->takeNameDuring)('updating', ['team_id' => $this->acme]);

        ($this->create)('Support', ($this->permissions)('view crm leads'))->assertHasErrors(['name' => $this->taken]);
        ($this->edit)(($this->role)('Sales', $this->acme), ['name' => 'Support', 'permissions' => ($this->permissions)('view crm leads')])
            ->assertHasErrors(['name' => $this->taken]);

        expect(($this->saved)())->toBe($before);
    });

    test('so is one that is taken while a shared role is being customised', function () {
        $this->createMember($this->acme, 'Manager', 'Bob');
        $before = ($this->saved)();
        $inserted = false;
        DB::connection()->beforeExecuting(function (string $query) use (&$inserted) {
            if (! $inserted && str_starts_with($query, 'insert into "roles"')) {
                $inserted = true;
                ($this->insertRole)('Support', ['team_id' => $this->acme]);
            }
        });

        ($this->edit)(($this->role)('Manager'), ['name' => 'Support'])->assertHasErrors(['name' => $this->taken]);

        expect($inserted)->toBeTrue()
            ->and(($this->saved)())->toBe($before);
    });

    test('a duplicate in a table of the application is not reported as a taken name', function () {
        $before = ($this->saved)();
        Event::listen(RoleReplaced::class, fn () => DB::table('teams')->insert(['id' => $this->acme, 'name' => 'Again']));

        expect(fn () => app(RoleService::class)->update(($this->role)('Manager'), ['name' => 'Manager', 'description' => 'Ours', 'permissions' => []]))
            ->toThrow(UniqueConstraintViolationException::class)
            ->and(($this->saved)())->toBe($before);
    });

    test('a shared role on another guard blocks its name', function () {
        ($this->insertRole)('Support', ['guard_name' => 'api']);

        ($this->create)('Support')->assertHasErrors('name');
        ($this->edit)(($this->role)('Employee'), ['name' => 'Support'])->assertHasErrors('name');
    });
});
