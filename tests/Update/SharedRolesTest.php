<?php

use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role as SpatieRole;
use Spatie\Permission\PermissionRegistrar;
use Symfony\Component\HttpFoundation\Response;
use VentureDrake\LaravelCrm\Database\Seeders\LaravelCrmSampleDataSeeder;
use VentureDrake\LaravelCrm\Events\RoleReplaced;
use VentureDrake\LaravelCrm\Http\Middleware\HasCrmAccess;
use VentureDrake\LaravelCrm\LaravelCrmServiceProvider;
use VentureDrake\LaravelCrm\Livewire\Settings\Permissions\RoleCreate;
use VentureDrake\LaravelCrm\Livewire\Settings\Permissions\RoleEdit;
use VentureDrake\LaravelCrm\Livewire\Settings\Permissions\RoleIndex;
use VentureDrake\LaravelCrm\Livewire\Settings\Permissions\RoleShow;
use VentureDrake\LaravelCrm\Livewire\Users\UserEdit;
use VentureDrake\LaravelCrm\Livewire\Users\UserIndex;
use VentureDrake\LaravelCrm\Models\Role;
use VentureDrake\LaravelCrm\Services\RoleService;
use VentureDrake\LaravelCrm\Support\SharedRoles;
use VentureDrake\LaravelCrm\Tests\Stubs\HostTeam;
use VentureDrake\LaravelCrm\Tests\Stubs\UserWithSpatieRoles;

/*
 * Teams share one row for each default role, and get a copy only of a role
 * they change.
 */
beforeEach(function () {
    $this->enableTeams();
    config(['auth.providers.users.model' => UserWithSpatieRoles::class]);
    $this->installCrm();
    app()->register(LaravelCrmServiceProvider::class, true);

    $this->acme = $this->createTeam('Acme');
    $this->globex = $this->createTeam('Globex');
    $this->role = fn (string $name, ?int $team = null) => Role::where(['name' => $name, 'team_id' => $team])->first();
    $this->permission = fn (string $name) => DB::table('permissions')->where('name', $name)->value('id');

    // Save the edit form with some permissions added and removed.
    $this->edit = function (Role $role, array $add = [], array $remove = [], array $fields = []) {
        $form = Livewire::test(RoleEdit::class, ['role' => $role]);
        $ids = collect($form->get('permissions'))
            ->merge(array_map($this->permission, $add))
            ->diff(array_map($this->permission, $remove))
            ->map(fn ($id) => (string) $id)->values()->all();

        return $form->set('permissions', $ids)->set($fields)->call('save');
    };
    $this->invite = fn (int $team, int $role, ?string $accepted = null) => DB::table('crm_user_invitations')->insertGetId([
        'external_id' => uniqid(), 'code' => uniqid(), 'email' => 'invited@example.com', 'team_id' => $team, 'role_id' => $role, 'accepted_at' => $accepted,
    ]);
    $this->invitedTo = fn (int $id) => DB::table('crm_user_invitations')->where('id', $id)->value('role_id');
});

// -----------------------------------------------------------------------
// New teams
// -----------------------------------------------------------------------

test('whoever creates a team holds the shared Owner role there, and nowhere else', function () {
    $ann = $this->actingInTeam($this->createMember($this->acme));
    $team = HostTeam::create(['name' => 'Initech'])->id;
    $ann->forceFill(['current_team_id' => $team])->save();

    expect(DB::table('roles')->whereNotNull('team_id')->count())->toBe(0)
        ->and($this->assignedRoles($ann, $team))->toBe([($this->role)('Owner')->id])
        ->and($this->actingInTeam($ann)->hasRole('Owner'))->toBeTrue()
        ->and(auth()->user()->can('delete crm roles'))->toBeTrue();

    $ann->forceFill(['current_team_id' => $this->acme])->save();

    expect($this->actingInTeam($ann)->hasRole('Owner'))->toBeFalse()
        ->and(auth()->user()->can('view crm leads'))->toBeFalse();
});

test('the CRM makes the owner of a team its Owner, in that team', function () {
    $ann = $this->createMember($this->acme);
    DB::table('teams')->where('id', $this->acme)->update(['user_id' => $ann->id]);
    $this->actingInTeam($ann);
    // Whatever team Spatie was left on.
    app(PermissionRegistrar::class)->setPermissionsTeamId($this->globex);

    app(HasCrmAccess::class)->handle(Request::create('/crm'), fn () => new Response);

    expect($this->assignedRoles($ann, $this->acme))->toBe([($this->role)('Owner')->id])
        ->and($this->assignedRoles($ann, $this->globex))->toBe([]);
});

