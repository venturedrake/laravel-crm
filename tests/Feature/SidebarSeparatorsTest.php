<?php

use Illuminate\Testing\TestResponse;
use VentureDrake\LaravelCrm\Models\Setting;

/**
 * Sidebar separators in resources/views/layouts/app.blade.php.
 *
 * Each separator sits under a group of menu items that are gated by module and
 * permission. A separator that only checked permissions (or nothing at all)
 * rendered even when every item in its group was hidden, leaving two `<hr>`s in
 * a row. The rule now is: a separator renders only if the group above it does.
 */
function sidebarDefaultModules(): array
{
    return [
        'leads', 'deals', 'quotes', 'orders', 'invoices', 'deliveries',
        'purchase-orders', 'teams', 'chat', 'email-marketing', 'sms-marketing',
        'features', 'monitoring',
    ];
}

/**
 * Render the full layout via the updates page, kept offline the same way
 * UpdatesPageTest does it.
 */
function renderSidebar(array $permissions, array $modules): TestResponse
{
    config(['laravel-crm.modules' => $modules]);
    config(['laravel-crm.version' => '2.0.0']);

    Setting::create(['name' => 'install_id', 'value' => 'sidebar-separators-test']);
    Setting::create(['name' => 'version', 'value' => '2.0.0']);
    Setting::create(['name' => 'version_latest', 'value' => '2.0.0']);

    app('laravel-crm.settings')->forgetCache();

    test()->actingAsUserWithPermissions(array_merge(['view crm updates'], $permissions));

    return test()->get(route('laravel-crm.updates.index'));
}

/**
 * The slice of the sidebar between the Teams link and the Products link.
 */
function sidebarTeamsToProducts(string $html): string
{
    $start = strpos($html, 'href="'.url(route('laravel-crm.teams.index')).'"');
    $end = strpos($html, 'href="'.url(route('laravel-crm.products.index')).'"');

    expect($start)->not->toBeFalse()
        ->and($end)->not->toBeFalse()
        ->and($end)->toBeGreaterThan($start);

    return substr($html, $start, $end - $start);
}

const SIDEBAR_DOUBLE_HR = '/<hr\b[^>]*>\s*<hr\b/';

it('renders a single separator after Teams when features and monitoring are disabled', function () {
    $modules = array_values(array_diff(sidebarDefaultModules(), ['features', 'monitoring']));

    $response = renderSidebar(
        ['view crm teams', 'view crm products', 'view crm features', 'view crm monitors'],
        $modules,
    );

    $response->assertOk();
    $slice = sidebarTeamsToProducts($response->getContent());

    expect($slice)->not->toMatch(SIDEBAR_DOUBLE_HR)
        ->and(substr_count($slice, '<hr'))->toBe(1);
});

it('renders the Features/Monitors group between two separators when those modules are on', function () {
    $response = renderSidebar(
        ['view crm teams', 'view crm products', 'view crm features', 'view crm monitors'],
        sidebarDefaultModules(),
    );

    $response->assertOk();
    $slice = sidebarTeamsToProducts($response->getContent());

    $monitorsHref = 'href="'.url(route('laravel-crm.monitors.index')).'"';

    expect($slice)->toContain('href="'.url(route('laravel-crm.features.index')).'"')
        ->and($slice)->toContain($monitorsHref)
        ->and(substr_count($slice, '<hr'))->toBe(2)
        ->and(strrpos($slice, '<hr'))->toBeGreaterThan(strpos($slice, $monitorsHref));
});

it('never renders two separators in a row when every gated group is empty', function () {
    $modules = array_values(array_diff(sidebarDefaultModules(), ['features', 'monitoring']));

    $response = renderSidebar(['view crm features', 'view crm monitors'], $modules);

    $response->assertOk();
    $html = $response->getContent();

    expect($html)->toContain('href="'.url(route('laravel-crm.dashboard')).'"')
        ->and($html)->not->toMatch(SIDEBAR_DOUBLE_HR);
});
