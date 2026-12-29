<?php

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\QueryException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;
use VentureDrake\LaravelCrm\Http\Controllers\HostTeamController;
use VentureDrake\LaravelCrm\LaravelCrmServiceProvider;
use VentureDrake\LaravelCrm\Models\Lead;
use VentureDrake\LaravelCrm\Observers\TeamObserver;
use VentureDrake\LaravelCrm\Support\CrmPermissions;
use VentureDrake\LaravelCrm\Support\HostTeams;
use VentureDrake\LaravelCrm\Tests\Stubs\AuthScopedHostTeam;
use VentureDrake\LaravelCrm\Tests\Stubs\HostMembership;
use VentureDrake\LaravelCrm\Tests\Stubs\HostTeam;
use VentureDrake\LaravelCrm\Tests\Stubs\HostTeamGuardingOwner;
use VentureDrake\LaravelCrm\Tests\Stubs\HostTeamNamedAfterOwner;
use VentureDrake\LaravelCrm\Tests\Stubs\HostTeamWithOwnCreate;
use VentureDrake\LaravelCrm\Tests\Stubs\ScopedHostTeam;
use VentureDrake\LaravelCrm\Tests\Stubs\SoftDeletingHostTeam;
use VentureDrake\LaravelCrm\Tests\Stubs\User;
use VentureDrake\LaravelCrm\Tests\Stubs\UserListingTeams;
use VentureDrake\LaravelCrm\Tests\Stubs\UserOwningAuthScopedTeams;
use VentureDrake\LaravelCrm\Tests\Stubs\UserOwningHostTeams;
use VentureDrake\LaravelCrm\Tests\Stubs\UserWithCompanyTeams;
use VentureDrake\LaravelCrm\Tests\Stubs\UserWithMemberships;

/**
 * laravelcrm:update on a teams install keeps each team's own changes to its
 * roles, and finds the host's Team model wherever it is.
 */
function globalRole(string $name): object
{
    return DB::table('roles')->where('name', $name)->whereNull('team_id')->first();
}

function dbUpdate1201(): int
{
    return (int) DB::table('crm_settings')->where('name', 'db_update_1201')->value('value');
}

beforeEach(function () {
    $this->enableTeams();
    $this->team = $this->createTeam('Acme');
});

// -----------------------------------------------------------------------
// Roles
// -----------------------------------------------------------------------

test('a team role gets the CRM permissions of its global role when it is created', function () {
    $this->installCrm();

    expect($this->rolePermissions('Manager', $this->team))->toBe($this->rolePermissions('Manager'))
        ->and($this->rolePermissions('Manager'))->not->toBeEmpty();
});

test('a permission removed from a team role stays removed', function () {
    $this->installCrm();
    $this->revokeFromRole('Manager', 'delete crm leads', $this->team);

    expect($this->runUpdate())->toBe(0, $this->output)
        ->and($this->rolePermissions('Manager', $this->team))->not->toContain('delete crm leads');
});

test('a team whose creation is cut off while its roles are copied gets them from the next update', function () {
    $this->installCrm();
    app()->register(LaravelCrmServiceProvider::class, true);
    // Owner is whole by then, and Admin is not.
    $permission = DB::table('permissions')->where('name', 'view crm leads')->value('id');
    $this->failInserts('role_has_permissions', "NEW.permission_id = {$permission} AND NEW.role_id = (SELECT id FROM roles WHERE name = 'Admin' AND team_id IS NOT NULL ORDER BY id DESC LIMIT 1)");

    expect(fn () => HostTeam::create(['name' => 'Globex']))->toThrow(QueryException::class);
    $team = DB::table('teams')->where('name', 'Globex')->value('id');
    expect(DB::table('roles')->where('team_id', $team)->count())->toBe(0);

    $this->stopFailingInserts();
    expect($this->runUpdate())->toBe(0, $this->output);

    foreach (['Owner', 'Admin', 'Manager', 'Employee'] as $role) {
        expect($this->rolePermissions($role, $team))->toBe($this->rolePermissions($role));
    }
});

test('a new permission reaches existing team roles, but only where the global role holds it', function () {
    $this->installCrm();
    $this->forgetPermission('manage crm feature statuses');

    expect($this->runUpdate())->toBe(0, $this->output)
        ->and($this->rolePermissions('Manager', $this->team))->toContain('manage crm feature statuses')
        ->and($this->rolePermissions('Employee', $this->team))->not->toContain('manage crm feature statuses');
});

test('a host permission on a global role is not copied to the teams', function () {
    $this->installCrm();
    $permission = Permission::create(['name' => 'manage payroll']);
    DB::table('role_has_permissions')->insert(['permission_id' => $permission->id, 'role_id' => globalRole('Manager')->id]);
    $newTeam = $this->createTeam('Globex');

    expect($this->runUpdate())->toBe(0, $this->output)
        ->and($this->rolePermissions('Manager', $this->team))->not->toContain('manage payroll')
        ->and($this->rolePermissions('Manager', $newTeam))->toContain('view crm leads')
        ->and($this->rolePermissions('Manager', $newTeam))->not->toContain('manage payroll');
});

test('laravelcrm:permissions run by hand does not copy a host permission either', function () {
    $this->installCrm();
    $permission = Permission::create(['name' => 'manage payroll']);
    DB::table('role_has_permissions')->insert(['permission_id' => $permission->id, 'role_id' => globalRole('Owner')->id]);

    expect(Artisan::call('laravelcrm:permissions'))->toBe(0)
        ->and($this->rolePermissions('Owner', $this->team))->not->toContain('manage payroll');
});

