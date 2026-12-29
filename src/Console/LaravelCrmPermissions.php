<?php

namespace VentureDrake\LaravelCrm\Console;

use Carbon\Carbon;
use Illuminate\Console\Command;
use Illuminate\Support\Collection;
use Illuminate\Support\Composer;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\PermissionRegistrar;
use VentureDrake\LaravelCrm\Support\CrmSchema;
use VentureDrake\LaravelCrm\Support\HostTeams;

class LaravelCrmPermissions extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'laravelcrm:permissions
                           {--created= : Comma-separated permission ids. Existing team roles get only these and what their team never received. Used by laravelcrm:update}';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Copy the global Laravel CRM roles and their permissions to every team';

    /**
     * The Composer instance.
     *
     * @var \Illuminate\Foundation\Composer
     */
    protected $composer;

    /**
     * Create a new command instance.
     *
     * @return void
     */
    public function __construct(Composer $composer)
    {
        parent::__construct();
        $this->composer = $composer;
    }

    /**
     * Execute the console command.
     */
    public function handle(): int
    {
        $this->info('Updating LaravelCRM Permissions...');

        if (config('laravel-crm.teams') === false) {
            $this->error('Teams config for multi-tenant support is not enabled.');

            return self::SUCCESS;
        }

        $tableNames = config('permission.table_names');

        if (! CrmSchema::hasColumns($tableNames['roles'], ['team_id'])) {
            $this->info('The roles table has no team_id column — skipping team roles.');

            return self::SUCCESS;
        }

        $teams = $this->teams();

        if ($teams === null) {
            $this->error(HostTeams::NOT_FOUND);

            return self::FAILURE;
        }

        $this->comment('Clearing permissions cache');

        app()[PermissionRegistrar::class]->forgetCachedPermissions();

        $globalRoles = DB::table($tableNames['roles'])
            ->where('crm_role', 1)
            ->whereNull('team_id')
            ->get();

        foreach ($teams as $team) {
            // All of a team's roles or none, so that its Owner role tells
            // whether the team was reached. See neverReceived().
            DB::transaction(function () use ($globalRoles, $team) {
                $new = $this->createdPermissionIds();

                if ($new !== null) {
                    $new = array_merge($new, $this->neverReceived($team));
                }

                foreach ($globalRoles as $role) {
                    $this->copyRoleToTeam($role, $team, $new);
                }
            });
        }

        app()[PermissionRegistrar::class]->forgetCachedPermissions();

        $this->info('LaravelCRM Permissions Update Complete.');

        return self::SUCCESS;
    }

    /**
     * Every team, as rows with an id and a name.
     *
     * Without a Team model the teams table is enough, because only the id and
     * name are needed.
     *
     * @return Collection<int, object>|null null when there are no teams to be found
     */
    protected function teams(): ?Collection
    {
        $teams = HostTeams::query();

        if ($teams !== null) {
            return $teams->get()
                ->map(fn ($team) => (object) ['id' => $team->getKey(), 'name' => HostTeams::label($team)])
                ->toBase();
        }

        return Schema::hasTable('teams') ? DB::table('teams')->get(['id', 'name']) : null;
    }

    /**
     * Give a team its own copy of a global CRM role, or bring the copy it has
     * up to date.
     *
     * Given $new, an existing team role gets only those permissions, and only
     * where the global role holds them, so anything the team has taken away
     * stays away. Without it, every CRM permission the global role holds is copied.
     *
     * Never the host's own permissions: up to 2.7.9 every update gave those to
     * the global Owner and Admin roles.
     *
     * @param  list<int>|null  $new
     */
    protected function copyRoleToTeam(object $role, object $team, ?array $new): void
    {
        $tableNames = config('permission.table_names');
        $pivot = $tableNames['role_has_permissions'];
        $registrar = app(PermissionRegistrar::class);

        // Matched on the table's unique key. The description is the team's to
        // edit, so matching on it as well would try to insert a second role.
        $teamRole = DB::table($tableNames['roles'])->where([
            'team_id' => $team->id,
            'name' => $role->name,
            'guard_name' => $role->guard_name,
        ])->first();

        if ($teamRole && ! $teamRole->crm_role) {
            $this->warn("Team {$team->name} has its own \"{$role->name}\" role that is not a CRM role. Skipping it.");

            return;
        }

        if ($teamRole) {
            $teamRoleId = $teamRole->id;
        } else {
            $this->info('Inserting role '.$role->name.' for team '.$team->name);

            $teamRoleId = DB::table($tableNames['roles'])->insertGetId([
                'name' => $role->name,
                'guard_name' => $role->guard_name,
                'description' => $role->description,
                'crm_role' => $role->crm_role,
                'team_id' => $team->id,
                'created_at' => Carbon::now(),
                'updated_at' => Carbon::now(),
            ]);
        }

        $held = DB::table($pivot)->where($registrar->pivotRole, $teamRoleId)->pluck($registrar->pivotPermission);

        $permissions = DB::table($tableNames['permissions'])
            ->join($pivot, $tableNames['permissions'].'.id', '=', $pivot.'.'.$registrar->pivotPermission)
            ->where($pivot.'.'.$registrar->pivotRole, $role->id)
            ->whereNotIn($tableNames['permissions'].'.id', $held)
            ->where($tableNames['permissions'].'.crm_permission', 1)
            ->when(
                $new !== null && $teamRole,
                fn ($query) => $query->whereIn($tableNames['permissions'].'.id', $new)
            )
            ->get([$tableNames['permissions'].'.id', $tableNames['permissions'].'.name']);

        foreach ($permissions as $permission) {
            // New roles get the whole set, which is not worth a line each.
            if ($teamRole) {
                $this->info("Assigning permission {$permission->name} for role {$role->name} in team {$team->name}");
            }

            DB::table($pivot)->insert([
                $registrar->pivotPermission => $permission->id,
                $registrar->pivotRole => $teamRoleId,
            ]);
        }
    }

    /**
     * The CRM permissions the global Owner role holds and the team's does not.
     *
     * An Owner role cannot be edited in the CRM and always holds everything, so
     * these were not taken away. Up to 2.7.9 a failed copy left whole teams
     * without the permissions of a release, and only warned about it.
     *
     * @return list<int>
     */
    protected function neverReceived(object $team): array
    {
        $tableNames = config('permission.table_names');
        $pivot = $tableNames['role_has_permissions'];
        $registrar = app(PermissionRegistrar::class);

        $held = function ($teamId) use ($tableNames, $pivot, $registrar): ?array {
            $role = DB::table($tableNames['roles'])
                ->where(['name' => 'Owner', 'crm_role' => 1, 'team_id' => $teamId])
                ->value('id');

            return $role === null ? null : DB::table($pivot)
                ->join($tableNames['permissions'], $tableNames['permissions'].'.id', '=', $pivot.'.'.$registrar->pivotPermission)
                ->where($pivot.'.'.$registrar->pivotRole, $role)
                ->where($tableNames['permissions'].'.crm_permission', 1)
                ->pluck($tableNames['permissions'].'.id')
                ->all();
        };

        $teamOwner = $held($team->id);

        // Without an Owner role there is nothing to compare with.
        return $teamOwner === null ? [] : array_values(array_diff($held(null) ?? [], $teamOwner));
    }

    /**
     * The ids passed as --created, or null when the option was not given.
     *
     * @return list<int>|null
     */
    protected function createdPermissionIds(): ?array
    {
        $option = $this->option('created');

        return $option === null ? null : array_map('intval', array_filter(explode(',', $option)));
    }
}
