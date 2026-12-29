<?php

namespace VentureDrake\LaravelCrm\Console;

use Illuminate\Console\Command;
use Illuminate\Database\QueryException;
use Illuminate\Support\Composer;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use VentureDrake\LaravelCrm\Models\Deal;
use VentureDrake\LaravelCrm\Models\Delivery;
use VentureDrake\LaravelCrm\Models\Invoice;
use VentureDrake\LaravelCrm\Models\InvoiceLine;
use VentureDrake\LaravelCrm\Models\Lead;
use VentureDrake\LaravelCrm\Models\Order;
use VentureDrake\LaravelCrm\Models\OrderProduct;
use VentureDrake\LaravelCrm\Models\Person;
use VentureDrake\LaravelCrm\Models\Quote;
use VentureDrake\LaravelCrm\Models\QuoteProduct;
use VentureDrake\LaravelCrm\Models\Setting;
use VentureDrake\LaravelCrm\Services\SettingService;
use VentureDrake\LaravelCrm\Support\CrmMigrations;
use VentureDrake\LaravelCrm\Support\CrmPermissions;
use VentureDrake\LaravelCrm\Support\CrmSchema;
use VentureDrake\LaravelCrm\Support\HostTeams;
use VentureDrake\LaravelCrm\Support\SharedRoles;

/**
 * The half of the update that touches the database.
 *
 * Split out from laravelcrm:upgrade — which republishes assets and clears
 * caches, runs from the host's composer hook, and never opens a connection.
 * This command runs migrations, seeders and data backfills, so it stays
 * explicit: an operator (or a deploy script) runs it, once, after the code is
 * in place.
 *
 * It calls laravelcrm:upgrade first, so a human running one command by hand
 * still gets everything.
 *
 * It only touches what the CRM owns. The host's migrations are not run and its
 * permissions are not granted. Changes it has made to published migrations
 * are left alone and reported, and so are changed lookup rows and permissions
 * taken from a role. A default role that was deleted or renamed is made again.
 *
 * Every failure here is fatal. This command used to catch migration and seeder
 * exceptions, downgrade them to warnings and still print "Laravel CRM is now
 * updated", which made a broken upgrade indistinguishable from a clean one in
 * a deploy log — and left the deploy script's `&&` chain running happily on.
 */
class LaravelCrmUpdate extends Command
{
    /**
     * The setting the database schema version is stamped into on success.
     *
     * Distinct from `version`, which Http/Middleware/Settings overwrites with
     * config('laravel-crm.version') on the first web request after a deploy and
     * therefore always reads as current. This one only moves when this command
     * completes, so "code is ahead of database" is detectable.
     */
    public const DB_VERSION_SETTING = 'db_version';

    /**
     * @var SettingService
     */
    private $settingService;

    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'laravelcrm:update
                           {--force : Run without confirmation, for deploy scripts}';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Apply Laravel CRM database migrations, seed data and backfills';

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
    public function __construct(Composer $composer, SettingService $settingService, protected CrmMigrations $crmMigrations)
    {
        parent::__construct();
        $this->composer = $composer;
        $this->settingService = $settingService;
    }

