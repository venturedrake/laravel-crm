<?php

namespace VentureDrake\LaravelCrm\Observers;

use Carbon\Carbon;
use DB;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Schema;
use Ramsey\Uuid\Uuid;
use Spatie\Permission\PermissionRegistrar;
use VentureDrake\LaravelCrm\Models\Deal;
use VentureDrake\LaravelCrm\Models\Delivery;
use VentureDrake\LaravelCrm\Models\Invoice;
use VentureDrake\LaravelCrm\Models\Lead;
use VentureDrake\LaravelCrm\Models\Order;
use VentureDrake\LaravelCrm\Models\PurchaseOrder;
use VentureDrake\LaravelCrm\Models\Quote;
use VentureDrake\LaravelCrm\Models\Role;
use VentureDrake\LaravelCrm\Support\CrmSchema;
use VentureDrake\LaravelCrm\Support\HostTeams;

class TeamObserver
{
    /**
     * Handle the team "creating" event.
     *
     * @return void
     */
    public function creating(Model $team)
    {
        //
    }

    /**
     * Handle the team "created" event.
     *
     * @return void
     */
    public function created(Model $team)
    {
        // A team created before the CRM's tables are, such as by a migration of
        // the host's. The next laravelcrm:update gives it all of this. Checked
        // rather than caught: on PostgreSQL a failed query would spoil the
        // transaction the migration runs in. The table is the last one needed.
        if (config('laravel-crm.teams') && ! CrmSchema::hasTable(config('laravel-crm.db_table_prefix').'pipeline_stages')) {
            return;
        }

        app()[PermissionRegistrar::class]->forgetCachedPermissions();

        if (config('laravel-crm.teams') && HostTeams::isTeam($team)) {
            // All of the roles or none. laravelcrm:update takes permissions that
            // are missing from a team's role for ones an admin removed.
            DB::transaction(fn () => $this->copyRolesToTeam($team));

            static::seedCrmDataForTeam($team->getKey(), isNew: true);
        }
    }

    /**
     * Give a new team its own copy of the global CRM roles, and make whoever
     * created it the Owner.
     *
     * The host's own hooks have run by now, and may have given the team roles
     * already.
     */
    protected function copyRolesToTeam(Model $team): void
    {
        $tableNames = config('permission.table_names');

        // Spatie's own teams are off, or the CRM's column is still to be added.
        if (! CrmSchema::hasColumns($tableNames['roles'], ['team_id', 'crm_role'])) {
            return;
        }

        $registrar = app(PermissionRegistrar::class);

        foreach (DB::table($tableNames['roles'])
            ->where('crm_role', 1)
            ->whereNull('team_id')
            ->get() as $role) {
            // The table's unique key, as in LaravelCrmPermissions::copyRoleToTeam().
            $key = ['team_id' => $team->getKey(), 'name' => $role->name, 'guard_name' => $role->guard_name];
            $teamRole = DB::table($tableNames['roles'])->where($key)->first();

            // A role of the host's own that happens to share the name.
            if ($teamRole && ! $teamRole->crm_role) {
                continue;
            }

            $teamRoleId = $teamRole->id ?? DB::table($tableNames['roles'])->insertGetId($key + [
                'description' => $role->description,
                'crm_role' => $role->crm_role,
                'created_at' => Carbon::now(),
                'updated_at' => Carbon::now(),
            ]);

            // CRM permissions only. Up to 2.7.9 every update gave the global
            // Owner and Admin roles the host's own permissions as well, and the
            // team's creator is about to be its Owner.
            $permissions = DB::table($tableNames['permissions'])
                ->join($tableNames['role_has_permissions'], $tableNames['permissions'].'.id', '=', $tableNames['role_has_permissions'].'.'.$registrar->pivotPermission)
                ->where($tableNames['role_has_permissions'].'.'.$registrar->pivotRole, $role->id)
                ->where($tableNames['permissions'].'.crm_permission', 1)
                ->pluck($tableNames['permissions'].'.id');

            foreach ($permissions as $permissionId) {
                DB::table($tableNames['role_has_permissions'])->updateOrInsert([
                    $registrar->pivotPermission => $permissionId,
                    $registrar->pivotRole => $teamRoleId,
                ]);
            }
        }

        // No user when a console command or a queued job creates the team.
        if (($user = auth()->user()) && $role = Role::where([
            'name' => 'Owner',
            'team_id' => $team->getKey(),
            'crm_role' => 1,
        ])->first()) {
            DB::table($tableNames['model_has_roles'])->insertOrIgnore([
                $registrar->pivotRole => $role->id,
                'model_type' => $user->getMorphClass(),
                config('permission.column_names.model_morph_key') ?: 'model_id' => $user->id,
                'team_id' => $team->getKey(),
            ]);
        }
    }