test('whoever creates a team does not get the host permissions of the global roles', function () {
    $this->installCrm();
    app()->register(LaravelCrmServiceProvider::class, true);
    // Up to 2.7.9 every update granted Owner and Admin the whole table.
    $permission = Permission::create(['name' => 'manage payroll']);
    foreach (['Owner', 'Admin'] as $role) {
        DB::table('role_has_permissions')->insert(['permission_id' => $permission->id, 'role_id' => globalRole($role)->id]);
    }

    $this->actingAs(User::create(['name' => 'Ann', 'email' => 'ann@example.com', 'password' => 'secret']));
    $team = HostTeam::create(['name' => 'Globex'])->id;

    expect($this->rolePermissions('Owner', $team))->toContain('view crm leads')->not->toContain('manage payroll')
        ->and($this->rolePermissions('Admin', $team))->toContain('view crm leads')->not->toContain('manage payroll');
});

test('a team role with an edited description is still recognised', function () {
    $this->installCrm();
    DB::table('roles')->where(['name' => 'Manager', 'team_id' => $this->team])->update(['description' => 'Our managers']);
    $this->forgetPermission('manage crm feature statuses');

    expect($this->runUpdate())->toBe(0, $this->output)
        ->and(DB::table('roles')->where(['name' => 'Manager', 'team_id' => $this->team])->pluck('description')->all())->toBe(['Our managers'])
        ->and($this->rolePermissions('Manager', $this->team))->toContain('manage crm feature statuses')
        // Roles after the edited one are reached too.
        ->and($this->rolePermissions('Admin', $this->team))->toContain('manage crm feature statuses');
});

test('a host role with the name of a CRM role is skipped with a warning', function () {
    $this->installCrm();
    $newTeam = $this->createTeam('Globex');
    $hostRole = DB::table('roles')->insertGetId([
        'name' => 'Admin', 'guard_name' => globalRole('Admin')->guard_name, 'team_id' => $newTeam, 'crm_role' => 0,
    ]);

    expect($this->runUpdate())->toBe(0, $this->output)
        ->and(DB::table('role_has_permissions')->where('role_id', $hostRole)->count())->toBe(0)
        ->and($this->rolePermissions('Employee', $newTeam))->toContain('view crm leads')
        ->and($this->output)->toContain('Globex');
});

test('permissions a failed copy did not deliver are delivered by the next update', function () {
    $this->installCrm();
    $this->forgetPermission('manage crm feature statuses');

    $this->failInserts('role_has_permissions', 'NEW.role_id = '.DB::table('roles')->where(['name' => 'Manager', 'team_id' => $this->team])->value('id'));
    expect($this->runUpdate())->toBe(0, $this->output)
        ->and($this->output)->toContain('laravelcrm:permissions')
        ->and($this->rolePermissions('Manager', $this->team))->not->toContain('manage crm feature statuses');

    $this->stopFailingInserts();
    expect($this->runUpdate())->toBe(0, $this->output)
        ->and($this->rolePermissions('Manager', $this->team))->toContain('manage crm feature statuses');

    // Delivered once: taking it away afterwards sticks.
    $this->revokeFromRole('Manager', 'manage crm feature statuses', $this->team);
    expect($this->runUpdate())->toBe(0, $this->output)
        ->and($this->rolePermissions('Manager', $this->team))->not->toContain('manage crm feature statuses');
});

test('a team that an earlier release never gave a permission to gets it', function () {
    $this->installCrm();
    $reached = $this->createTeam('Globex');
    $this->installCrm();

    // 2.7.9 granted it to the global roles, then stopped before this team.
    foreach (['Owner', 'Admin', 'Manager'] as $role) {
        $this->revokeFromRole($role, 'manage crm feature statuses', $this->team);
    }
    $this->revokeFromRole('Manager', 'manage crm feature statuses', $reached);

    expect($this->runUpdate())->toBe(0, $this->output)
        ->and($this->rolePermissions('Owner', $this->team))->toContain('manage crm feature statuses')
        ->and($this->rolePermissions('Admin', $this->team))->toContain('manage crm feature statuses')
        ->and($this->rolePermissions('Manager', $this->team))->toContain('manage crm feature statuses')
        ->and($this->rolePermissions('Employee', $this->team))->not->toContain('manage crm feature statuses')
        // This team was reached, so its Manager lost it on purpose.
        ->and($this->rolePermissions('Manager', $reached))->not->toContain('manage crm feature statuses');
});

test('a permission that no role was ever given reaches the teams as well', function () {
    $this->installCrm();
    $id = DB::table('permissions')->where('name', 'manage crm feature statuses')->value('id');
    DB::table('role_has_permissions')->where('permission_id', $id)->delete();

    expect($this->runUpdate())->toBe(0, $this->output)
        ->and($this->rolePermissions('Owner', $this->team))->toContain('manage crm feature statuses')
        ->and($this->rolePermissions('Manager', $this->team))->toContain('manage crm feature statuses')
        ->and($this->rolePermissions('Employee', $this->team))->not->toContain('manage crm feature statuses');
});