    /**
     * Execute the console command.
     *
     * @return mixed
     */
    public function handle()
    {
        if (! $this->confirmToProceed()) {
            return self::SUCCESS;
        }

        $this->info('Updating Laravel CRM...');

        // The safe half: republishes assets, prunes stale build output and
        // clears cached config/routes/views. Runs first so any stale
        // `config:cache` from the host can't poison reads of freshly-published
        // config or env below, and so an operator running this one command by
        // hand gets the whole upgrade.
        if ($this->call('laravelcrm:upgrade') !== self::SUCCESS) {
            $this->error('laravelcrm:upgrade failed. Laravel CRM has NOT been updated.');

            return self::FAILURE;
        }

        // Before anything is written. Whoever has this many copies may not have
        // the memory for what follows, and an update that dies halfway through
        // the seeding is worse than one that has not started.
        $mergeable = SharedRoles::countMergeable();

        if ($mergeable > SharedRoles::MAX_MERGEABLE) {
            $this->error("Your teams have {$mergeable} copies of the default CRM roles that are the same as the shared ones. Spatie loads all of them on every cache rebuild, which can take more memory than PHP has.");
            $this->error('Back up your database, see what would change with "php artisan laravelcrm:consolidate-roles", and merge them with "php artisan laravelcrm:consolidate-roles --force". Then run "php artisan laravelcrm:update" again. Laravel CRM has NOT been updated.');

            return self::FAILURE;
        }

        $this->info('Publishing migrations...');

        // The published stub set is frozen — nothing new is ever added to it
        // (see LaravelCrmServiceProvider::boot). Migrations added from here on
        // ship as real .php files in database/updates and need no publishing.
        //
        // Published only where the host still has to run them. A file that has
        // run may carry the host's edits, and rewriting it would change
        // nothing in the database.
        try {
            $this->crmMigrations->publish();
        } catch (\Throwable $e) {
            $this->error('Publishing migrations failed: '.$e->getMessage());
            $this->error('Laravel CRM has NOT been updated.');

            return self::FAILURE;
        }

        $this->warnAboutMigrationsLeftAlone();

        // After publishing, so that the `migrate` we ask for finds the CRM's
        // migrations as well and runs everything in order.
        if ($missing = $this->missingHostTables()) {
            $this->error('Laravel CRM needs these tables from your application\'s own migrations, which have not run yet: '.implode(', ', $missing).'.');
            $this->error('Run "php artisan migrate", then "php artisan laravelcrm:update" again. Laravel CRM has NOT been updated.');

            return self::FAILURE;
        }

        if ($this->teamColumnIsMissing()) {
            $this->error('Spatie\'s teams are on (permission.teams), but your roles table has no team_id column yet.');
            $this->error('Run "php artisan migrate", then "php artisan laravelcrm:update" again. If "migrate" does not add the column, create a migration that does with "php artisan permission:setup-teams", even if you have one of that name, and run "migrate" again. Laravel CRM has NOT been updated.');

            return self::FAILURE;
        }

        $this->info('Running migrations...');

        // Fatal, not a warning. A failed ALTER leaves the schema behind the
        // code, and every backfill below reads that schema — carrying on would
        // report success over a half-applied upgrade.
        //
        // Scoped to our own files. The host's pending migrations are its own
        // to run, when and in what order it chooses.
        try {
            if ($this->call('migrate', [
                '--force' => true,
                '--realpath' => true,
                '--path' => $this->crmMigrations->pathsToRun(),
            ]) !== self::SUCCESS) {
                $this->error('Migrations failed. Laravel CRM has NOT been updated.');

                return self::FAILURE;
            }
        } catch (\Throwable $e) {
            $this->error('Migrations failed: '.$e->getMessage());
            $this->error('Laravel CRM has NOT been updated.');

            return self::FAILURE;
        }

        $this->reportMigrationsNotRun();

        $this->info('Reseeding base tables...');

        try {
            $grantedPermissions = CrmPermissions::granted();

            if ($this->callSilent('db:seed', [
                '--class' => 'VentureDrake\LaravelCrm\Database\Seeders\LaravelCrmTablesSeeder',
                '--force' => true,
            ]) !== self::SUCCESS) {
                $this->error('Seeding base tables failed. Laravel CRM has NOT been updated.');

                return self::FAILURE;
            }
        } catch (\Throwable $e) {
            $this->error('Seeding base tables failed: '.$e->getMessage());
            $this->error('Laravel CRM has NOT been updated.');

            return self::FAILURE;
        }

        $this->seedLookupData();

        if (config('laravel-crm.teams')) {
            $this->updateTeamCopies(array_diff($this->crmPermissionIds(), $grantedPermissions));
        }

        // The db_update_* markers below are written with setInstallWide rather
        // than set. A console command has no authenticated user, so a plain
        // set() stamps no team_id and writes a row that web requests — which
        // read Settings through BelongsToTeamsScope — cannot see, leaving the
        // system check reporting an update this command has just completed.
        // setInstallWide also rewrites every row of the same name, so per-team
        // duplicates written by older versions of this package clear too.
        if ($this->settingService->get('db_update_0180') == 0) {
            $this->info('Updating Laravel CRM quote numbers...');

            foreach (Quote::whereNull('number')->get() as $quote) {
                $this->info('Updating Laravel CRM quote #'.$quote->id);

                $quote->update([
                    'quote_id' => $this->settingService->get('quote_prefix').(1000 + $quote->id),
                    'prefix' => $this->settingService->get('quote_prefix'),
                    'number' => 1000 + $quote->id,
                ]);
            }

            $this->info('Updating Laravel CRM quote numbers complete');

            $this->info('Updating Laravel CRM order numbers...');

            foreach (Order::whereNull('number')->get() as $order) {
                $this->info('Updating Laravel CRM order #'.$order->id);

                $order->update([
                    'order_id' => $this->settingService->get('order_prefix').(1000 + $order->id),
                    'prefix' => $this->settingService->get('order_prefix'),
                    'number' => 1000 + $order->id,
                ]);
            }

            $this->settingService->setInstallWide('db_update_0180', 1);
            $this->info('Updating Laravel CRM orders numbers complete');
        }

        if ($this->settingService->get('db_update_0181') == 0) {
            $this->info('Updating Laravel CRM organization linked to person...');

            foreach (Person::whereNotNull('organization_id')->get() as $person) {
                if ($contact = $person->contacts()->create([
                    'team_id' => $person->team_id,
                    'entityable_type' => $person->organization->getMorphClass(),
                    'entityable_id' => $person->organization->id,
                ])) {
                    $person->update([
                        'organization_id' => null,
                    ]);
                }
            }

            $this->settingService->setInstallWide('db_update_0181', 1);
            $this->info('Updating Laravel CRM organization linked to person complete.');
        }

        if ($this->settingService->get('db_update_0191') == 0) {
            $this->info('Updating Laravel CRM split orders, invoices & deliveries...');

            foreach (Order::whereNotNull('quote_id')->get() as $order) {
                if ($order->quote) {
                    foreach ($order->quote->quoteProducts as $quoteProduct) {
                        if ($orderProduct = $order->orderProducts()
                            ->whereNull('quote_product_id')
                            ->where([
                                'product_id' => $quoteProduct->product_id,
                                'price' => $quoteProduct->price,
                            ])->first()) {
                            $orderProduct->update([
                                'quote_product_id' => $quoteProduct->id,
                            ]);
                        }
                    }
                }
            }

            foreach (Invoice::whereNotNull('order_id')->get() as $invoice) {
                if ($invoice->order) {
                    foreach ($invoice->order->orderProducts as $orderProduct) {
                        if ($invoiceLine = $invoice->invoiceLines()
                            ->whereNull('order_product_id')
                            ->where([
                                'product_id' => $orderProduct->product_id,
                                'price' => $orderProduct->price,
                            ])->first()) {
                            $invoiceLine->update([
                                'order_product_id' => $orderProduct->id,
                            ]);
                        }
                    }
                }
            }

            $this->settingService->setInstallWide('db_update_0191', 1);
            $this->info('Updating Laravel CRM split orders, invoices & deliveries complete.');
        }

        if ($this->settingService->get('db_update_0193') == 0) {
            $this->info('Updating Laravel CRM split deliveries...');

            foreach (Delivery::whereNotNull('order_id')->get() as $delivery) {
                if ($delivery->order) {
                    foreach ($delivery->order->orderProducts as $orderProduct) {
                        if ($deliveryProduct = $delivery->deliveryProducts()
                            ->whereNull('quantity')
                            ->where([
                                'order_product_id' => $orderProduct->id,
                            ])->first()) {
                            $deliveryProduct->update([
                                'quantity' => $orderProduct->quantity,
                            ]);
                        }
                    }
                }
            }

            $this->settingService->setInstallWide('db_update_0193', 1);
            $this->info('Updating Laravel CRM split deliveries complete.');
        }

        if ($this->settingService->get('db_update_0194') == 0) {
            $this->info('Updating Laravel CRM delivery numbers...');

            foreach (Delivery::whereNull('number')->get() as $delivery) {
                $this->info('Updating Laravel CRM delivery #'.$delivery->id);

                $delivery->update([
                    'delivery_id' => $this->settingService->get('delivery_prefix').(1000 + $delivery->id),
                    'prefix' => $this->settingService->get('delivery_prefix'),
                    'number' => 1000 + $delivery->id,
                ]);
            }

            $this->settingService->setInstallWide('db_update_0194', 1);
            $this->info('Updating Laravel CRM delivery numbers complete');
        }

        if ($this->settingService->get('db_update_0199') == 0) {
            $this->info('Updating Laravel CRM tax amounts...');

            foreach (QuoteProduct::whereNull('tax_amount')->get() as $quoteProduct) {
                $this->info('Updating Laravel CRM quote product tax #'.$quoteProduct->id);

                if ($quoteProduct->product && $quoteProduct->product->taxRate) {
                    $taxRate = $quoteProduct->product->taxRate->rate;
                } elseif ($quoteProduct->product && $quoteProduct->product->tax_rate) {
                    $taxRate = $quoteProduct->product->tax_rate;
                } else {
                    $taxRate = optional(Setting::where('name', 'tax_rate')->first())->value ?? 0;
                }

                $quoteProduct->update([
                    'tax_rate' => $taxRate,
                    'tax_amount' => $quoteProduct->amount * ($taxRate / 100),
                ]);
            }

            foreach (OrderProduct::whereNull('tax_amount')->get() as $orderProduct) {
                $this->info('Updating Laravel CRM order product tax #'.$orderProduct->id);

                if ($orderProduct->product && $orderProduct->product->taxRate) {
                    $taxRate = $orderProduct->product->taxRate->rate;
                } elseif ($orderProduct->product && $orderProduct->product->tax_rate) {
                    $taxRate = $orderProduct->product->tax_rate;
                } else {
                    $taxRate = optional(Setting::where('name', 'tax_rate')->first())->value ?? 0;
                }

                $orderProduct->update([
                    'tax_rate' => $taxRate,
                    'tax_amount' => $orderProduct->amount * ($taxRate / 100),
                ]);
            }

            foreach (InvoiceLine::whereNull('tax_amount')->get() as $invoiceLine) {
                $this->info('Updating Laravel CRM invoice line tax #'.$invoiceLine->id);

                if ($invoiceLine->product && $invoiceLine->product->taxRate) {
                    $taxRate = $invoiceLine->product->taxRate->rate;
                } elseif ($invoiceLine->product && $invoiceLine->product->tax_rate) {
                    $taxRate = $invoiceLine->product->tax_rate;
                } else {
                    $taxRate = optional(Setting::where('name', 'tax_rate')->first())->value ?? 0;
                }

                $invoiceLine->update([
                    'tax_rate' => $taxRate,
                    'tax_amount' => ($invoiceLine->amount * ($taxRate / 100)) / 100,
                ]);
            }

            $this->settingService->setInstallWide('db_update_0199', 1);
            $this->info('Updating Laravel CRM tax amounts complete');
        }

        if ($this->settingService->get('db_update_1200') == 0) {
            $this->info('Updating Laravel CRM pipeline tables');

            $this->callSilent('db:seed', [
                '--class' => 'VentureDrake\LaravelCrm\Database\Seeders\LaravelCrmPipelineTablesSeeder',
                '--force' => true,
            ]);

            foreach (Lead::whereNull('number')->get() as $lead) {
                $this->info('Updating Laravel CRM lead #'.$lead->id);

                $lead->update([
                    'lead_id' => $this->settingService->get('lead_prefix').(1000 + $lead->id),
                    'prefix' => $this->settingService->get('lead_prefix'),
                    'number' => 1000 + $lead->id,
                ]);
            }

            foreach (Deal::whereNull('number')->get() as $deal) {
                $this->info('Updating Laravel CRM deal #'.$deal->id);

                $deal->update([
                    'deal_id' => $this->settingService->get('deal_prefix').(1000 + $deal->id),
                    'prefix' => $this->settingService->get('deal_prefix'),
                    'number' => 1000 + $deal->id,
                ]);
            }

            $this->settingService->setInstallWide('db_update_1200', 1);
            $this->info('Updating Laravel CRM pipeline tables complete.');
        }

        // The CRM's own flag, as in TeamObserver and BelongsToTeamsScope. A host
        // may use Spatie teams while its CRM has none, and would see every
        // team's copy.
        $teams = (bool) config('laravel-crm.teams');
        $teamsProblem = $teams ? HostTeams::problem() : null;
        $backfillPending = $this->settingService->get('db_update_1201') == 0;

        // Owed again, although an earlier release marked the backfill as done:
        // some teams were never seeded, or we cannot tell. The marker goes back
        // to 0 first, so that a run that fails halfway, or cannot start, is
        // picked up again by the next one.
        if (! $backfillPending && $teams && ($teamsProblem !== null || HostTeams::hasUnseededTeams())) {
            $this->settingService->setInstallWide('db_update_1201', 0);
            $backfillPending = true;
        }

        if ($teamsProblem !== null) {
            $this->warn($teamsProblem);
            $this->warn('Teams may be missing CRM pipelines or lookup data. Run "php artisan laravelcrm:update" again once this is fixed.');
        } elseif ($backfillPending) {
            // Back-fill per-team CRM lookup data + pipelines for every pre-existing
            // team (e.g. a Jetstream personal team created before the CRM was
            // installed). Without this, `/leads/create` on a teams-enabled host
            // renders against an empty per-team pipeline and trips the null-pipeline
            // bug. Idempotent — a table or pipeline the team already has rows in is
            // left alone.
            // Skipped entirely when teams are off, but the marker still flips so
            // subsequent runs don't re-check.
            if ($teams) {
                $this->info('Back-filling per-team CRM data for existing teams');

                HostTeams::backfill(
                    fn ($team) => $this->info('Back-filling per-team CRM data for team #'.$team->getKey())
                );
            }

            $this->settingService->setInstallWide('db_update_1201', 1);
        }

        // Only stamped on the success path, and install-wide for the same
        // reason as the db_update_* markers above. SystemCheckService reads it
        // back to answer "is the code ahead of the database?", so stamping it
        // after a partial run would silence the very alert that would have told
        // the operator to re-run this command.
        $this->settingService->setInstallWide(
            self::DB_VERSION_SETTING,
            config('laravel-crm.version')
        );

        $this->reportRoles();

        $this->info('Laravel CRM is now updated.');

        return self::SUCCESS;
    }

