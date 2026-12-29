<?php

use Laravel\Sanctum\Sanctum;
use Spatie\Permission\PermissionRegistrar;
use VentureDrake\LaravelCrm\LaravelCrmServiceProvider;
use VentureDrake\LaravelCrm\Models\Lead;
use VentureDrake\LaravelCrm\Models\Role;
use VentureDrake\LaravelCrm\Tests\Stubs\HostTeam;
use VentureDrake\LaravelCrm\Tests\Stubs\UserWithSpatieRoles;

/*
 * X-Team-ID with real roles in two teams. The header was read after the user's
 * roles had been loaded and after the record in the URL had been looked up,
 * both in the user's own team. So the owner of one team had an Owner's rights
 * in every other team they were a member of.
 */
beforeEach(function () {
    $this->enableTeams();
    config(['auth.providers.users.model' => UserWithSpatieRoles::class]);
    $this->installCrm();
    app()->register(LaravelCrmServiceProvider::class, true);

    $this->user = UserWithSpatieRoles::create(['name' => 'Ann', 'email' => 'ann@example.com', 'password' => 'secret']);
    $this->user->forceFill(['crm_access' => 1])->save();
    $this->own = HostTeam::create(['name' => 'Her own', 'user_id' => $this->user->id])->id;
    $this->other = HostTeam::create(['name' => 'Her employer'])->id;

    $this->giveRole = fn (string $role, int $team) => $this->assignRoleId($this->user, Role::resolveForTeam($role, $team)->id, $team);
    ($this->giveRole)('Owner', $this->own);

    $this->mine = Lead::create(['title' => 'Mine', 'team_id' => $this->own]);
    $this->theirs = Lead::create(['title' => 'Theirs', 'team_id' => $this->other]);

    // Each request as a new process would see it.
    $this->api = function (string $method, string $uri, int $currentTeam, ?int $header = null) {
        $this->user->forceFill(['current_team_id' => $currentTeam])->save();
        app('auth')->forgetGuards();
        app()->forgetInstance(PermissionRegistrar::class);
        Sanctum::actingAs(UserWithSpatieRoles::find($this->user->id));

        return $this->flushHeaders()->withHeaders($header ? ['X-Team-ID' => (string) $header] : [])->json($method, '/crm/api/v2/'.$uri);
    };
});

test('the owner of one team has no rights in another team they have no role in', function () {
    ($this->api)('GET', 'leads', $this->own)->assertOk()->assertJsonPath('meta.total', 1);

    ($this->api)('GET', 'leads', $this->own, $this->other)->assertForbidden();
    ($this->api)('GET', 'leads/'.$this->theirs->external_id, $this->own, $this->other)->assertForbidden();
    ($this->api)('DELETE', 'leads/'.$this->theirs->external_id, $this->own, $this->other)->assertForbidden();

    expect(Lead::allTeams()->count())->toBe(2);
});

test('a role in the other team counts there, and only there', function (bool $ownCopy) {
    if ($ownCopy) {
        $this->copyRolesToTeam($this->other, ['Employee']);
        $this->revokeFromRole('Employee', 'delete crm leads', $this->other);
    } else {
        $this->revokeFromRole('Employee', 'delete crm leads');
    }

    ($this->giveRole)('Employee', $this->other);

    ($this->api)('GET', 'leads/'.$this->theirs->external_id, $this->own, $this->other)->assertOk();
    ($this->api)('DELETE', 'leads/'.$this->theirs->external_id, $this->own, $this->other)->assertForbidden();

    // Her employer's record, with the header of the team where she is Owner.
    ($this->api)('DELETE', 'leads/'.$this->theirs->external_id, $this->other, $this->own)->assertNotFound();
    ($this->api)('DELETE', 'leads/'.$this->theirs->external_id, $this->other)->assertForbidden();

    expect(Lead::allTeams()->count())->toBe(2);

    ($this->api)('DELETE', 'leads/'.$this->mine->external_id, $this->other, $this->own)->assertNoContent();
})->with(['shared' => false, 'customised by that team' => true]);
