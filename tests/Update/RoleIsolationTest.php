<?php

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;
use Livewire\Livewire;
use Spatie\Permission\PermissionRegistrar;
use VentureDrake\LaravelCrm\LaravelCrmServiceProvider;
use VentureDrake\LaravelCrm\Livewire\Settings\Permissions\RoleEdit;
use VentureDrake\LaravelCrm\Livewire\Settings\Permissions\RoleIndex;
use VentureDrake\LaravelCrm\Livewire\Settings\Permissions\RoleShow;
use VentureDrake\LaravelCrm\Livewire\Users\UserIndex;
use VentureDrake\LaravelCrm\Mail\ChatRequestInitiated;
use VentureDrake\LaravelCrm\Mail\MissedChatNotification;
use VentureDrake\LaravelCrm\Models\ChatConversation;
use VentureDrake\LaravelCrm\Models\ChatMessage;
use VentureDrake\LaravelCrm\Models\ChatVisitor;
use VentureDrake\LaravelCrm\Models\ChatWidget;
use VentureDrake\LaravelCrm\Models\Role;
use VentureDrake\LaravelCrm\Services\ChatService;
use VentureDrake\LaravelCrm\Tests\Stubs\UserWithSpatieRoles;

/*
 * All teams use the same role rows, so nothing may go by the role alone.
 */
beforeEach(function () {
    $this->enableTeams();
    config(['auth.providers.users.model' => UserWithSpatieRoles::class]);
    $this->installCrm();
    app()->register(LaravelCrmServiceProvider::class, true);

    $this->acme = $this->createTeam('Acme');
    $this->globex = $this->createTeam('Globex');
    $this->ann = $this->createMember($this->acme, 'Owner');
    $this->bob = $this->createMember($this->globex, 'Owner', 'Bob');
    $this->shared = fn (string $name) => Role::where('name', $name)->whereNull('team_id')->first();

    // Jetstream's.
    Schema::create('team_user', function (Blueprint $table) {
        $table->unsignedBigInteger('team_id');
        $table->unsignedBigInteger('user_id');
        $table->string('role')->nullable();
    });
    $this->accept = function (int $roleId, int $team): UserWithSpatieRoles {
        $user = $this->createMember($team, name: 'Cy');
        DB::table('crm_user_invitations')->insert([
            'external_id' => uniqid(), 'code' => $code = uniqid(), 'email' => $user->email, 'team_id' => $team,
            'role_id' => $roleId, 'invited_by' => $this->ann->id, 'expires_at' => now()->addDay(),
        ]);
        $this->actingInTeam($user);
        $this->post(route('laravel-crm.users.invitations.accept.store', $code))->assertRedirect();

        return $user;
    };
});

test('a role of another team cannot be opened, changed or deleted by its id', function () {
    $theirs = Role::find($this->copyRolesToTeam($this->globex, ['Manager'])['Manager']);
    $this->actingInTeam($this->ann);

    foreach (['view', 'update', 'delete'] as $ability) {
        expect(auth()->user()->can($ability, $theirs))->toBeFalse($ability);
    }

    $this->get(route('laravel-crm.roles.show', $theirs))->assertForbidden();
    $this->get(route('laravel-crm.roles.edit', $theirs))->assertForbidden();
    $this->delete(route('laravel-crm.roles.destroy', $theirs))->assertForbidden();
    Livewire::test(RoleEdit::class, ['role' => $theirs])->set('name', 'Mine')->call('save')->assertForbidden();
    Livewire::test(RoleIndex::class)->call('delete', $theirs->id)->assertForbidden();

    expect($theirs->fresh()->name)->toBe('Manager');
});

test('the shared role is out of reach for a team that has its own copy, and a host role for all', function () {
    $this->copyRolesToTeam($this->acme, ['Manager']);
    $host = Role::create(['name' => 'Payroll', 'team_id' => null]);
    $this->actingInTeam($this->ann);

    foreach (['view', 'update', 'delete'] as $ability) {
        expect(auth()->user()->can($ability, ($this->shared)('Manager')))->toBeFalse($ability)
            ->and(auth()->user()->can($ability, $host))->toBeFalse($ability);
    }

    expect(auth()->user()->can('view', ($this->shared)('Employee')))->toBeTrue()
        ->and(auth()->user()->can('update', ($this->shared)('Employee')))->toBeTrue()
        ->and(auth()->user()->can('delete', ($this->shared)('Employee')))->toBeFalse()
        ->and(auth()->user()->can('view', ($this->shared)('Owner')))->toBeTrue()
        ->and(auth()->user()->can('update', ($this->shared)('Owner')))->toBeFalse();
});

test('the role pages show the users of the current team only', function () {
    $this->actingInTeam($this->ann);

    Livewire::test(RoleShow::class, ['role' => ($this->shared)('Owner')])->assertSee('Ann')->assertDontSee('Bob');

    expect(($this->shared)('Owner')->users->modelKeys())->toBe([$this->ann->id])
        ->and(Role::with('users')->find(($this->shared)('Owner')->id)->users->modelKeys())->toBe([$this->ann->id]);
});

