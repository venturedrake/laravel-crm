<?php

namespace VentureDrake\LaravelCrm\Console;

use Illuminate\Console\Command;
use Spatie\Permission\PermissionRegistrar;
use Throwable;
use VentureDrake\LaravelCrm\Support\SharedRoles;

/**
 * Teams use the shared CRM roles, so a new permission reaches them as soon as
 * those have it, and there is nothing to copy. What is left are the copies that
 * releases up to 2.7.9 gave to every team, until laravelcrm:consolidate-roles
 * has merged them.
 */
class LaravelCrmPermissions extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'laravelcrm:permissions
                           {--created= : Comma-separated ids of permissions the shared roles have just been given. Used by laravelcrm:update}';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Give the teams\' own copies of the default Laravel CRM roles the permissions they never received';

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

        if (! SharedRoles::enabled()) {
            $this->info('The roles table has no team_id column, or Spatie\'s teams are off — there are no team roles.');

            return self::SUCCESS;
        }

        $new = array_map('intval', array_filter(explode(',', (string) $this->option('created'))));
        $failed = 0;

        // Each copy notes what it has been offered, in the transaction that
        // gives it the new permissions. A team that fails, or that this run
        // never reaches, has noted nothing, and gets them on the next run.
        $retried = SharedRoles::latestPermission() !== null;
        SharedRoles::startTracking($new);

        try {
            foreach (SharedRoles::teamPages() as $teamIds) {
                foreach ($teamIds as $teamId) {
                    try {
                        foreach (SharedRoles::bringUpToDate($teamId, $new) as $role => $permissions) {
                            $this->info("Team #{$teamId}, role {$role}: ".implode(', ', $permissions));
                        }
                    } catch (Throwable $e) {
                        $failed++;
                        $this->error("Team #{$teamId} was not changed: ".$e->getMessage());
                    }
                }
            }
        } finally {
            app(PermissionRegistrar::class)->forgetCachedPermissions();
        }

        if ($failed > 0) {
            $this->error("{$failed} teams could not be changed. The others are done, and ".($retried
                ? 'the next run tries these again.'
                : 'laravelcrm:consolidate-roles lists what the roles of these lack.'));

            return self::FAILURE;
        }

        $this->info('LaravelCRM Permissions Update Complete.');

        return self::SUCCESS;
    }
}
