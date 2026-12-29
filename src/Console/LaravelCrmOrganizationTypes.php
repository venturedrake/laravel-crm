<?php

namespace VentureDrake\LaravelCrm\Console;

use Illuminate\Console\Command;
use Illuminate\Support\Composer;
use VentureDrake\LaravelCrm\Console\Concerns\SeedsTeamLookups;

class LaravelCrmOrganizationTypes extends Command
{
    use SeedsTeamLookups;

    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'laravelcrm:organizationtypes';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Migrate Laravel CRM Organization Types';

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
        $this->info('Updating LaravelCRM Organization Types...');

        if (($exitCode = $this->seedTeamLookups('organization_types', 'organization types')) !== self::SUCCESS) {
            return $exitCode;
        }

        $this->info('LaravelCRM Organization Types Update Complete.');

        return self::SUCCESS;
    }
}