test('a team whose name cannot be read keeps nothing from the other teams', function () {
    config(['laravel-crm.host_team_model' => HostTeamNamedAfterOwner::class]);
    $this->installCrm();
    $this->forgetPermission('manage crm feature statuses');

    expect($this->runUpdate())->toBe(0, $this->output)
        ->and($this->output)->not->toContain('did not finish')
        ->and($this->rolePermissions('Manager', $this->team))->toContain('manage crm feature statuses')
        ->and(Artisan::call('laravelcrm:labels'))->toBe(0)
        ->and(Artisan::output())->toContain('Acme');
});

test('a failed copy to one team gives another team nothing back', function () {
    $this->installCrm();
    $failing = $this->createTeam('Globex');
    $this->installCrm();
    $this->forgetPermission('manage crm feature statuses');

    $this->failInserts('role_has_permissions', 'NEW.role_id = '.DB::table('roles')->where(['name' => 'Manager', 'team_id' => $failing])->value('id'));
    expect($this->runUpdate())->toBe(0, $this->output)
        ->and($this->rolePermissions('Manager', $this->team))->toContain('manage crm feature statuses');
    $this->stopFailingInserts();

    $this->revokeFromRole('Manager', 'manage crm feature statuses', $this->team);

    expect($this->runUpdate())->toBe(0, $this->output)
        ->and($this->rolePermissions('Manager', $this->team))->not->toContain('manage crm feature statuses')
        ->and($this->rolePermissions('Manager', $failing))->toContain('manage crm feature statuses');
});

test('roles reach teams that a global scope hides from the console', function () {
    config(['laravel-crm.host_team_model' => ScopedHostTeam::class]);
    $this->installCrm();

    expect($this->rolePermissions('Manager', $this->team))->toBe($this->rolePermissions('Manager'))->not->toBeEmpty();
});

test('roles reach the teams table when no team model is found', function () {
    config(['laravel-crm.host_team_model' => null]);
    $this->installCrm();

    expect($this->rolePermissions('Manager', $this->team))->toBe($this->rolePermissions('Manager'))->not->toBeEmpty();
});

test('laravelcrm:permissions run by hand still copies everything', function () {
    $this->installCrm();
    $this->revokeFromRole('Manager', 'delete crm leads', $this->team);

    expect(Artisan::call('laravelcrm:permissions'))->toBe(0)
        ->and($this->rolePermissions('Manager', $this->team))->toContain('delete crm leads');
});

// -----------------------------------------------------------------------
// Finding the host's Team model
// -----------------------------------------------------------------------

test('existing teams on a custom team model are backfilled', function () {
    $this->installCrm();

    expect(DB::table('crm_pipelines')->where('team_id', $this->team)->count())->toBeGreaterThan(0)
        ->and(DB::table('crm_labels')->where('team_id', $this->team)->count())->toBeGreaterThan(0)
        ->and(dbUpdate1201())->toBe(1);
});

test('the team model is found through the user model', function () {
    config(['laravel-crm.host_team_model' => null, 'auth.providers.users.model' => UserOwningHostTeams::class]);

    $this->installCrm();

    expect(DB::table('crm_pipelines')->where('team_id', $this->team)->count())->toBeGreaterThan(0);
});

test('the tenant is the model of currentTeam(), whatever ownedTeams() is', function () {
    config(['laravel-crm.host_team_model' => null, 'auth.providers.users.model' => UserWithMemberships::class]);
    Schema::create('memberships', function (Blueprint $table) {
        $table->id();
        $table->unsignedBigInteger('user_id');
        $table->timestamps();
    });
    $this->installCrm();
    app()->register(LaravelCrmServiceProvider::class, true);

    expect(DB::table('crm_pipelines')->where('team_id', $this->team)->count())->toBeGreaterThan(0);

    // A membership with the id of a tenant gives nobody a role in it.
    $this->actingAs($user = UserWithMemberships::create(['name' => 'Ann', 'email' => 'ann@example.com', 'password' => 'secret']));
    $membership = HostMembership::create(['user_id' => $user->id]);

    expect($membership->id)->toBe($this->team)
        ->and(DB::table('model_has_roles')->count())->toBe(0);

    $team = HostTeam::create(['name' => 'Globex'])->id;

    expect(DB::table('crm_pipelines')->where('team_id', $team)->count())->toBeGreaterThan(0)
        ->and(DB::table('model_has_roles')->where('team_id', $team)->pluck('model_id')->all())->toEqual([$user->id]);
});

test('a team made in the CRM is the tenant, whatever ownedTeams() is', function (string $userModel) {
    config(['laravel-crm.host_team_model' => null, 'auth.providers.users.model' => $userModel]);
    Schema::create('memberships', function (Blueprint $table) {
        $table->id();
        $table->unsignedBigInteger('user_id');
        $table->string('name')->nullable();
        $table->timestamps();
    });
    $this->installCrm();
    app()->register(LaravelCrmServiceProvider::class, true);

    $user = $userModel::create(['name' => 'Ann', 'email' => 'ann@example.com', 'password' => 'secret']);
    $request = Request::create('/crm/new-team', 'POST', ['name' => 'Globex']);
    $request->setUserResolver(fn () => $user);
    $this->actingAs($user);

    app(HostTeamController::class)->store($request);

    $team = DB::table('teams')->where('name', 'Globex')->first();

    expect($team)->not->toBeNull()
        ->and((int) $team->user_id)->toBe($user->id)
        ->and((int) $user->fresh()->current_team_id)->toBe($team->id)
        ->and(DB::table('memberships')->count())->toBe(0)
        ->and(DB::table('model_has_roles')->pluck('team_id')->all())->toEqual([$team->id]);
})->with([
    'ownedTeams() has the teams' => UserOwningHostTeams::class,
    'ownedTeams() has memberships' => UserWithMemberships::class,
]);

