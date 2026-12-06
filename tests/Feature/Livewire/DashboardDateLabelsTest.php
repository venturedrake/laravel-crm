<?php

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Date;
use VentureDrake\LaravelCrm\Livewire\Dashboard;

/*
 * A host app can make now()/today() return CarbonImmutable (Date::use). The chart
 * labels used to step with `$current->addHour()` and throw the result away, which
 * left an immutable $current unchanged: an endless loop on older PHP, and a
 * #[\NoDiscard] error on PHP 8.5. These build the labels under both date classes.
 */

function dashboardDateLabels(string $period): array
{
    $dashboard = new Dashboard;
    $dashboard->period = $period;

    $method = new ReflectionMethod(Dashboard::class, 'getDateLabels');
    $method->setAccessible(true);

    return $method->invoke($dashboard);
}

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-05-15 10:30:00'));
});

afterEach(function () {
    Date::useDefault();
});

dataset('date classes', [
    'immutable' => [CarbonImmutable::class],
    'mutable' => [null],
]);

it('labels every hour of today', function (?string $dateClass) {
    if ($dateClass) {
        Date::use($dateClass);
    }

    $labels = dashboardDateLabels('today');

    expect($labels)->toHaveCount(24)
        ->and($labels[0])->toBe('00:00')
        ->and($labels[23])->toBe('23:00');
})->with('date classes');

it('labels every week of last quarter', function (?string $dateClass) {
    if ($dateClass) {
        Date::use($dateClass);
    }

    $labels = dashboardDateLabels('last_quarter');

    expect($labels)->not->toBeEmpty()
        ->and(count($labels))->toBeLessThan(20)
        ->and($labels[0])->toBe('W1 Dec 29')
        ->and(end($labels))->toBe('W14 Mar 30');

    foreach ($labels as $label) {
        expect($label)->toStartWith('W');
    }
})->with('date classes');

it('labels every month of last year', function (?string $dateClass) {
    if ($dateClass) {
        Date::use($dateClass);
    }

    $labels = dashboardDateLabels('last_year');

    expect($labels)->toHaveCount(12)
        ->and($labels[0])->toBe('Jan 2025')
        ->and($labels[11])->toBe('Dec 2025');
})->with('date classes');