test('a role is looked up in the team first, by its exact name, and then among the shared ones', function () {
    $copy = $this->copyRolesToTeam($this->acme, ['Manager'])['Manager'];
    DB::table('roles')->insert(['name' => 'owner', 'guard_name' => 'web', 'crm_role' => 1, 'team_id' => $this->acme]);
    DB::table('roles')->insert(['name' => 'Admin', 'guard_name' => 'web', 'crm_role' => 0, 'team_id' => $this->acme]);

    expect(Role::resolveForTeam('Manager', $this->acme)->id)->toBe($copy)
        ->and(Role::resolveForTeam('Manager', $this->globex)->id)->toBe(($this->role)('Manager')->id)
        ->and(Role::resolveForTeam('Manager', null)->id)->toBe(($this->role)('Manager')->id)
        ->and(Role::resolveForTeam('Owner', $this->acme)->id)->toBe(($this->role)('Owner')->id)
        ->and(Role::resolveForTeam('Admin', $this->acme)->id)->toBe(($this->role)('Admin')->id)
        ->and(Role::resolveForTeam('Manager', $this->acme, 'api'))->toBeNull()
        ->and(Role::crm()->visibleToTeam($this->globex)->pluck('name')->sort()->values()->all())->toBe(['Admin', 'Employee', 'Manager', 'Owner'])
        ->and(Role::crm()->visibleToTeam($this->acme)->pluck('id')->all())->toContain($copy)->not->toContain(($this->role)('Manager')->id);

    // A role given now would count in every team.
    config(['permission.teams' => false]);
    expect(Role::resolveForTeam('Owner', $this->acme))->toBeNull();
});

// -----------------------------------------------------------------------
// Customising a shared role
// -----------------------------------------------------------------------

test('changing a shared role gives the team a copy, and other teams notice nothing', function () {
    $owner = $this->createMember($this->acme, 'Owner');
    $manager = $this->createMember($this->acme, 'Manager', 'Bob');
    $other = $this->createMember($this->globex, 'Manager', 'Cy');
    $shared = ($this->role)('Manager');
    $before = $this->rolePermissions('Manager');
    $open = ($this->invite)($this->acme, $shared->id);
    $accepted = ($this->invite)($this->acme, $shared->id, '2026-01-01');
    $theirs = ($this->invite)($this->globex, $shared->id);
    $events = [];
    Event::listen(RoleReplaced::class, function (RoleReplaced $event) use (&$events) {
        $events[] = [$event->fromRoleId, $event->toRoleId, $event->teamId];
    });

    $this->actingInTeam($owner);
    $form = ($this->edit)($shared, add: ['view crm roles'], remove: ['delete crm leads'], fields: ['description' => 'Ours'])->assertHasNoErrors();
    $copy = ($this->role)('Manager', $this->acme);

    $form->assertRedirect(route('laravel-crm.roles.show', $copy));
    expect($copy->description)->toBe('Ours')
        ->and($this->rolePermissions('Manager', $this->acme))->toEqualCanonicalizing([...array_diff($before, ['delete crm leads']), 'view crm roles'])
        ->and($this->rolePermissions('Manager'))->toBe($before)
        ->and($shared->fresh()->description)->toBeNull()
        ->and($this->assignedRoles($manager, $this->acme))->toBe([$copy->id])
        ->and($this->assignedRoles($other, $this->globex))->toBe([$shared->id])
        ->and(($this->invitedTo)($open))->toBe($copy->id)
        ->and(($this->invitedTo)($accepted))->toBe($shared->id)
        ->and(($this->invitedTo)($theirs))->toBe($shared->id)
        ->and($events)->toBe([[$shared->id, $copy->id, $this->acme]])
        ->and($this->actingInTeam($manager)->can('delete crm leads'))->toBeFalse()
        ->and(auth()->user()->can('view crm roles'))->toBeTrue()
        ->and($this->actingInTeam($other)->can('delete crm leads'))->toBeTrue();
});