test('a team made in the CRM goes through the team model, and gets its owner', function (string $teamModel, string $name) {
    config(['laravel-crm.host_team_model' => $teamModel]);
    $this->installCrm();

    // No ownedTeams() to create it through.
    $user = User::create(['name' => 'Ann', 'email' => 'ann@example.com', 'password' => 'secret']);
    $request = Request::create('/crm/new-team', 'POST', ['name' => 'Globex']);
    $request->setUserResolver(fn () => $user);
    $this->actingAs($user);

    app(HostTeamController::class)->store($request);

    $team = DB::table('teams')->where('name', $name)->first();

    expect($team)->not->toBeNull()
        ->and((int) $team->user_id)->toBe($user->id)
        ->and((int) $user->fresh()->current_team_id)->toBe($team->id);
})->with([
    'a create() of its own' => [HostTeamWithOwnCreate::class, 'Globex Ltd'],
    'an owner column that is not fillable' => [HostTeamGuardingOwner::class, 'Globex'],
]);

test('a team model setting that cannot be a team is ignored', function (string $class) {
    config(['laravel-crm.host_team_model' => $class, 'auth.providers.users.model' => UserOwningHostTeams::class]);
    $this->installCrm();
    app()->register(LaravelCrmServiceProvider::class, true);

    $team = HostTeam::create(['name' => 'Globex'])->id;

    expect(DB::table('crm_pipelines')->where('team_id', $this->team)->count())->toBeGreaterThan(0)
        ->and(DB::table('crm_pipelines')->where('team_id', $team)->count())->toBeGreaterThan(0);
})->with([
    'abstract' => [Model::class],
    'not a model' => [stdClass::class],
]);

test('an ownedTeams() that names no model does not stop the update', function (string $userModel) {
    config(['laravel-crm.host_team_model' => null, 'auth.providers.users.model' => $userModel]);

    expect($this->runUpdate())->toBe(0, $this->output)
        ->and($this->output)->toContain('LARAVEL_CRM_HOST_TEAM_MODEL');
})->with(['not a relation' => UserListingTeams::class, 'throws on a blank user' => UserWithCompanyTeams::class]);

test('a team model that is ahead of its table does not stop the update', function () {
    config(['laravel-crm.host_team_model' => SoftDeletingHostTeam::class]);
    $this->installCrm();
    $missed = $this->createTeam('Globex');

    expect($this->runUpdate())->toBe(0, $this->output)
        ->and(DB::table('crm_pipelines')->where('team_id', $missed)->count())->toBeGreaterThan(0)
        ->and(dbUpdate1201())->toBe(1);
});

test('a teams table that does not exist yet leaves the backfill pending', function (?int $marker) {
    if ($marker !== null) {
        $this->installCrm();
        DB::table('crm_settings')->where('name', 'db_update_1201')->update(['value' => $marker]);
    }
    Schema::rename('teams', 'teams_pending');

    expect($this->runUpdate())->toBe(0, $this->output)
        ->and($this->output)->toContain('Your teams could not be read')
        ->and($this->output)->toContain('php artisan migrate')
        ->and(dbUpdate1201())->toBe(0);

    Schema::rename('teams_pending', 'teams');
    $missed = $this->createTeam('Globex');

    expect($this->runUpdate())->toBe(0, $this->output)
        ->and(DB::table('crm_pipelines')->where('team_id', $missed)->count())->toBeGreaterThan(0)
        ->and(dbUpdate1201())->toBe(1);
})->with(['new install' => null, 'marked as done' => 1]);

test('laravelcrm:install finishes when the teams table does not exist yet', function () {
    $this->installCrm();
    User::create(['name' => 'Ann', 'email' => 'ann@example.com', 'password' => 'secret'])->forceFill(['crm_access' => 1])->save();
    Schema::rename('teams', 'teams_pending');

    $exitCode = Artisan::call('laravelcrm:install', ['--production' => true, '--no-interaction' => true]);
    $output = Artisan::output();

    expect($exitCode)->toBe(0, $output)
        ->and($output)->toContain('Your teams could not be read')
        ->and(dbUpdate1201())->toBe(0);
});

test('an install marked as done without a team model is told so', function () {
    // What 2.7.9 left behind: the marker set, and no team seeded.
    config(['laravel-crm.host_team_model' => null]);
    $this->installCrm();
    DB::table('crm_settings')->where('name', 'db_update_1201')->update(['value' => 1]);

    expect($this->runUpdate())->toBe(0, $this->output)
        ->and($this->output)->toContain('LARAVEL_CRM_HOST_TEAM_MODEL')
        ->and(dbUpdate1201())->toBe(0);
});

