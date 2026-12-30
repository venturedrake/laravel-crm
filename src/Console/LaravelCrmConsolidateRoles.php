<?php

namespace VentureDrake\LaravelCrm\Console;

use Illuminate\Console\Command;
use Illuminate\Database\QueryException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Spatie\Permission\PermissionRegistrar;
use Throwable;
use VentureDrake\LaravelCrm\Support\SharedRoles;

/**
 * Up to 2.7.9 every team got its own copy of the default roles. This puts the
 * shared role in the place of each copy that a team has not changed: one with
 * the same permissions, and no description of its own.
 *
 * It has to run on an install that is out of memory already, so it goes through
 * SharedRoles, which loads no Spatie models and no permission links.
 */
class LaravelCrmConsolidateRoles extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'laravelcrm:consolidate-roles
                           {--dry-run : Show what would change, and change nothing. This is the default, and wins over --force}
                           {--force : Make the changes}
                           {--remove-app-permissions : Also take your application\'s own permissions away from the shared roles}';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Replace the teams\' unchanged copies of the default Laravel CRM roles with the shared ones';

    /** @var array{roles: int, links: int, assignments: int, kept: int} */
    protected array $totals;

    protected int $dropped;

    protected int $failed;

    /** @var list<array{0: string, 1: string}> the application's foreign keys to roles that are not in role_id_columns */
    protected array $foreignKeys;

    /** @var array<string, int> rows that refer to a copy that would be merged, by such a column */
    protected array $referring;

    /**
     * Execute the console command.
     */
    public function handle(): int
    {
        if (! SharedRoles::enabled()) {
            $this->info('Teams are off, or your roles table has no team_id column. There is nothing to consolidate.');

            return self::SUCCESS;
        }

        // Checked before anything changes.
        try {
            $hostColumns = SharedRoles::hostColumns();
        } catch (InvalidArgumentException $e) {
            $this->error($e->getMessage().' Nothing was changed.');

            return self::FAILURE;
        }

        // Artisan may run the same instance twice.
        $this->totals = ['roles' => 0, 'links' => 0, 'assignments' => 0, 'kept' => 0];
        $this->dropped = $this->failed = 0;
        $this->foreignKeys = SharedRoles::foreignKeyColumns($hostColumns);
        $this->referring = [];

        $force = $this->option('force') && ! $this->option('dry-run');
        $removeAppPermissions = (bool) $this->option('remove-app-permissions');
        $appPermissions = SharedRoles::applicationPermissions();

        if ($force) {
            try {
                $this->merge($hostColumns);

                // Only now. Copies that hold the same application permissions as
                // the shared role are gone, and those without are the same as
                // the shared role once it has lost them too. Not when a team has
                // failed: its copies would look customised, and keep them.
                $removeAppPermissions = $removeAppPermissions && $this->failed === 0;

                if ($removeAppPermissions && $appPermissions !== []) {
                    SharedRoles::removeApplicationPermissions();
                    $this->merge($hostColumns);
                }
            } finally {
                app(PermissionRegistrar::class)->forgetCachedPermissions();
            }
        } else {
            $this->preview($removeAppPermissions && $appPermissions !== []);
        }

        $this->reportKept($removeAppPermissions && $appPermissions !== []);
        $this->reportAppPermissions($appPermissions, $removeAppPermissions, $force);

        $this->table([$force ? 'Done' : 'Would be done', ''], [
            ['Copies replaced by a shared role', $this->totals['roles']],
            ['Permission links removed', $this->totals['links']],
            ['User assignments moved to a shared role', $this->totals['assignments']],
            ['Customised copies kept', $this->totals['kept']],
        ]);

        foreach ($this->referring as $column => $rows) {
            $this->error("{$rows} rows of \"{$column}\" refer to copies that would be merged. Their teams will fail, so that those rows are not lost. Add the column to \"role_id_columns\" in config/laravel-crm.php first, or move the rows in a listener for VentureDrake\LaravelCrm\Events\RoleReplaced.");
        }

        if ($this->dropped > 0) {
            $this->line("{$this->dropped} user assignments ".($force ? 'were' : 'would be').' removed: they gave a user the role of one team in another, which never had any effect.');
        }

        if ($this->failed > 0) {
            $this->error("{$this->failed} teams could not be changed, and keep their copies. The others are done, and you can run this again.");

            if ($this->option('remove-app-permissions') && ! $removeAppPermissions && $appPermissions !== []) {
                $this->error('The shared roles still hold your application\'s permissions, because the copies of every team have to be merged first. Run this again with the same options once the cause is fixed.');
            }

            return self::FAILURE;
        }

        if (! $force) {
            $this->info('Nothing was changed. Back up your database, then run this again with --force.');
        }

        return self::SUCCESS;
    }

    /**
     * Merge every copy that is the same as its shared role, one transaction per
     * team.
     *
     * @param  list<array{0: string, 1: string}>  $hostColumns
     */
    protected function merge(array $hostColumns): void
    {
        foreach (SharedRoles::teamPages() as $page) {
            $teams = SharedRoles::copies($page)->where('identical', true)->pluck('team_id')->unique();

            foreach ($teams as $teamId) {
                try {
                    [$copies, $assignments] = DB::transaction(function () use ($teamId, $hostColumns) {
                        // Read again: someone may have changed one meanwhile.
                        SharedRoles::lockTeam($teamId);
                        $copies = SharedRoles::copies([$teamId])->where('identical', true);
                        $assignments = SharedRoles::countAssignments($copies->pluck('id')->all());

                        SharedRoles::replaceCopies($copies->pluck('shared_id', 'id')->all(), $teamId, $hostColumns, $this->foreignKeys);

                        return [$copies, $assignments];
                    });

                    $this->count($copies, $assignments);
                } catch (Throwable $e) {
                    $this->failed++;
                    $this->error("Team #{$teamId} was not changed: ".$e->getMessage());

                    // 23xxx: a constraint, which here is a foreign key.
                    if ($e instanceof QueryException && str_starts_with((string) $e->getCode(), '23')) {
                        $this->error('If one of your own tables refers to roles, add its column to "role_id_columns" in config/laravel-crm.php, or listen for VentureDrake\LaravelCrm\Events\RoleReplaced.');
                    }
                }
            }
        }
    }

    /**
     * Count what merge() would do.
     */
    protected function preview(bool $removeAppPermissions): void
    {
        foreach (SharedRoles::teamPages() as $page) {
            $copies = $this->mergeable($page, $removeAppPermissions);

            $this->count($copies, SharedRoles::countAssignments($copies->pluck('id')->all()));

            foreach ($this->foreignKeys as [$table, $column]) {
                if ($rows = DB::table($table)->whereIn($column, $copies->pluck('id'))->count()) {
                    $this->referring[$table.'.'.$column] = ($this->referring[$table.'.'.$column] ?? 0) + $rows;
                }
            }
        }
    }

    /**
     * The copies that are the same as their shared role now, or will be once
     * that has lost the application's permissions.
     *
     * @param  list<int|string>  $teamIds
     * @return Collection<int, object>
     */
    protected function mergeable(array $teamIds, bool $removeAppPermissions): Collection
    {
        $copies = SharedRoles::copies($teamIds)->where('identical', true);

        return $removeAppPermissions
            ? $copies->concat(SharedRoles::copies($teamIds, crmOnly: true)->where('identical', true))->unique('id')
            : $copies;
    }

    /**
     * @param  Collection<int, object>  $copies
     * @param  array{moved: int, dropped: int}  $assignments
     */
    protected function count(Collection $copies, array $assignments): void
    {
        $this->totals['roles'] += $copies->count();
        $this->totals['links'] += $copies->sum('links');
        $this->totals['assignments'] += $assignments['moved'];
        $this->dropped += $assignments['dropped'];
    }

    /**
     * List the copies that differ from their shared role, and how.
     */
    protected function reportKept(bool $removeAppPermissions): void
    {
        foreach (SharedRoles::teamPages() as $page) {
            $merged = $this->mergeable($page, $removeAppPermissions)->pluck('id');

            foreach (SharedRoles::copies($page)->whereNotIn('id', $merged) as $copy) {
                $this->totals['kept']++;

                $differences = array_map(
                    fn (string $label, array $names) => $names === [] ? null : $label.' '.$this->names($names),
                    ['lacks', 'has extra'],
                    array_values(SharedRoles::differences($copy, $removeAppPermissions))
                );

                // The team wrote it, and it would be gone with the copy.
                $differences[] = $copy->own_description ? 'has another description' : null;

                $this->line("Kept: team #{$copy->team_id}, role {$copy->name} ".implode('; ', array_filter($differences)));

                // Nobody can save an Owner role, and its users are Owners either way.
                if ($copy->name !== 'Owner' && $users = SharedRoles::countUsers($copy->shared_id, $copy->team_id)) {
                    $this->warn("Team #{$copy->team_id} has {$users} users with the shared role {$copy->name} instead of its own. Saving the role in the CRM moves them to it.");
                }
            }
        }
    }

    /**
     * @param  array<string, list<string>>  $permissions  by role name
     */
    protected function reportAppPermissions(array $permissions, bool $remove, bool $force): void
    {
        foreach ($permissions as $role => $names) {
            $holds = $remove ? ($force ? 'has lost' : 'would lose') : 'holds';

            $this->warn("The shared role {$role} {$holds} these permissions of your application: ".implode(', ', $names).'.');
        }

        if ($permissions !== [] && ! $this->option('remove-app-permissions')) {
            $this->warn('Its users have them in every team, and copies without them are kept. Add --remove-app-permissions to take them away from the shared roles.');
        }
    }

    /**
     * @param  list<string>  $names
     */
    protected function names(array $names): string
    {
        $shown = $this->output->isVerbose() ? $names : array_slice($names, 0, 10);
        $more = count($names) - count($shown);

        return implode(', ', $shown).($more > 0 ? " and {$more} more (-v shows all)" : '');
    }
}