    /**
     * Seed the default lead sources, once per install.
     *
     * Not fatal: this is reference data, not schema.
     */
    protected function seedLookupData(): void
    {
        $this->info('Seeding lookup data...');

        try {
            $this->callSilent('laravelcrm:lead-sources');
        } catch (\Throwable $e) {
            $this->warn('Could not run laravelcrm:lead-sources: '.$e->getMessage());
            $this->warn('Run "php artisan laravelcrm:lead-sources" manually to finish seeding it.');
        }
    }

    /**
     * Hand the permissions this run granted for the first time on to the copies
     * of the default roles that earlier releases gave to every team.
     *
     * Not fatal. A team is done as a whole or not at all, so a team that this
     * run does not reach is recognised by its Owner role and completed by the
     * next one. See SharedRoles::bringUpToDate().
     *
     * @param  array<int, int>  $created  ids no shared CRM role held before this run
     */
    protected function updateTeamCopies(array $created): void
    {
        try {
            $delivered = $this->call('laravelcrm:permissions', ['--created' => implode(',', $created)]) === self::SUCCESS;
        } catch (\Throwable $e) {
            $this->warn($e->getMessage());
            $delivered = false;
        }

        if (! $delivered) {
            $this->warn('laravelcrm:permissions did not finish, so some teams may be missing new permissions. The next laravelcrm:update tries again.');
        }
    }