    /**
     * The lookup tables each team gets its own copy of, with the columns to
     * copy besides `name`.
     */
    protected const TEAM_LOOKUPS = [
        'labels' => ['hex', 'description'],
        'organization_types' => ['description'],
        'address_types' => ['description'],
        'contact_types' => ['description'],
        'industries' => ['description'],
        'tax_rates' => ['description', 'rate', 'default'],
    ];

    /**
     * Seed the per-team CRM lookup data (labels, organization/address/contact
     * types, industries, tax rates, pipelines + pipeline stages) by copying
     * the global (team_id = null) rows into the target team.
     *
     * Callers are expected to decide whether teams are enabled; this helper
     * unconditionally copies the per-entity blocks so console commands can
     * invoke it directly for a specific team without re-checking the
     * `laravel-crm.teams` config guard.
     *
     * A lookup table or pipeline the team already has rows in is left alone, so
     * this is safe to re-run against a team that has renamed, edited or deleted
     * some of its rows. `PipelineStageProbability` rows are shared globally and are NOT
     * copied per team.
     *
     * @param  bool  $isNew  whether the team is only now being created, see seedTeamLookup()
     */
    public static function seedCrmDataForTeam(int $teamId, bool $isNew = false): void
    {
        foreach (array_keys(static::TEAM_LOOKUPS) as $table) {
            static::seedTeamLookup($table, $teamId, $isNew);
        }

        static::seedTeamPipelines($teamId);
    }

    /**
     * Copy the global rows of one lookup table into a team that has none.
     *
     * Soft-deleted rows of the team count as rows: a team that deleted all of
     * its labels does not get the defaults back. Soft-deleted global rows are
     * not copied: they would come back to life next to their replacements, and
     * a deleted default tax rate would be used again.
     *
     * A new team can have rows too, from the host's own hooks, which may have
     * run by now. It has not changed any of ours, so it gets every global row
     * whose name it does not have yet.
     *
     * @param  string  $table  a TEAM_LOOKUPS key, without the table prefix
     * @param  bool  $isNew  whether the team is only now being created
     * @return int the number of rows copied
     */
    public static function seedTeamLookup(string $table, int $teamId, bool $isNew = false): int
    {
        $columns = static::TEAM_LOOKUPS[$table];
        $table = config('laravel-crm.db_table_prefix').$table;

        return DB::transaction(function () use ($table, $columns, $teamId, $isNew) {
            $existing = DB::table($table)->where('team_id', $teamId)->pluck('name');

            if (! $isNew && $existing->isNotEmpty()) {
                return 0;
            }

            $rows = DB::table($table)
                ->whereNull('team_id')
                ->whereNull('deleted_at')
                ->whereNotIn('name', $existing)
                ->orderBy('id')
                ->get();

            foreach ($rows as $row) {
                $values = ['team_id' => $teamId, 'name' => $row->name];

                foreach ($columns as $column) {
                    $values[$column] = $row->{$column};
                }

                if (property_exists($row, 'external_id')) {
                    $values['external_id'] = Uuid::uuid4()->toString();
                }

                DB::table($table)->insert($values + ['created_at' => Carbon::now(), 'updated_at' => Carbon::now()]);
            }

            return $rows->count();
        });
    }

    /**
     * Copy the global pipelines a team has none of for that kind of record,
     * with their stages.
     *
     * Per pipeline, not per table: up to 2.7.9 an interrupted copy could leave a
     * team with only some of them, and creating a record without a pipeline
     * fails. As in seedTeamLookup(), a team's soft-deleted rows count, deleted
     * global stages are not copied, and the stages of a pipeline that has any
     * are left alone. A deleted global pipeline is copied only if there is no
     * live one for the same kind of record, because the forms need one and use
     * the first they find.
     */
    protected static function seedTeamPipelines(int $teamId): void
    {
        $pipelines = config('laravel-crm.db_table_prefix').'pipelines';
        $stages = config('laravel-crm.db_table_prefix').'pipeline_stages';

        DB::transaction(function () use ($pipelines, $stages, $teamId) {
            // The team's first pipeline for each model.
            $existing = DB::table($pipelines)->where('team_id', $teamId)->orderByDesc('id')->pluck('id', 'model');

            $global = DB::table($pipelines)->whereNull('team_id')->orderBy('id')->get();
            $live = $global->whereNull('deleted_at')->pluck('model');

            foreach ($global as $pipeline) {
                if ($pipeline->deleted_at && $live->contains($pipeline->model)) {
                    continue;
                }

                $teamPipelineId = $existing[$pipeline->model] ?? DB::table($pipelines)->insertGetId([
                    'external_id' => Uuid::uuid4()->toString(),
                    'team_id' => $teamId,
                    'model' => $pipeline->model,
                    'name' => $pipeline->name,
                    'created_at' => Carbon::now(),
                    'updated_at' => Carbon::now(),
                ]);

                if (DB::table($stages)->where('pipeline_id', $teamPipelineId)->exists()) {
                    continue;
                }

                foreach (DB::table($stages)
                    ->where('pipeline_id', $pipeline->id)
                    ->whereNull('team_id')
                    ->whereNull('deleted_at')
                    ->orderBy('id')
                    ->get() as $stage) {
                    DB::table($stages)->insert([
                        'external_id' => Uuid::uuid4()->toString(),
                        'team_id' => $teamId,
                        'pipeline_id' => $teamPipelineId,
                        'name' => $stage->name,
                        'description' => $stage->description ?? null,
                        'pipeline_stage_probability_id' => $stage->pipeline_stage_probability_id ?? null,
                        'order' => $stage->order ?? 0,
                        'color' => $stage->color ?? null,
                        'created_at' => Carbon::now(),
                        'updated_at' => Carbon::now(),
                    ]);
                }
            }
        });
    }