test('the backfill stays pending when no team model is found', function () {
    config(['laravel-crm.host_team_model' => null]);

    expect($this->runUpdate())->toBe(0, $this->output)
        ->and($this->output)->toContain('LARAVEL_CRM_HOST_TEAM_MODEL')
        ->and(dbUpdate1201())->toBe(0);

    config(['laravel-crm.host_team_model' => HostTeam::class]);

    expect($this->runUpdate())->toBe(0, $this->output)
        ->and(DB::table('crm_pipelines')->where('team_id', $this->team)->count())->toBeGreaterThan(0)
        ->and(dbUpdate1201())->toBe(1);
});

test('a host already marked as backfilled without a team model is repaired', function () {
    $this->installCrm();
    DB::table('crm_pipelines')->whereNotNull('team_id')->delete();
    DB::table('crm_pipeline_stages')->whereNotNull('team_id')->delete();

    expect(dbUpdate1201())->toBe(1)
        ->and($this->runUpdate())->toBe(0, $this->output)
        ->and(DB::table('crm_pipelines')->where('team_id', $this->team)->count())->toBeGreaterThan(0);
});

test('a backfill that fails halfway is finished by the next update', function () {
    $second = $this->createTeam('Globex');
    $this->installCrm();
    DB::table('crm_pipelines')->whereNotNull('team_id')->delete();
    DB::table('crm_pipeline_stages')->whereNotNull('team_id')->delete();

    $this->failInserts('crm_pipelines', 'NEW.team_id = '.$second);
    expect(fn () => $this->runUpdate())->toThrow(QueryException::class)
        ->and(DB::table('crm_pipelines')->where('team_id', $this->team)->count())->toBeGreaterThan(0)
        ->and(dbUpdate1201())->toBe(0);

    $this->stopFailingInserts();
    expect($this->runUpdate())->toBe(0, $this->output)
        ->and(DB::table('crm_pipelines')->where('team_id', $second)->count())->toBeGreaterThan(0)
        ->and(dbUpdate1201())->toBe(1);
});

test('a team that was missed while others were seeded is repaired', function () {
    $this->installCrm();
    $missed = $this->createTeam('Globex');

    expect($this->runUpdate())->toBe(0, $this->output)
        ->and(DB::table('crm_pipelines')->where('team_id', $missed)->count())->toBeGreaterThan(0)
        ->and(DB::table('crm_labels')->where('team_id', $missed)->count())->toBeGreaterThan(0);
});

test('a team that deleted its pipelines does not get them back', function () {
    $this->installCrm();
    DB::table('crm_pipelines')->where('team_id', $this->team)->update(['deleted_at' => now()]);
    $pipelines = DB::table('crm_pipelines')->count();

    expect($this->runUpdate())->toBe(0, $this->output)
        ->and(DB::table('crm_pipelines')->count())->toBe($pipelines);
});

test('a team with only a pipeline of the host\'s own is given the others, once', function () {
    $this->installCrm();
    $complete = DB::table('crm_pipelines')->where('team_id', $this->team)->pluck('model')->sort()->values()->all();

    // As 2.7.9 left it: a hook of the host's added one pipeline, the CRM
    // nothing, and the backfill was marked as done.
    $own = DB::table('crm_pipelines')->where('team_id', $this->team)->orderBy('id')->value('id');
    DB::table('crm_pipelines')->where('id', $own)->update(['name' => 'Ours']);
    DB::table('crm_pipeline_stages')->where('team_id', $this->team)->where('pipeline_id', '!=', $own)->delete();
    DB::table('crm_pipelines')->where('team_id', $this->team)->where('id', '!=', $own)->delete();
    DB::table('crm_labels')->where('team_id', $this->team)->delete();
    expect(dbUpdate1201())->toBe(1);

    expect($this->runUpdate())->toBe(0, $this->output)
        ->and(DB::table('crm_pipelines')->where('team_id', $this->team)->pluck('model')->sort()->values()->all())->toBe($complete)
        ->and(DB::table('crm_pipelines')->where('id', $own)->value('name'))->toBe('Ours')
        ->and(DB::table('crm_labels')->where('team_id', $this->team)->count())->toBeGreaterThan(0)
        ->and(dbUpdate1201())->toBe(1);

    expect($this->runUpdate())->toBe(0, $this->output)
        ->and($this->output)->not->toContain('Back-filling per-team CRM data');
});

test('a deleted global pipeline does not bring the backfill back on every update', function () {
    $this->installCrm();
    DB::table('crm_pipelines')->whereNull('team_id')->limit(1)->update(['deleted_at' => now()]);

    expect($this->runUpdate())->toBe(0, $this->output)
        ->and($this->output)->not->toContain('Back-filling per-team CRM data');
});

test('a deleted global pipeline is not copied next to the live one that replaced it', function () {
    $this->installCrm();
    $default = DB::table('crm_pipelines')->whereNull('team_id')->where('model', Lead::class)->value('id');
    expect(DB::table('crm_pipelines')->where('id', $default)->update(['deleted_at' => now()]))->toBe(1);
    $own = DB::table('crm_pipelines')->insertGetId(['external_id' => 'own', 'name' => 'Ours', 'model' => Lead::class]);
    DB::table('crm_pipeline_stages')->insert(['external_id' => 'demo', 'name' => 'Demo', 'pipeline_id' => $own]);

    // One team the update has to seed, and one seeded when it is created.
    DB::table('crm_pipelines')->where('team_id', $this->team)->delete();
    expect($this->runUpdate())->toBe(0, $this->output);
    app()->register(LaravelCrmServiceProvider::class, true);
    $new = HostTeam::create(['name' => 'Initech'])->id;

    foreach ([$this->team, $new] as $team) {
        $pipelines = DB::table('crm_pipelines')->where('team_id', $team)->where('model', Lead::class)->get();

        expect($pipelines->pluck('name')->all())->toBe(['Ours'])
            ->and(DB::table('crm_pipeline_stages')->where('pipeline_id', $pipelines[0]->id)->pluck('name')->all())->toBe(['Demo']);
    }

    expect($this->runUpdate())->toBe(0, $this->output)
        ->and($this->output)->not->toContain('Back-filling per-team CRM data');
});

