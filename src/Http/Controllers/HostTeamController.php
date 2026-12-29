<?php

namespace VentureDrake\LaravelCrm\Http\Controllers;

use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\PermissionRegistrar;
use VentureDrake\LaravelCrm\Support\HostTeams;

class HostTeamController extends Controller
{
    public function create()
    {
        return view('laravel-crm::host-teams.create');
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
        ]);

        $user = $request->user();
        $teamClass = HostTeams::model($user);

        if (! $teamClass) {
            abort(404);
        }

        $ownedTeams = method_exists($user, 'ownedTeams') ? $user->ownedTeams() : null;

        // Only when these are the teams the CRM uses. A host may keep something
        // else under that name, such as memberships, and the id of one of those
        // would be stored below as the user's current team: another tenant's.
        if ($ownedTeams instanceof Relation && HostTeams::isTeam($ownedTeams->getRelated(), $teamClass)) {
            $team = $ownedTeams->create($this->buildAttributes($teamClass, $data['name']));
        } else {
            $attributes = $this->buildAttributes($teamClass, $data['name']);
            $ownerColumn = $this->ownerColumn($teamClass);
            if ($ownerColumn) {
                $attributes[$ownerColumn] = $user->id;
            }
            $team = new $teamClass;

            // The model's create() where it keeps every value: a host may have
            // one of its own, which adds a membership say. The owner column is
            // often left out of $fillable, because a relation such as
            // ownedTeams() sets it, and create() would drop it.
            if (collect($attributes)->keys()->every(fn (string $column) => $team->isFillable($column))) {
                $team = $teamClass::create($attributes);
            } else {
                $team->forceFill($attributes)->save();
            }
        }

        if (method_exists($user, 'switchTeam')) {
            $user->switchTeam($team);
        } elseif (Schema::hasColumn($user->getTable(), 'current_team_id')) {
            $user->forceFill(['current_team_id' => $team->id])->save();
        }

        app()[PermissionRegistrar::class]->forgetCachedPermissions();

        // The relation still holds the team we just switched away from, and
        // anything reading it later this request — the settings cache key
        // included — would resolve to the wrong tenant.
        $user->unsetRelation('currentTeam');
        app('laravel-crm.settings')->forgetCache();

        return redirect()->route('laravel-crm.dashboard');
    }

    protected function buildAttributes(string $teamClass, string $name): array
    {
        $attributes = ['name' => $name];
        $model = new $teamClass;
        $table = $model->getTable();

        if (Schema::hasColumn($table, 'personal_team')) {
            $attributes['personal_team'] = false;
        }

        return $attributes;
    }

    protected function ownerColumn(string $teamClass): ?string
    {
        $model = new $teamClass;
        $table = $model->getTable();

        foreach (['user_id', 'owner_id', 'created_by'] as $candidate) {
            if (Schema::hasColumn($table, $candidate)) {
                return $candidate;
            }
        }

        return null;
    }
}