test('Admin can be customised, and Owner cannot', function () {
    $this->actingInTeam($this->createMember($this->acme, 'Owner'));

    ($this->edit)(($this->role)('Admin'), remove: ['delete crm leads'])->assertHasNoErrors();
    ($this->edit)(($this->role)('Owner'), remove: ['delete crm leads'])->assertForbidden();

    expect(($this->role)('Admin', $this->acme))->not->toBeNull()
        ->and(($this->role)('Owner', $this->acme))->toBeNull();
});

test('saving a shared role without a change keeps it shared', function () {
    $this->actingInTeam($this->createMember($this->acme, 'Owner'));

    ($this->edit)(($this->role)('Manager'))->assertHasNoErrors()->assertRedirect(route('laravel-crm.roles.show', ($this->role)('Manager')));

    expect(DB::table('roles')->whereNotNull('team_id')->count())->toBe(0);
});

test('a second change is made to the copy, also from a form opened before there was one', function () {
    $this->actingInTeam($this->createMember($this->acme, 'Owner'));
    $shared = ($this->role)('Manager');
    ($this->edit)($shared, remove: ['delete crm leads']);

    app(RoleService::class)->update($shared, [
        'name' => 'Manager', 'description' => 'Second', 'permissions' => [($this->permission)('view crm leads')],
    ]);

    expect(Role::where('team_id', $this->acme)->pluck('description')->all())->toBe(['Second'])
        ->and($this->rolePermissions('Manager', $this->acme))->toBe(['view crm leads']);
});

test('resetting a copy puts its users and invitations back on the shared role', function () {
    $this->actingInTeam($this->createMember($this->acme, 'Owner'));
    $shared = ($this->role)('Manager');
    $copy = $this->copyRolesToTeam($this->acme, ['Manager'])['Manager'];
    $this->revokeFromRole('Manager', 'delete crm leads', $this->acme);
    $manager = $this->createMember($this->acme, 'Manager', 'Bob');
    $accepted = ($this->invite)($this->acme, $copy, '2026-01-01');
    Event::fake([RoleReplaced::class]);

    Livewire::test(RoleShow::class, ['role' => Role::find($copy)])->call('delete', $copy)->assertRedirect(route('laravel-crm.roles.index'));

    expect(Role::find($copy))->toBeNull()
        ->and(DB::table('role_has_permissions')->where('role_id', $copy)->count())->toBe(0)
        ->and($this->assignedRoles($manager, $this->acme))->toBe([$shared->id])
        ->and(($this->invitedTo)($accepted))->toBe($shared->id)
        ->and($this->actingInTeam($manager)->can('delete crm leads'))->toBeTrue();
    Event::assertDispatched(fn (RoleReplaced $event) => [$event->fromRoleId, $event->toRoleId, $event->teamId] === [$copy, $shared->id, $this->acme]);
});

test('a shared role cannot be deleted', function () {
    $this->actingInTeam($this->createMember($this->acme, 'Owner'));

    Livewire::test(RoleIndex::class)->call('delete', ($this->role)('Employee')->id)->assertForbidden();

    expect(($this->role)('Employee'))->not->toBeNull();
});

test('a role the team made itself can be deleted while nobody holds it', function () {
    $this->actingInTeam($this->createMember($this->acme, 'Owner'));
    Livewire::test(RoleCreate::class)
        ->set(['name' => 'Support', 'permissions' => [(string) ($this->permission)('view crm leads')]])
        ->call('save')
        ->assertHasNoErrors();
    $role = ($this->role)('Support', $this->acme);
    $invitation = ($this->invite)($this->acme, $role->id);
    $bob = $this->createMember($this->acme, 'Support', 'Bob');

    expect($this->rolePermissions('Support', $this->acme))->toBe(['view crm leads']);

    Livewire::test(RoleIndex::class)->call('delete', $role->id);
    expect($role->fresh())->not->toBeNull();

    DB::table('model_has_roles')->where('model_id', $bob->id)->delete();
    Livewire::test(RoleIndex::class)->call('delete', $role->id);
    expect($role->fresh())->toBeNull()
        ->and(($this->invitedTo)($invitation))->toBeNull();
});