test('a new team on a custom team model gets its CRM data when it is created', function (bool $signedIn) {
    $this->installCrm();
    // Boot again: the provider looked for the model before teams were on.
    app()->register(LaravelCrmServiceProvider::class, true);

    if ($signedIn) {
        $this->actingAs($user = User::create(['name' => 'Ann', 'email' => 'ann@example.com', 'password' => 'secret']));
    }

    $team = HostTeam::create(['name' => 'Globex'])->id;
    $owner = DB::table('roles')->where(['name' => 'Owner', 'team_id' => $team])->value('id');

    expect(DB::table('crm_pipelines')->where('team_id', $team)->count())->toBeGreaterThan(0)
        ->and(DB::table('crm_labels')->where('team_id', $team)->count())->toBeGreaterThan(0)
        ->and($this->rolePermissions('Manager', $team))->toBe($this->rolePermissions('Manager'))
        ->and(DB::table('model_has_roles')->where('role_id', $owner)->pluck('model_id')->all())
        ->toEqual($signedIn ? [$user->id] : []);
})->with(['signed in' => true, 'from the console' => false]);

test('a model that is not the one the CRM uses for teams gets no roles or CRM data', function (array $config) {
    $this->installCrm();
    config($config);
    Schema::create('sports_teams', function (Blueprint $table) {
        $table->id();
        $table->string('name');
        $table->timestamps();
    });
    $tenant = $this->createTeam('Globex');
    $this->actingAs(User::create(['name' => 'Ann', 'email' => 'ann@example.com', 'password' => 'secret']));

    // What the service provider does for App\Models\Team, whatever it is.
    $sportsTeam = (new class extends Model
    {
        protected $table = 'sports_teams';

        protected $guarded = [];
    })->forceFill(['id' => $tenant, 'name' => 'Under 12s']);
    $sportsTeam->save();
    app(TeamObserver::class)->created($sportsTeam);

    expect(DB::table('roles')->where('team_id', $tenant)->count())->toBe(0)
        ->and(DB::table('model_has_roles')->count())->toBe(0)
        ->and(DB::table('crm_pipelines')->where('team_id', $tenant)->count())->toBe(0)
        ->and(DB::table('crm_labels')->where('team_id', $tenant)->count())->toBe(0);
})->with([
    'configured' => [['laravel-crm.host_team_model' => HostTeam::class]],
    'through the user model' => [['laravel-crm.host_team_model' => null, 'auth.providers.users.model' => UserOwningHostTeams::class]],
]);

test('host teams get no copies while the CRM itself has teams off', function () {
    config(['laravel-crm.teams' => false]);
    $this->installCrm();
    $this->createTeam('Globex');

    expect($this->runUpdate())->toBe(0, $this->output)
        ->and(DB::table('crm_pipelines')->whereNotNull('team_id')->count())->toBe(0)
        ->and(DB::table('crm_labels')->whereNotNull('team_id')->count())->toBe(0);

    // Turned on later, every team gets its own.
    config(['laravel-crm.teams' => true]);
    expect($this->runUpdate())->toBe(0, $this->output)
        ->and(DB::table('crm_pipelines')->whereNotNull('team_id')->distinct()->count('team_id'))->toBe(2);
});

test('a team model with two names is seeded once', function () {
    $this->installCrm();
    // As the service provider does for App\Team. Not that name itself, which
    // would stay for every other test in this process.
    $default = new class extends HostTeams
    {
        protected static function defaultModel(): ?string
        {
            return HostTeam::class;
        }
    };
    class_alias(HostTeam::class, 'HostTeamAlias');
    config(['laravel-crm.host_team_model' => 'HostTeamAlias']);
    $this->mock(TeamObserver::class)->shouldNotReceive('created');

    // The provider observes the default model itself.
    $default::observeCustomModel();

    HostTeam::create(['name' => 'Globex']);
});

test('looking for a custom team model does not boot it before the user is known', function (array $config) {
    config($config);
    // What happens at the start of every request, before the session.
    app()->register(LaravelCrmServiceProvider::class, true);

    $this->actingAs($user = config('auth.providers.users.model')::create(['name' => 'Ann', 'email' => 'ann@example.com', 'password' => 'secret']));
    DB::table('teams')->insert(['name' => 'Globex', 'user_id' => $user->id]);

    expect(AuthScopedHostTeam::pluck('name')->all())->toBe(['Globex']);
})->with([
    'configured' => [['laravel-crm.host_team_model' => AuthScopedHostTeam::class]],
    'through the user model' => [['laravel-crm.host_team_model' => null, 'auth.providers.users.model' => UserOwningAuthScopedTeams::class]],
]);

