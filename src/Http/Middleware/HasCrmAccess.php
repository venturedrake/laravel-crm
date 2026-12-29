<?php

namespace VentureDrake\LaravelCrm\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Spatie\Permission\PermissionRegistrar;
use VentureDrake\LaravelCrm\Models\Role;

class HasCrmAccess
{
    /**
     * Handle an incoming request.
     *
     * @param  Request  $request
     * @return mixed
     */
    public function handle($request, Closure $next)
    {
        if (auth()->guest()) {
            return $next($request);
        }

        if (auth()->user()->crm_access != 1 && config('laravel-crm.crm_owner') != auth()->user()->email) {
            abort('403');
        }

        if (! config('laravel-crm.teams') && config('laravel-crm.crm_owner') == auth()->user()->email && (! auth()->user()->hasRole('Owner') || ! auth()->user()->hasCrmAccess())) {
            auth()->user()->assignRole('Owner');

            auth()->user()->forceFill([
                'crm_access' => 1,
            ])->save();
        } elseif (config('laravel-crm.teams') && auth()->user()->currentTeam && auth()->user()->currentTeam->user_id == auth()->user()->id && ! auth()->user()->hasRole('Owner')) {
            $teamId = auth()->user()->currentTeam->id;

            if ($role = Role::resolveForTeam('Owner', $teamId)) {
                // The role may be the one all teams share, so it is the team of
                // the assignment that keeps it to this team.
                app(PermissionRegistrar::class)->setPermissionsTeamId($teamId);

                auth()->user()->assignRole($role);
            }

            auth()->user()->forceFill([
                'crm_access' => 1,
            ])->save();
        }

        return $next($request);
    }
}