    /**
     * Re-point existing lead/deal/quote/order/invoice/delivery/purchase-order
     * rows whose `pipeline_stage_id` still references a global (team_id = null)
     * pipeline stage at the matching per-team stage — matched by stage name
     * within the same pipeline model (Lead-model global stages map only to
     * Lead-model per-team stages, etc.).
     *
     * Only records with `team_id = $teamId` are updated; records from other
     * teams are untouched. Stages whose name does not appear in the per-team
     * pipeline are left unchanged (safe no-op — no data loss, documented as a
     * known limitation so hosts can rename or add the missing stage first
     * and re-run the helper).
     *
     * Running the helper twice is a no-op on the second run because the
     * matching WHERE clause targets `pipeline_stage_id = global_id` and the
     * first run has already replaced every match with the per-team id. The
     * records' `pipeline_id` is moved to the team's pipeline in the same way.
     */
    public static function repointCrmRecordsToTeamPipelines(int $teamId): void
    {
        $prefix = config('laravel-crm.db_table_prefix');

        $models = [
            Lead::class => $prefix.'leads',
            Deal::class => $prefix.'deals',
            Quote::class => $prefix.'quotes',
            Order::class => $prefix.'orders',
            Invoice::class => $prefix.'invoices',
            Delivery::class => $prefix.'deliveries',
            PurchaseOrder::class => $prefix.'purchase_orders',
        ];

        foreach ($models as $modelClass => $recordTable) {
            if (! Schema::hasTable($recordTable) || ! Schema::hasColumn($recordTable, 'pipeline_stage_id')) {
                continue;
            }

            $globalPipelineId = DB::table($prefix.'pipelines')
                ->whereNull('team_id')
                ->where('model', $modelClass)
                ->value('id');

            $teamPipelineId = DB::table($prefix.'pipelines')
                ->where('team_id', $teamId)
                ->where('model', $modelClass)
                ->value('id');

            if ($globalPipelineId === null || $teamPipelineId === null) {
                continue;
            }

            $globalStages = DB::table($prefix.'pipeline_stages')
                ->where('pipeline_id', $globalPipelineId)
                ->whereNull('team_id')
                ->pluck('id', 'name')
                ->all();

            $teamStages = DB::table($prefix.'pipeline_stages')
                ->where('pipeline_id', $teamPipelineId)
                ->where('team_id', $teamId)
                ->pluck('id', 'name')
                ->all();

            foreach ($globalStages as $stageName => $globalStageId) {
                if (! isset($teamStages[$stageName])) {
                    continue;
                }

                $teamStageId = $teamStages[$stageName];

                DB::table($recordTable)
                    ->where('team_id', $teamId)
                    ->where('pipeline_stage_id', $globalStageId)
                    ->update(['pipeline_stage_id' => $teamStageId]);
            }

            // The pipeline as well: the team cannot see the global one, so
            // marking a deal as won found no stage and cleared the one it had.
            // Also for records that an earlier release moved without it.
            if (Schema::hasColumn($recordTable, 'pipeline_id')) {
                DB::table($recordTable)
                    ->where('team_id', $teamId)
                    ->where('pipeline_id', $globalPipelineId)
                    ->update(['pipeline_id' => $teamPipelineId]);
            }
        }
    }

    /**
     * Handle the team "updating" event.
     *
     * @return void
     */
    public function updating(Model $team)
    {
        //
    }

    /**
     * Handle the team "updated" event.
     *
     * @return void
     */
    public function updated(Model $team)
    {
        //
    }

    /**
     * Handle the team "deleting" event.
     *
     * @return void
     */
    public function deleting(Model $team)
    {
        //
    }

    /**
     * Handle the team "deleted" event.
     *
     * @return void
     */
    public function deleted(Model $team)
    {
        //
    }

    /**
     * Handle the team "restored" event.
     *
     * @return void
     */
    public function restored(Model $team)
    {
        //
    }

    /**
     * Handle the team "force deleted" event.
     *
     * @return void
     */
    public function forceDeleted(Model $team)
    {
        //
    }
}