test('a new team is seeded when its model is found through the user model', function () {
    $this->installCrm();
    config(['laravel-crm.host_team_model' => null, 'auth.providers.users.model' => UserOwningHostTeams::class]);
    app()->register(LaravelCrmServiceProvider::class, true);

    $team = HostTeam::create(['name' => 'Globex'])->id;

    expect(DB::table('crm_pipelines')->where('team_id', $team)->count())->toBeGreaterThan(0);
});

test('a role the host gives a new team is kept', function () {
    $this->installCrm();
    app()->register(LaravelCrmServiceProvider::class, true);
    HostTeam::created(fn ($team) => DB::table('roles')->insert([
        'name' => 'Admin', 'guard_name' => 'web', 'team_id' => $team->id, 'crm_role' => 0,
    ]));

    $team = HostTeam::create(['name' => 'Globex'])->id;

    expect(DB::table('roles')->where('team_id', $team)->orderBy('name')->pluck('crm_role', 'name')->all())
        ->toEqual(['Admin' => 0, 'Employee' => 1, 'Manager' => 1, 'Owner' => 1])
        ->and($this->rolePermissions('Admin', $team))->toBe([])
        ->and(DB::table('crm_pipelines')->where('team_id', $team)->count())->toBeGreaterThan(0);
});

test('a host that copies the CRM roles to a new team itself is not in the way', function () {
    $this->installCrm();
    app()->register(LaravelCrmServiceProvider::class, true);
    $this->actingAs($user = User::create(['name' => 'Ann', 'email' => 'ann@example.com', 'password' => 'secret']));
    HostTeam::created(function ($team) use ($user) {
        $owner = DB::table('roles')->insertGetId([
            'name' => 'Owner', 'guard_name' => 'web', 'team_id' => $team->id, 'crm_role' => 1, 'description' => 'Ours',
        ]);
        DB::table('model_has_roles')->insert([
            'role_id' => $owner, 'model_type' => $user->getMorphClass(), 'model_id' => $user->id, 'team_id' => $team->id,
        ]);
    });

    $team = HostTeam::create(['name' => 'Globex'])->id;

    expect(DB::table('roles')->where(['team_id' => $team, 'name' => 'Owner'])->pluck('description')->all())->toBe(['Ours'])
        ->and($this->rolePermissions('Owner', $team))->toBe($this->rolePermissions('Owner'))
        ->and(DB::table('model_has_roles')->where('team_id', $team)->count())->toBe(1);
});

test('a team that an interrupted backfill left incomplete gets the pipelines it lacks', function () {
    $this->installCrm();
    $complete = DB::table('crm_pipelines')->where('team_id', $this->team)->orderBy('id')->pluck('model')->all();
    $stages = DB::table('crm_pipeline_stages')->where('team_id', $this->team)->count();
    [$first, $second] = DB::table('crm_pipelines')->where('team_id', $this->team)->orderBy('id')->pluck('id')->all();

    // The first pipeline is whole and the team has edited it, the second has no
    // stages yet, and the others are missing.
    DB::table('crm_pipeline_stages')->where('pipeline_id', $first)->limit(1)->update(['name' => 'Our stage']);
    DB::table('crm_pipeline_stages')->where('team_id', $this->team)->where('pipeline_id', '!=', $first)->delete();
    DB::table('crm_pipelines')->where('team_id', $this->team)->whereNotIn('id', [$first, $second])->delete();
    DB::table('crm_settings')->where('name', 'db_update_1201')->update(['value' => 0]);
    $edited = DB::table('crm_pipeline_stages')->where('pipeline_id', $first)->orderBy('id')->pluck('name')->all();

    expect($this->runUpdate())->toBe(0, $this->output)
        ->and(DB::table('crm_pipelines')->where('team_id', $this->team)->orderBy('id')->pluck('model')->all())->toBe($complete)
        ->and(DB::table('crm_pipeline_stages')->where('team_id', $this->team)->count())->toBe($stages)
        ->and(DB::table('crm_pipeline_stages')->where('pipeline_id', $first)->orderBy('id')->pluck('name')->all())->toBe($edited);
});

test('a new team gets its CRM data when only the CRM has teams on', function () {
    config(['permission.teams' => false]);
    $this->installCrm();
    app()->register(LaravelCrmServiceProvider::class, true);
    $roles = DB::table('roles')->count();

    $team = HostTeam::create(['name' => 'Globex'])->id;

    expect(DB::table('roles')->count())->toBe($roles)
        ->and(DB::table('crm_pipelines')->where('team_id', $team)->count())->toBeGreaterThan(0);
});

test('team roles are copied when the roles table is named with its database on Laravel 11', function () {
    $this->installCrm();
    app()->register(LaravelCrmServiceProvider::class, true);
    config(['permission.table_names.roles' => 'main.roles']);
    app()->forgetInstance(PermissionRegistrar::class);

    // Laravel 11 looks for a table called `main.roles`, and finds none.
    Schema::swap(new class(Schema::getFacadeRoot())
    {
        public function __construct(private object $schema) {}

        public function __call(string $method, array $arguments)
        {
            return ! str_contains($arguments[0] ?? '', '.') && $this->schema->{$method}(...$arguments);
        }
    });

    $team = HostTeam::create(['name' => 'Globex'])->id;

    expect($this->rolePermissions('Manager', $team))->toBe($this->rolePermissions('Manager'))
        ->and($this->rolePermissions('Manager'))->not->toBeEmpty()
        ->and(CrmPermissions::granted())->not->toBeEmpty();

    $this->revokeFromRole('Manager', 'delete crm leads', $team);

    expect(Artisan::call('laravelcrm:permissions'))->toBe(0)
        ->and($this->rolePermissions('Manager', $team))->toContain('delete crm leads');
});