test('a role cannot take a name that is in use, in any case', function (string $name) {
    $this->actingInTeam($this->createMember($this->acme, 'Owner'));
    DB::table('roles')->insert(['name' => 'Support', 'guard_name' => 'web', 'crm_role' => 1, 'team_id' => $this->acme]);
    DB::table('roles')->insert(['name' => 'Sales', 'guard_name' => 'web', 'crm_role' => 1, 'team_id' => $this->acme]);

    Livewire::test(RoleCreate::class)->set('name', $name)->call('save')->assertHasErrors('name');
    ($this->edit)(($this->role)('Sales', $this->acme), fields: ['name' => $name])->assertHasErrors('name');
    ($this->edit)(($this->role)('Employee'), fields: ['name' => $name])->assertHasErrors('name');

    expect(Role::where('team_id', $this->acme)->orderBy('name')->pluck('name')->all())->toBe(['Sales', 'Support']);
})->with(['Owner', 'owner ', 'MANAGER', 'support']);

test('Owner stays reserved when the shared role is gone, and another team\'s names are free', function () {
    $this->actingInTeam($this->createMember($this->acme, 'Owner'));
    DB::table('roles')->where('name', 'Admin')->update(['crm_role' => 0]);
    DB::table('roles')->insert(['name' => 'Support', 'guard_name' => 'web', 'crm_role' => 1, 'team_id' => $this->globex]);

    Livewire::test(RoleCreate::class)->set('name', 'Support')->call('save')->assertHasNoErrors();
    ($this->edit)(($this->role)('Support', $this->acme), fields: ['name' => 'support'])->assertHasNoErrors();

    expect(Role::where('team_id', $this->acme)->pluck('name')->all())->toBe(['support']);
});

// -----------------------------------------------------------------------
// Permissions
// -----------------------------------------------------------------------

test('a tenant cannot see or give out the application\'s own permissions', function () {
    $payroll = Permission::create(['name' => 'manage payroll'])->id;
    $this->actingInTeam($this->createMember($this->acme, 'Owner'));

    Livewire::test(RoleCreate::class)->assertSee('view crm leads')->assertDontSee('manage payroll')
        ->set(['name' => 'Support', 'permissions' => [(string) $payroll]])
        ->call('save')
        ->assertHasErrors('permissions');
    ($this->edit)(($this->role)('Manager'), add: ['manage payroll'])->assertHasErrors('permissions');

    expect(DB::table('role_has_permissions')->where('permission_id', $payroll)->count())->toBe(0)
        ->and(DB::table('roles')->whereNotNull('team_id')->count())->toBe(0);
});

test('an application permission that the role has already is kept', function () {
    $payroll = Permission::create(['name' => 'manage payroll'])->id;
    DB::table('role_has_permissions')->insert(['permission_id' => $payroll, 'role_id' => ($this->role)('Manager')->id]);
    $this->actingInTeam($this->createMember($this->acme, 'Owner'));

    // The form does not list it, so a request may leave it out.
    ($this->edit)(($this->role)('Manager'), remove: ['manage payroll', 'delete crm leads'])->assertHasNoErrors();

    expect($this->rolePermissions('Manager', $this->acme))->toContain('manage payroll')->not->toContain('delete crm leads');
});

test('only an Owner can give a role permissions that they do not have themselves', function () {
    $this->copyRolesToTeam($this->acme, ['Admin']);
    $this->revokeFromRole('Admin', 'view crm updates', $this->acme);
    $this->actingInTeam($this->createMember($this->acme, 'Admin'));

    ($this->edit)(($this->role)('Employee'), add: ['view crm updates'])->assertHasErrors('permissions');
    Livewire::test(RoleCreate::class)
        ->set(['name' => 'Support', 'permissions' => [(string) ($this->permission)('view crm updates')]])
        ->call('save')
        ->assertHasErrors('permissions');
    expect(Role::where('team_id', $this->acme)->pluck('name')->all())->toBe(['Admin']);

    // What they hold they can give.
    ($this->edit)(($this->role)('Employee'), add: ['view crm roles'])->assertHasNoErrors();
    expect($this->rolePermissions('Employee', $this->acme))->toContain('view crm roles');

    // A reset would give it back to them.
    $admin = ($this->role)('Admin', $this->acme);
    Livewire::test(RoleIndex::class)->call('delete', $admin->id);
    expect($admin->fresh())->not->toBeNull();

    $this->actingInTeam($this->createMember($this->acme, 'Owner', 'Bob'));
    Livewire::test(RoleIndex::class)->call('delete', $admin->id);
    expect($admin->fresh())->toBeNull();
});