    /**
     * What is left for laravelcrm:consolidate-roles to do.
     */
    protected function reportRoles(): void
    {
        if (! SharedRoles::enabled()) {
            return;
        }

        if ($mergeable = SharedRoles::countMergeable()) {
            $this->line("Your teams have {$mergeable} copies of the default CRM roles that are the same as the shared ones. \"php artisan laravelcrm:consolidate-roles\" shows them, and merges them with --force.");
        }

        foreach (SharedRoles::applicationPermissions() as $role => $permissions) {
            $this->warn("The shared role {$role} holds permissions of your application, so its users have them in every team: ".implode(', ', $permissions).'.');
        }

        if (isset($role)) {
            $this->warn('If that is not what you want, "php artisan laravelcrm:consolidate-roles --force --remove-app-permissions" removes them.');
        }
    }

    /**
     * @return list<int>
     */
    protected function crmPermissionIds(): array
    {
        $table = config('permission.table_names.permissions');

        if (! $table || ! CrmSchema::hasColumns($table, ['crm_permission'])) {
            return [];
        }

        return DB::table($table)->where('crm_permission', 1)->pluck('id')->all();
    }

    /**
     * The host's tables that our migrations and seeders cannot do without, and
     * that do not exist yet. On an empty database that is the normal state,
     * because the host's migrations are not ours to run.
     *
     * Without this check the first CRM migration fails halfway, on a foreign
     * key to users, and leaves tables behind that make `migrate` fail as well.
     *
     * @return list<string>
     */
    protected function missingHostTables(): array
    {
        // Only to install the CRM: its first migrations have foreign keys to
        // it. An installed CRM whose host has since renamed the table, or keeps
        // it on another connection, has nothing for `migrate` to add.
        $installed = $this->canQuery(config('laravel-crm.db_table_prefix').'settings');

        $missing = $installed || $this->canQuery('users') ? [] : ['users'];

        // Our copy of this one is not run when the host has its own.
        $roles = config('permission.table_names.roles');

        foreach ($this->crmMigrations->inspect()['held'] as $file) {
            if (str_ends_with($file, '_create_permission_tables.php') && $roles && ! $this->canQuery($roles)) {
                $missing[] = $roles;
            }

            // Our add_team_id_to_xero_tokens_table changes this one.
            if (str_ends_with($file, '_create_xero_tokens_table.php') && ! $this->canQuery('xero_tokens')) {
                $missing[] = 'xero_tokens';
            }
        }

        // Clearing the permission cache is part of both.
        $permissionStore = config('permission.cache.store', 'default');
        $stores = [config('cache.default'), $permissionStore === 'default' ? null : $permissionStore];

        foreach (array_filter($stores) as $store) {
            $cache = config("cache.stores.{$store}");

            if (($cache['driver'] ?? null) !== 'database') {
                continue;
            }

            $table = $cache['table'] ?? 'cache';

            if (! $this->canQuery($table, $cache['connection'] ?? null)) {
                $missing[] = $table;
            }
        }

        return array_values(array_unique($missing));
    }