test('a team\'s own role has the users of its team, whichever team is current', function (string $current) {
    $copy = $this->copyRolesToTeam($this->acme, ['Manager'])['Manager'];
    $cy = $this->createMember($this->acme, name: 'Cy');
    $this->assignRoleId($cy, $copy, $this->acme);
    // Never had any effect: the role of one team, given in another.
    $this->assignRoleId($this->bob, $copy, $this->globex);
    app(PermissionRegistrar::class)->setPermissionsTeamId(['its own' => $this->acme, 'another' => $this->globex, 'none' => null][$current]);

    expect(Role::find($copy)->users->modelKeys())->toBe([$cy->id])
        ->and(Role::with('users')->find($copy)->users->modelKeys())->toBe([$cy->id])
        ->and(Role::select('id', 'name')->find($copy)->users->modelKeys())->toBe([$cy->id])
        ->and(Role::withCount('users')->find($copy)->users_count)->toBe(1)
        ->and(Role::whereKey($copy)->whereHas('users', fn ($users) => $users->whereKey($cy->id))->exists())->toBeTrue()
        ->and(Role::whereKey($copy)->whereHas('users', fn ($users) => $users->whereKey($this->bob->id))->exists())->toBeFalse();
})->with(['its own', 'another', 'none']);

test('a role of the application still has the users of every team', function () {
    $host = DB::table('roles')->insertGetId(['name' => 'Accountant', 'guard_name' => 'web', 'crm_role' => 0, 'team_id' => null]);
    $this->assignRoleId($this->ann, $host, $this->acme);
    $this->assignRoleId($this->bob, $host, $this->globex);
    $names = fn (Role $role) => $role->users->pluck('name')->sort()->values()->all();

    foreach ([null, $this->acme] as $team) {
        app(PermissionRegistrar::class)->setPermissionsTeamId($team);
        $crm = $team ? ['Ann'] : [];

        expect($names(Role::find($host)))->toBe(['Ann', 'Bob'])
            ->and($names(($this->shared)('Owner')))->toBe($crm)
            // Loaded for both at once.
            ->and(Role::with('users')->whereKey([$host, ($this->shared)('Owner')->id])->get()->keyBy('name')->map($names)->all())
            ->toEqual(['Accountant' => ['Ann', 'Bob'], 'Owner' => $crm]);
    }
});

test('deleting a role still detaches the users of every team', function () {
    $role = Role::create(['name' => 'Payroll', 'team_id' => null]);
    $this->assignRoleId($this->ann, $role->id, $this->acme);
    $this->assignRoleId($this->bob, $role->id, $this->globex);
    $this->actingInTeam($this->ann);

    $role->delete();

    expect(DB::table('model_has_roles')->where('role_id', $role->id)->count())->toBe(0);
});

test('roles to choose from are those of the current team', function () {
    $mine = $this->copyRolesToTeam($this->acme, ['Manager'])['Manager'];
    $this->copyRolesToTeam($this->globex);
    $this->actingInTeam($this->ann);

    $expected = [$mine, ...array_map(fn ($name) => ($this->shared)($name)->id, ['Admin', 'Employee', 'Owner'])];

    expect(Role::assignableBy()->pluck('id')->all())->toEqualCanonicalizing($expected)
        ->and(Livewire::test(UserIndex::class)->instance()->roles()->pluck('id')->all())->toEqualCanonicalizing($expected);

    $this->actingInTeam($this->createMember($this->acme, 'Admin', 'Dee'));
    expect(Role::assignableBy()->pluck('name')->sort()->values()->all())->toBe(['Admin', 'Employee', 'Manager']);
});

test('an invitation gives the role that its team uses', function () {
    $user = ($this->accept)(($this->shared)('Manager')->id, $this->acme);
    expect($this->assignedRoles($user, $this->acme))->toBe([($this->shared)('Manager')->id]);

    $copy = $this->copyRolesToTeam($this->acme, ['Manager'])['Manager'];
    $user = ($this->accept)(($this->shared)('Manager')->id, $this->acme);
    expect($this->assignedRoles($user, $this->acme))->toBe([$copy]);
});

test('an invitation with a role of another team gives no role', function () {
    $theirs = $this->copyRolesToTeam($this->globex, ['Manager'])['Manager'];
    $user = ($this->accept)($theirs, $this->acme);

    expect($this->assignedRoles($user, $this->acme))->toBe([])
        ->and((int) $user->fresh()->crm_access)->toBe(1);
});

test('chat emails go to the Owners of the conversation\'s team', function (string $method, string $mail) {
    Mail::fake();
    $noAccess = $this->createMember($this->acme, 'Owner', 'Eve');
    $noAccess->forceFill(['crm_access' => 0])->save();
    $this->createMember($this->acme, 'Admin', 'Dee');
    $widget = ChatWidget::create(['name' => 'Site', 'team_id' => $this->acme]);
    $visitor = ChatVisitor::create(['chat_widget_id' => $widget->id, 'team_id' => $this->acme]);
    $conversation = ChatConversation::create(['chat_widget_id' => $widget->id, 'chat_visitor_id' => $visitor->id, 'team_id' => $this->acme]);
    $message = ChatMessage::create(['chat_conversation_id' => $conversation->id, 'team_id' => $this->acme, 'sender_type' => 'visitor', 'body' => 'Hi']);
    app(PermissionRegistrar::class)->setPermissionsTeamId(null);

    app(ChatService::class)->{$method}($conversation, $message);

    Mail::assertSent($mail, 1);
    Mail::assertSent($mail, fn ($sent) => $sent->hasTo($this->ann->email));

    // With teams off, all of them.
    config(['laravel-crm.teams' => false]);
    app(ChatService::class)->{$method}($conversation, $message);
    Mail::assertSent($mail, 3);
})->with([
    'a new chat' => ['notifyOwnersChatRequest', ChatRequestInitiated::class],
    'a missed chat' => ['notifyOwnersMissedChat', MissedChatNotification::class],
]);
