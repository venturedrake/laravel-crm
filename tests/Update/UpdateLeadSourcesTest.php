<?php

use Illuminate\Support\Facades\DB;
use VentureDrake\LaravelCrm\Models\LeadSource;

test('a new install gets the default lead sources', function () {
    $this->installCrm();

    expect(LeadSource::count())->toBe(8);
});

test('deleted and renamed lead sources do not come back', function () {
    $this->installCrm();
    LeadSource::where('name', 'Partner')->first()->delete();
    LeadSource::where('name', 'Trade Show')->first()->forceDelete();
    LeadSource::where('name', 'Website')->first()->update(['name' => 'Our site']);

    expect($this->runUpdate())->toBe(0, $this->output)
        ->and(LeadSource::withTrashed()->count())->toBe(7)
        ->and(LeadSource::whereIn('name', ['Partner', 'Trade Show', 'Website'])->count())->toBe(0);
});

test('an install from before the flag keeps its lead sources as they are', function (Closure $change, int $rows) {
    $this->installCrm();
    $change();
    DB::table('crm_settings')->where('name', 'db_seeded_lead_sources')->delete();

    expect($this->runUpdate())->toBe(0, $this->output)
        ->and(LeadSource::withTrashed()->count())->toBe($rows)
        ->and((int) DB::table('crm_settings')->where('name', 'db_seeded_lead_sources')->value('value'))->toBe(1);
})->with([
    'one removed for good' => [fn () => LeadSource::where('name', 'Partner')->first()->forceDelete(), 7],
    'all deleted' => [fn () => LeadSource::query()->delete(), 8],
]);

test('lead sources emptied after the flag was set stay empty', function () {
    $this->installCrm();
    LeadSource::query()->forceDelete();

    expect($this->runUpdate())->toBe(0, $this->output)
        ->and(LeadSource::withTrashed()->count())->toBe(0);
});