test('renaming a customised role cannot bring back a default role with more than the user holds', function () {
    $shared = ($this->role)('Admin');
    $bob = $this->createMember($this->acme, 'Admin', 'Bob');
    $this->actingInTeam($this->createMember($this->acme, 'Owner'));
    ($this->edit)($shared, remove: ['delete crm leads'])->assertHasNoErrors();
    $copy = ($this->role)('Admin', $this->acme);

    $this->actingInTeam($bob);
    ($this->edit)($copy, fields: ['name' => 'Old Admin'])->assertHasErrors('name');
    expect($copy->fresh()->name)->toBe('Admin')
        ->and(Role::assignableBy()->whereKey($shared->id)->exists())->toBeFalse();

    // Any other change is fine, and so is another name when nothing comes back.
    ($this->edit)($copy, fields: ['description' => 'Ours'])->assertHasNoErrors();
    ($this->edit)(($this->role)('Employee'), fields: ['description' => 'Ours'])->assertHasNoErrors();
    ($this->edit)(($this->role)('Employee', $this->acme), fields: ['name' => 'Staff'])->assertHasNoErrors();
    expect($copy->fresh()->description)->toBe('Ours')
        ->and(($this->role)('Staff', $this->acme))->not->toBeNull();

    $this->actingInTeam($this->createMember($this->acme, 'Owner', 'Cy'));
    ($this->edit)($copy, fields: ['name' => 'Old Admin'])->assertHasNoErrors();
    expect($copy->fresh()->name)->toBe('Old Admin');
});

test('a default role can be customised under another name when the application has a role of that name', function () {
    $host = DB::table('roles')->insertGetId(['name' => 'Manager', 'guard_name' => 'web', 'crm_role' => 0, 'team_id' => $this->acme]);
    $manager = $this->createMember($this->acme, 'Manager', 'Bob');
    $this->actingInTeam($this->createMember($this->acme, 'Owner'));
    $shared = ($this->role)('Manager');

    ($this->edit)($shared, remove: ['delete crm leads'])->assertHasErrors('name');
    expect(Role::where('team_id', $this->acme)->pluck('id')->all())->toBe([$host]);

    ($this->edit)($shared, remove: ['delete crm leads'], fields: ['name' => 'Sales Manager'])->assertHasNoErrors();
    expect($this->assignedRoles($manager, $this->acme))->toBe([($this->role)('Sales Manager', $this->acme)->id])
        ->and($this->rolePermissions('Sales Manager', $this->acme))->toContain('view crm leads')->not->toContain('delete crm leads');
});

test('someone who resets the role they hold keeps their rights on the page', function () {
    $this->copyRolesToTeam($this->acme, ['Admin']);
    $this->actingInTeam($this->createMember($this->acme, 'Admin'));
    $links = fn ($page) => substr_count($page->html(), '/edit');
    $page = Livewire::test(RoleIndex::class);

    expect($links($page))->toBe(3)
        ->and($links($page->call('delete', ($this->role)('Admin', $this->acme)->id)))->toBe(3)
        ->and(($this->role)('Admin', $this->acme))->toBeNull();
});

test('a restriction made while someone resets the role is not undone', function () {
    $copy = $this->copyRolesToTeam($this->acme, ['Admin'])['Admin'];
    $bob = $this->createMember($this->acme, 'Admin', 'Bob');
    $this->actingInTeam($bob);
    // An Owner's change that is saved just before the reset gets its lock.
    $changed = false;
    DB::connection()->beforeExecuting(function (string $query) use (&$changed) {
        if (! $changed && str_starts_with($query, 'select "id" from "roles" where ("team_id" = ?')) {
            $changed = true;
            $this->revokeFromRole('Admin', 'delete crm leads', $this->acme);
        }
    });

    expect(fn () => app(RoleService::class)->delete(Role::find($copy)))->toThrow(ValidationException::class)
        ->and($changed)->toBeTrue()
        ->and($this->assignedRoles($bob, $this->acme))->toBe([$copy]);
});

test('users with the shared role in a team with a copy show the copy, and move to it when it is saved', function () {
    $copy = $this->copyRolesToTeam($this->acme, ['Manager'])['Manager'];
    $shared = ($this->role)('Manager');
    $bob = $this->createMember($this->acme, name: 'Bob');
    $this->assignRoleId($bob, $shared->id, $this->acme);
    $other = $this->createMember($this->globex, 'Manager', 'Cy');
    $this->actingInTeam($this->createMember($this->acme, 'Owner'));

    expect(Livewire::test(UserEdit::class, ['user' => $bob])->get('role'))->toBe($copy);

    ($this->edit)(Role::find($copy), remove: ['delete crm leads'])->assertHasNoErrors();
    expect($this->assignedRoles($bob, $this->acme))->toBe([$copy])
        ->and($this->assignedRoles($other, $this->globex))->toBe([$shared->id])
        ->and($this->actingInTeam($bob)->can('delete crm leads'))->toBeFalse();
});