    /**
     * Whether Spatie's teams were turned on for a roles table that was created
     * without them. The column comes from Spatie's add_teams_fields migration,
     * which is the host's to run, and seeding the roles needs it.
     *
     * No roles table at all is fine: ours is created with the column.
     */
    protected function teamColumnIsMissing(): bool
    {
        $roles = config('permission.table_names.roles');

        return config('permission.teams') && $roles && $this->canQuery($roles) && ! $this->canQuery($roles, column: 'team_id');
    }

    /**
     * Whether a table, or a column of it, exists, by using it.
     * Schema::hasTable() misses tables that queries do reach: `database.table`
     * on Laravel 11, and on PostgreSQL those in a later schema of the search
     * path.
     */
    protected function canQuery(string $table, ?string $connection = null, ?string $column = null): bool
    {
        try {
            // Qualified, because SQLite reads an unknown "column" as a string.
            DB::connection($connection)->table($table)
                ->when($column !== null, fn ($query) => $query->whereNull($table.'.'.$column))
                ->exists();

            return true;
        } catch (QueryException) {
            return false;
        }
    }

    /**
     * Name the published migrations this run did not touch, and why.
     */
    protected function warnAboutMigrationsLeftAlone(): void
    {
        $migrations = $this->crmMigrations->inspect();

        $this->warnWithFiles(
            $migrations['changed'],
            'published Laravel CRM migration(s) differ from the ones this release ships. They have already run, so they were left as they are:'
        );

        if ($migrations['held'] !== []) {
            $this->warnWithFiles(
                $migrations['held'],
                'migration(s) share a name with a Laravel CRM migration but differ from it. They may be yours, so they were neither changed nor run:'
            );
            $this->warn('If one is an old copy of the Laravel CRM migration, delete it and run "php artisan laravelcrm:update" again.');
        }
    }

