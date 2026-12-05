<?php

use Illuminate\Support\Carbon;
use Livewire\Livewire;
use VentureDrake\LaravelCrm\Livewire\Activities\ActivityFeed;
use VentureDrake\LaravelCrm\Livewire\Activities\ActivityIndex;
use VentureDrake\LaravelCrm\Models\Activity;
use VentureDrake\LaravelCrm\Models\Lead;
use VentureDrake\LaravelCrm\Models\Setting;
use VentureDrake\LaravelCrm\Support\CrmTimezone;

/*
 * Issue #159. Both activity timelines hard-coded `m/d/Y h:i A` on the raw app-timezone
 * created_at. The app timezone here is UTC and the CRM timezone Australia/Sydney, so
 * 22:08 UTC on 4 Dec is 09:08 AEDT on 5 Dec: the expected output pins both the
 * day/month order and the date boundary.
 */

function timestampActivity(array $attributes = []): Activity
{
    // recordable_type stays null so the timeline item does not mount an item
    // sub-component, whose blade reaches for tables TestSchema lacks.
    return Activity::create(array_merge([
        'log_name' => 'default',
        'created_at' => Carbon::parse('2026-12-04 22:08:00', 'UTC'),
    ], $attributes));
}

function setCrmSettings(array $settings): void
{
    foreach ($settings as $name => $value) {
        Setting::updateOrCreate(['name' => $name], ['value' => $value]);
    }
}

beforeEach(function () {
    expect(config('app.timezone'))->toBe('UTC');
});

it('formats a system timestamp on the CRM clock in the configured formats', function (array $settings, string $expected) {
    setCrmSettings($settings);

    expect(CrmTimezone::formatDateTime(Carbon::parse('2026-12-04 22:08:00', 'UTC')))->toBe($expected);
})->with([
    'd/m/Y h:i A' => [['timezone' => 'Australia/Sydney', 'date_format' => 'd/m/Y', 'time_format' => 'h:i A'], '05/12/2026 09:08 AM'],
    'm/d/Y g:i A' => [['timezone' => 'Australia/Sydney', 'date_format' => 'm/d/Y', 'time_format' => 'g:i A'], '12/05/2026 9:08 AM'],
    'd/m/Y H:i' => [['timezone' => 'Australia/Sydney', 'date_format' => 'd/m/Y', 'time_format' => 'H:i'], '05/12/2026 09:08'],
    'config fallback' => [[], '2026-12-04 10:08 PM'],
]);

it('does not change the timestamp it formats', function () {
    setCrmSettings(['timezone' => 'Australia/Sydney', 'date_format' => 'd/m/Y', 'time_format' => 'H:i']);

    $at = Carbon::parse('2026-12-04 22:08:00', 'UTC');

    CrmTimezone::formatDateTime($at);
    CrmTimezone::formatDateTime($at->toImmutable());

    expect($at->getTimezone()->getName())->toBe('UTC')
        ->and($at->format('Y-m-d H:i'))->toBe('2026-12-04 22:08');
});

it('shows activity feed timestamps in the CRM date format and timezone', function (string $scope) {
    setCrmSettings(['timezone' => 'Australia/Sydney', 'date_format' => 'd/m/Y', 'time_format' => 'H:i']);

    $user = $this->actingAsUserWithPermissions([]);

    timestampActivity([
        'causeable_type' => $user->getMorphClass(),
        'causeable_id' => $user->id,
    ]);

    Livewire::test(ActivityFeed::class, ['scope' => $scope])
        ->assertSee('05/12/2026 09:08')
        ->assertDontSee('12/05/2026');
})->with(['mine', 'all']);

it('shows related-record timeline timestamps in the CRM date format and timezone', function () {
    setCrmSettings(['timezone' => 'Australia/Sydney', 'date_format' => 'd/m/Y', 'time_format' => 'H:i']);

    $this->actingAsUserWithPermissions([]);

    $lead = Lead::create(['title' => 'A lead', 'currency' => 'USD']);

    timestampActivity([
        'timelineable_type' => $lead->getMorphClass(),
        'timelineable_id' => $lead->id,
    ]);

    Livewire::test(ActivityIndex::class, ['model' => $lead])
        ->assertSee('05/12/2026 09:08')
        ->assertDontSee('12/05/2026');
});

it('has no hard-coded timestamp format left in the activity views', function () {
    $offenders = [];

    foreach (glob(__DIR__.'/../../../resources/views/livewire/activities/*.blade.php') as $file) {
        if (str_contains(file_get_contents($file), 'created_at->format(')) {
            $offenders[] = basename($file);
        }
    }

    expect(glob(__DIR__.'/../../../resources/views/livewire/activities/*.blade.php'))->not->toBeEmpty()
        ->and($offenders)->toBe([]);
});