test('an edit form of the shared role saves to the copy that someone else has made meanwhile', function () {
    $this->actingInTeam($this->createMember($this->acme, 'Owner'));
    $manager = ($this->role)('Manager');
    $first = Livewire::test(RoleEdit::class, ['role' => $manager]);
    $second = Livewire::test(RoleEdit::class, ['role' => $manager]);

    $first->set('description', 'First')->call('save')->assertHasNoErrors();
    $second->set('description', 'Second')->call('save')->assertOk()->assertHasNoErrors();

    expect(($this->role)('Manager', $this->acme)->description)->toBe('Second')
        ->and($manager->fresh()->description)->not->toBe('Second')
        ->and(Role::where('name', 'Manager')->count())->toBe(2);
});

test('the role filter of the user list finds users with the shared role in a team with a copy', function () {
    // The user list reads App\Models\User.
    $member = function (string $name, int $role) {
        $user = $this->createMember($this->acme, name: $name);
        $this->assignRoleId($user, $role, $this->acme);
        DB::table('model_has_roles')->where('model_id', $user->id)->update(['model_type' => (new User)->getMorphClass()]);
    };
    $member('Bob', ($this->role)('Manager')->id);
    $copy = $this->copyRolesToTeam($this->acme, ['Manager'])['Manager'];
    $member('Cat', $copy);
    $member('Dan', ($this->role)('Employee')->id);
    $this->actingInTeam($this->createMember($this->acme, 'Owner'));

    $found = fn (int $role) => Livewire::test(UserIndex::class)->set('role_id', [(string) $role])->instance()->users()->pluck('name')->sort()->values()->all();

    expect($found($copy))->toBe(['Bob', 'Cat'])
        ->and($found(($this->role)('Employee')->id))->toBe(['Dan']);
});

test('a user can be edited when the application uses Spatie\'s own role model', function (bool $teams) {
    config(['laravel-crm.teams' => $teams]);
    $manager = ($this->role)('Manager')->id;
    $bob = $this->createMember($this->acme, 'Manager', 'Bob');
    $ann = $this->createMember($this->acme, 'Owner');
    config(['permission.models.role' => SpatieRole::class]);
    app()->forgetInstance(PermissionRegistrar::class);
    $this->actingInTeam($ann);

    Livewire::test(UserEdit::class, ['user' => $bob->fresh()])->assertOk()->assertSet('role', $manager);
})->with(['with teams' => true, 'without teams' => false]);

test('a user form opened before the role was customised saves, and gives the team\'s copy', function () {
    $bob = $this->createMember($this->acme, 'Employee', 'Bob');
    $this->actingInTeam($this->createMember($this->acme, 'Owner'));
    $shared = ($this->role)('Employee')->id;
    $form = Livewire::test(UserEdit::class, ['user' => $bob])->assertSet('role', $shared);

    ($this->edit)(($this->role)('Employee'), remove: ['view crm leads'])->assertHasNoErrors();
    $copy = ($this->role)('Employee', $this->acme)->id;

    $form->set('name', 'Bobby')->call('save')->assertHasNoErrors();

    // As the default role of an import, and in an invitation.
    expect($this->assignedRoles($bob, $this->acme))->toBe([$copy])
        ->and($bob->fresh()->name)->toBe('Bobby')
        ->and(Role::assignableBy()->find(Role::idForTeam($shared))->id)->toBe($copy)
        ->and(Role::idForTeam(($this->role)('Manager')->id))->toBe(($this->role)('Manager')->id)
        ->and(Role::idForTeam(''))->toBe('')
        ->and(Role::idForTeam(null))->toBeNull();
});