    /**
     * Name what is still pending now that our own migrations have run.
     */
    protected function reportMigrationsNotRun(): void
    {
        $migrations = $this->crmMigrations->inspect();

        if ($migrations['duplicates'] !== []) {
            $this->warnWithFiles(
                $migrations['duplicates'],
                'migration(s) are second copies of Laravel CRM migrations that have already run under another timestamp or name. They were not run:',
                PHP_INT_MAX
            );
            $this->warn('Delete the '.count($migrations['duplicates']).' second copies above. "php artisan migrate" would run them again and may fail.');
        }

        if ($migrations['orphans'] !== []) {
            $this->warnWithFiles(
                $migrations['orphans'],
                'Laravel CRM migration(s) have already run here from files that are no longer in database/migrations. These copies have another timestamp or name, and were not run:',
                PHP_INT_MAX
            );
            $this->warn('Do not just delete the '.count($migrations['orphans']).' above: a new database may have no others. "php artisan migrate" would run them again here and may fail. Run "php artisan schema:dump" and commit the dump, then delete them.');
        }

        if ($others = count($this->crmMigrations->otherPending())) {
            $this->warn("{$others} other pending migration(s) do not belong to Laravel CRM and were not run. Run \"php artisan migrate\" to apply them.");
        }
    }

    /**
     * @param  list<string>  $files
     * @param  int  $limit  how many to name; all of them where the user has to do something with each
     */
    protected function warnWithFiles(array $files, string $message, int $limit = 10): void
    {
        if ($files === []) {
            return;
        }

        $this->warn(count($files).' '.$message);

        foreach (array_slice($files, 0, $limit) as $file) {
            $this->warn('  - '.basename($file));
        }

        if (($remaining = count($files) - $limit) > 0) {
            $this->warn("  ... and {$remaining} more.");
        }
    }

    /**
     * Whether to go ahead.
     *
     * Only ever asks on a production console with a real operator in front of
     * it. Defaults to yes so a deploy script that inherited the old
     * no-confirmation behaviour and does not pass --force still proceeds.
     */
    protected function confirmToProceed(): bool
    {
        if ($this->option('force') || ! $this->input->isInteractive()) {
            return true;
        }

        if (! app()->environment('production')) {
            return true;
        }

        return $this->confirm('Application in production. Run Laravel CRM database updates?', true);
    }
}
