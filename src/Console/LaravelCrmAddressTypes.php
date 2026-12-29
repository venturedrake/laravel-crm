<?php

namespace VentureDrake\LaravelCrm\Console;

use Illuminate\Console\Command;
use Illuminate\Support\Composer;
use VentureDrake\LaravelCrm\Console\Concerns\SeedsTeamLookups;

class LaravelCrmAddressTypes extends Command
{
    use SeedsTeamLookups;

    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'laravelcrm:addresstypes';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Migrate Laravel CRM address types';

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
        $this->info('Updating LaravelCRM Address Types...');

        if (($exitCode = $this->seedTeamLookups('address_types', 'address types')) !== self::SUCCESS) {
            return $exitCode;
        }

        $this->info('LaravelCRM Address Types Update Complete.');

        return self::SUCCESS;
    }
}