test('a reset is refused while rows of the application would be lost with the copy', function () {
    $this->actingInTeam($this->createMember($this->acme, 'Owner'));
    ($this->edit)(($this->role)('Manager'), remove: ['view crm leads'])->assertHasNoErrors();
    $copy = ($this->role)('Manager', $this->acme)->id;
    Schema::create('memberships', function (Blueprint $table) {
        $table->id();
        $table->foreignId('role_id')->constrained('roles')->cascadeOnDelete();
    });
    DB::table('memberships')->insert(['role_id' => $copy]);

    Livewire::test(RoleIndex::class)->call('delete', $copy);

    expect(DB::table('roles')->where('id', $copy)->exists())->toBeTrue()
        ->and(DB::table('memberships')->pluck('role_id')->all())->toBe([$copy]);

    config(['laravel-crm.role_id_columns' => ['memberships.role_id']]);
    Livewire::test(RoleIndex::class)->call('delete', $copy);

    expect(DB::table('roles')->where('id', $copy)->exists())->toBeFalse()
        ->and(DB::table('memberships')->pluck('role_id')->all())->toBe([($this->role)('Manager')->id]);
});

test('saving a copy does not move users to it who would get more than the user may give', function () {
    $copy = $this->copyRolesToTeam($this->acme, ['Admin', 'Manager'])['Manager'];
    $shared = ($this->role)('Manager');
    DB::table('role_has_permissions')->insert(['role_id' => $copy, 'permission_id' => ($this->permission)('view crm updates')]);
    $this->revokeFromRole('Admin', 'view crm updates', $this->acme);
    $bob = $this->createMember($this->acme, name: 'Bob');
    $this->assignRoleId($bob, $shared->id, $this->acme);
    $this->actingInTeam($this->createMember($this->acme, 'Admin'));

    ($this->edit)(Role::find($copy), fields: ['description' => 'Ours'])->assertHasNoErrors();
    expect($this->assignedRoles($bob, $this->acme))->toBe([$shared->id]);
});

test('the application permissions of the shared Owner role reach the team until they are removed', function () {
    $payroll = Permission::create(['name' => 'manage payroll'])->id;
    DB::table('role_has_permissions')->insert(['permission_id' => $payroll, 'role_id' => ($this->role)('Owner')->id]);
    $ann = $this->createMember($this->acme, 'Owner');

    expect($this->actingInTeam($ann)->can('manage payroll'))->toBeTrue();

    $this->artisan('laravelcrm:consolidate-roles', ['--force' => true, '--remove-app-permissions' => true])->assertSuccessful();

    expect($this->actingInTeam($ann)->can('manage payroll'))->toBeFalse()
        ->and(auth()->user()->can('view crm leads'))->toBeTrue();
});

test('a new permission reaches every team through the shared roles', function () {
    $this->forgetPermission('manage crm feature statuses');
    $manager = $this->createMember($this->acme, 'Manager');

    expect($this->runUpdate())->toBe(0, $this->output)
        ->and($this->actingInTeam($manager)->can('manage crm feature statuses'))->toBeTrue();
});

// -----------------------------------------------------------------------
// Pages and commands
// -----------------------------------------------------------------------

test('the role pages mark shared roles and offer a reset for a copy', function () {
    $copy = $this->copyRolesToTeam($this->acme, ['Manager'])['Manager'];
    $this->actingInTeam($this->createMember($this->acme, 'Owner'));
    $employee = ($this->role)('Employee');

    Livewire::test(RoleIndex::class)
        ->assertSeeHtml('modalResetRole'.$copy)
        ->assertDontSeeHtml('modalDeleteRole')
        ->assertSee(ucfirst(__('laravel-crm::lang.default_role')))
        ->assertSeeHtml(route('laravel-crm.roles.edit', $employee))
        ->assertDontSeeHtml(route('laravel-crm.roles.edit', ($this->role)('Owner')));
    Livewire::test(RoleShow::class, ['role' => $employee])->assertSee(ucfirst(__('laravel-crm::lang.default_role_hint')));
    Livewire::test(RoleShow::class, ['role' => Role::find($copy)])->assertSeeHtml('modalResetRole'.$copy);
    Livewire::test(RoleEdit::class, ['role' => $employee])->assertSee(ucfirst(__('laravel-crm::lang.default_role_hint')));
});

test('laravelcrm:add-user gives the role in the user\'s current team', function () {
    $this->copyRolesToTeam($this->acme, ['Manager']);
    $this->copyRolesToTeam($this->globex);
    $ann = $this->createMember($this->acme, 'Employee');
    // The command reads App\Models\User, which here has another morph class.
    DB::table('model_has_roles')->delete();

    $this->artisan('laravelcrm:add-user')
        ->expectsQuestion('Enter the user\'s email address', $ann->email)
        ->expectsConfirmation('Grant this user CRM access?', 'yes')
        ->expectsChoice('Assign a CRM role', 'Manager', ['Owner', 'Admin', 'Employee', 'Manager'])
        ->assertExitCode(0);

    expect($this->assignedRoles($ann, $this->acme))->toBe([($this->role)('Manager', $this->acme)->id]);
});

