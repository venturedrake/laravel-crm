<?php

namespace VentureDrake\LaravelCrm\Console;

use Illuminate\Console\Command;
use Illuminate\Support\Composer;
use Illuminate\Support\Facades\DB;
use Ramsey\Uuid\Uuid;
use VentureDrake\LaravelCrm\Models\LeadSource;
use VentureDrake\LaravelCrm\Models\Setting;

class LaravelCrmLeadSources extends Command
{
    protected const SEEDED_SETTING = 'db_seeded_lead_sources';

    protected const DEFAULTS = [
        'Website',
        'Referral',
        'Cold Call',
        'Email Campaign',
        'Social Media',
        'Trade Show',
        'Partner',
        'Organic Search',
    ];

    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'laravelcrm:lead-sources';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Seed default Laravel CRM lead sources';

    /**
     * The Composer instance.
     *
     * @var \Illuminate\Foundation\Composer
     */
    protected $composer;

    public function __construct(Composer $composer)
    {
        parent::__construct();
        $this->composer = $composer;
    }

    /**
     * Seeds once. After that the list is the host's: a source it renamed or
     * deleted must not come back, so nothing is matched by name again.
     */
    public function handle(): int
    {
        if (Setting::withoutGlobalScopes()->where('name', self::SEEDED_SETTING)->exists()) {
            $this->info('LaravelCRM lead sources have already been seeded.');

            return self::SUCCESS;
        }

        // Installs from before the flag was recorded. Soft-deleted sources
        // count: a host that deleted them all was still seeded.
        if (LeadSource::withoutGlobalScopes()->exists()) {
            $this->markSeeded();
            $this->info('LaravelCRM lead sources already exist. Nothing to seed.');

            return self::SUCCESS;
        }

        $this->info('Seeding default LaravelCRM lead sources...');

        DB::transaction(function () {
            foreach (self::DEFAULTS as $name) {
                LeadSource::create(['name' => $name, 'external_id' => Uuid::uuid4()->toString()]);
                $this->info('  → Created lead source: '.$name);
            }

            $this->markSeeded();
        });

        $this->info('LaravelCRM Lead Sources seed complete ('.count(self::DEFAULTS).' created).');

        return self::SUCCESS;
    }

    protected function markSeeded(): void
    {
        app('laravel-crm.settings')->setInstallWide(self::SEEDED_SETTING, 1);
    }
}