test('team roles are copied when the host has renamed the pivot keys', function () {
    config(['permission.column_names.role_pivot_key' => 'role_key', 'permission.column_names.permission_pivot_key' => 'permission_key']);
    app()->forgetInstance(PermissionRegistrar::class);
    $this->installCrm();
    app()->register(LaravelCrmServiceProvider::class, true);
    $this->actingAs(User::create(['name' => 'Ann', 'email' => 'ann@example.com', 'password' => 'secret']));

    $new = HostTeam::create(['name' => 'Globex'])->id;
    $held = fn (?int $team) => DB::table('role_has_permissions')
        ->where('role_key', DB::table('roles')->where(['name' => 'Manager', 'team_id' => $team])->value('id'))
        ->orderBy('permission_key')
        ->pluck('permission_key')
        ->all();

    expect($held(null))->not->toBeEmpty()
        ->and($held($this->team))->toBe($held(null))
        ->and($held($new))->toBe($held(null))
        ->and(DB::table('model_has_roles')->where('team_id', $new)->count())->toBe(1);
});

test('a team can be created before the CRM is installed', function (string $missing) {
    app()->register(LaravelCrmServiceProvider::class, true);

    if ($missing === 'the crm_role column') {
        $this->installCrm();
        DB::table('roles')->whereNotNull('team_id')->delete();
        Schema::table('roles', fn ($table) => $table->renameColumn('crm_role', 'crm_role_pending'));
    }

    $team = HostTeam::create(['name' => 'Globex'])->id;

    if ($missing === 'the crm_role column') {
        Schema::table('roles', fn ($table) => $table->renameColumn('crm_role_pending', 'crm_role'));
    }

    expect($this->runUpdate())->toBe(0, $this->output)
        ->and(DB::table('crm_labels')->where('team_id', $team)->count())->toBeGreaterThan(0)
        ->and(DB::table('crm_pipelines')->where('team_id', $team)->count())->toBeGreaterThan(0)
        ->and($this->rolePermissions('Manager', $team))->toBe($this->rolePermissions('Manager'))->not->toBeEmpty();
})->with(['every table', 'the crm_role column']);

test('turning teams on without the team_id column asks for migrate first', function (bool $crmTeams) {
    config(['permission.teams' => false, 'laravel-crm.teams' => false]);
    app()->forgetInstance(PermissionRegistrar::class);
    $this->installCrm();
    $before = $this->databaseRows();

    config(['permission.teams' => true, 'laravel-crm.teams' => $crmTeams]);
    app()->forgetInstance(PermissionRegistrar::class);
    // What permission:setup-teams writes.
    copy(
        dirname((new ReflectionClass(PermissionRegistrar::class))->getFileName(), 2).'/database/migrations/add_teams_fields.php.stub',
        $this->migrationsPath('2027_01_01_000000_add_teams_fields.php')
    );

    expect($this->runUpdate())->toBe(1)
        ->and($this->output)->toContain('no team_id column yet')
        ->and($this->output)->toContain('Run "php artisan migrate"')
        ->and($this->databaseRows())->toEqual($before)
        ->and(Artisan::call('migrate', ['--force' => true]))->toBe(0, Artisan::output())
        ->and($this->runUpdate())->toBe(0, $this->output)
        ->and(DB::table('roles')->whereNull('team_id')->where('crm_role', 1)->count())->toBe(4)
        ->and(DB::table('roles')->where('team_id', $this->team)->count())->toBe($crmTeams ? 4 : 0);
})->with(['the CRM and Spatie' => true, 'only Spatie' => false]);

test('an add_teams_fields that did nothing while teams were off can be made again', function () {
    config(['permission.teams' => false, 'laravel-crm.teams' => false]);
    app()->forgetInstance(PermissionRegistrar::class);
    $this->installCrm();

    // CRM releases up to 1.4.1 published it, and it ran without teams.
    $stub = dirname((new ReflectionClass(PermissionRegistrar::class))->getFileName(), 2).'/database/migrations/add_teams_fields.php.stub';
    copy($stub, $this->migrationsPath('2022_01_01_000000_add_teams_fields.php'));
    expect(Artisan::call('migrate', ['--force' => true]))->toBe(0);

    config(['permission.teams' => true, 'laravel-crm.teams' => true]);
    app()->forgetInstance(PermissionRegistrar::class);

    expect(Artisan::call('migrate', ['--force' => true]))->toBe(0)
        ->and($this->runUpdate())->toBe(1)
        ->and($this->output)->toContain('even if you have one of that name');

    // What permission:setup-teams writes.
    copy($stub, $this->migrationsPath('2027_01_01_000000_add_teams_fields.php'));

    expect(Artisan::call('migrate', ['--force' => true]))->toBe(0)
        ->and($this->runUpdate())->toBe(0, $this->output)
        ->and(DB::table('roles')->where('team_id', $this->team)->count())->toBe(4);
});

test('with teams off the backfill is marked as done', function () {
    config(['laravel-crm.teams' => false, 'permission.teams' => false, 'laravel-crm.host_team_model' => null]);

    $this->installCrm();

    expect(dbUpdate1201())->toBe(1);
});