test('laravelcrm:add-user gives no role to a user without a team', function () {
    $ann = $this->createMember($this->acme);
    $ann->forceFill(['current_team_id' => null, 'crm_access' => 0])->save();

    $this->artisan('laravelcrm:add-user')
        ->expectsQuestion('Enter the user\'s email address', $ann->email)
        ->expectsOutputToContain('has no current team')
        ->assertExitCode(1);

    expect((int) $ann->fresh()->crm_access)->toBe(0)
        ->and(DB::table('model_has_roles')->count())->toBe(0);
});

test('sample users get shared roles only', function () {
    $this->copyRolesToTeam($this->acme);

    $seeder = new class extends LaravelCrmSampleDataSeeder
    {
        public function roles()
        {
            $this->userId = 1;
            $this->command = new class
            {
                public function info() {}
            };

            try {
                $this->seedUsersAndTeams();
            } catch (Throwable) {
                // The CRM's own teams come after the roles, and are not needed here.
            }

            return $this->assignableRoles;
        }
    };

    expect($seeder->roles()->pluck('team_id')->all())->toBe([null, null, null]);
});

// -----------------------------------------------------------------------
// Teams off
// -----------------------------------------------------------------------

test('with teams off the role pages work as before', function () {
    config(['laravel-crm.teams' => false, 'permission.teams' => false]);
    app()->forgetInstance(PermissionRegistrar::class);
    $payroll = Permission::create(['name' => 'manage payroll'])->id;
    $ann = UserWithSpatieRoles::forceCreate(['name' => 'Ann', 'email' => 'ann@example.com', 'password' => 'secret', 'crm_access' => 1]);
    // The column stays when teams are turned off, and may not be null.
    $this->assignRoleId($ann, ($this->role)('Admin')->id, 0);
    $this->actingAs($ann->fresh());

    // Any permission, and an unused role is changed in place.
    ($this->edit)(($this->role)('Manager'), add: ['manage payroll'], fields: ['name' => 'Lead'])->assertHasNoErrors();
    expect(DB::table('roles')->count())->toBe(4)
        ->and($this->rolePermissions('Lead'))->toContain('manage payroll');

    // Not Admin, and not a role in use.
    ($this->edit)(($this->role)('Admin'), fields: ['name' => 'Boss']);
    $this->assignRoleId($ann, ($this->role)('Employee')->id, 0);
    ($this->edit)(($this->role)('Employee'), fields: ['name' => 'Staff']);
    Livewire::test(RoleIndex::class)->call('delete', ($this->role)('Employee')->id)->call('delete', ($this->role)('Admin')->id)
        ->call('delete', ($this->role)('Lead')->id);

    expect(DB::table('roles')->orderBy('name')->pluck('name')->all())->toBe(['Admin', 'Employee', 'Owner']);

    Livewire::test(RoleCreate::class)->assertSee('manage payroll')
        ->set(['name' => 'Payroll', 'permissions' => [(string) $payroll]])
        ->call('save')
        ->assertHasNoErrors();
    expect($this->rolePermissions('Payroll'))->toBe(['manage payroll']);
});

test('a role that a team has only described is its own, and is not merged away', function () {
    $this->actingInTeam($this->createMember($this->acme, 'Owner'));
    ($this->edit)(($this->role)('Manager'), fields: ['description' => 'Our managers'])->assertHasNoErrors();
    $copy = ($this->role)('Manager', $this->acme);

    expect($copy)->not->toBeNull()
        ->and(SharedRoles::countMergeable())->toBe(0)
        ->and(Artisan::call('laravelcrm:consolidate-roles', ['--force' => true]))->toBe(0)
        ->and(Artisan::output())->toContain("team #{$this->acme}, role Manager has another description")
        ->and($copy->fresh()?->description)->toBe('Our managers')
        // What it starts with is not new to it later.
        ->and(DB::table('roles')->where('id', $copy->id)->value(SharedRoles::SEEN))->toBe(DB::table('permissions')->max('id'));
});
