<?php

use Livewire\Livewire;
use VentureDrake\LaravelCrm\Livewire\Organizations\OrganizationCreate;
use VentureDrake\LaravelCrm\Livewire\Organizations\OrganizationEdit;
use VentureDrake\LaravelCrm\Livewire\Organizations\OrganizationShow;
use VentureDrake\LaravelCrm\Models\Organization;
use VentureDrake\LaravelCrm\Models\Setting;
use VentureDrake\LaravelCrm\Support\Money;

/*
 * Regression cover for #155: organization annual revenue was shown with
 * $organization->currency, a column organizations don't have, so Cknow
 * Money fell back to app.currency (USD) instead of the CRM currency picked
 * in General Settings. The form also hard-coded a "$" prefix.
 */

function setCrmCurrency(string $currency): void
{
    Setting::updateOrCreate(['name' => 'currency'], ['value' => $currency]);
    app('laravel-crm.settings')->forgetCache();
}

function rawAnnualRevenue(Organization $organization)
{
    return $organization->fresh()->getRawOriginal('annual_revenue');
}

beforeEach(function () {
    config(['app.currency' => 'USD', 'money.defaultCurrency' => 'USD']);

    $this->actingAsUser(['crm_access' => 1]);
});

it('shows annual revenue in the CRM currency', function () {
    setCrmCurrency('AUD');

    $organization = Organization::create(['name' => 'Aussie Co', 'annual_revenue' => '1500000.50']);

    Livewire::test(OrganizationShow::class, ['organization' => $organization])
        ->assertOk()
        ->assertSee('A$1,500,000.50');
});

it('does not fall back to USD for a non-dollar CRM currency', function () {
    setCrmCurrency('EUR');

    $organization = Organization::create(['name' => 'Euro Co', 'annual_revenue' => '1500000.50']);

    $html = Livewire::test(OrganizationShow::class, ['organization' => $organization])->html();

    expect($html)->toContain('€1,500,000.50')
        ->not->toContain('$1,500,000.50');
});

it('prefixes the revenue input with the CRM currency symbol', function (string $currency, string $symbol) {
    setCrmCurrency($currency);

    $html = Livewire::test(OrganizationCreate::class)->html();

    // The input name is wire:model="annual_revenue"; the prefix is rendered
    // just before it, so check the symbol appears and the bare "$" doesn't.
    expect($html)->toContain('wire:model="annual_revenue"')
        ->toMatch('/>\s*'.preg_quote($symbol, '/').'\s*</')
        ->not->toMatch('/>\s*\$\s*</');
})->with([
    'AUD' => ['AUD', 'A$'],
    'EUR' => ['EUR', '€'],
]);

it('stores created revenue as cents', function () {
    setCrmCurrency('EUR');

    Livewire::test(OrganizationCreate::class)
        ->set('name', 'Created Co')
        ->set('annual_revenue', '1500000.50')
        ->call('save')
        ->assertHasNoErrors();

    $organization = Organization::where('name', 'Created Co')->first();

    expect(rawAnnualRevenue($organization))->toBe(150000050);
});

it('keeps stored revenue unchanged through an edit', function () {
    setCrmCurrency('AUD');

    $organization = Organization::create(['name' => 'Edit Co', 'annual_revenue' => '1500000.50']);
    expect(rawAnnualRevenue($organization))->toBe(150000050);

    Livewire::test(OrganizationEdit::class, ['organization' => $organization])
        ->assertSet('annual_revenue', 1500000.50)
        ->call('save')
        ->assertHasNoErrors();

    expect(rawAnnualRevenue($organization))->toBe(150000050);
});

it('keeps empty revenue null through an edit', function () {
    $organization = Organization::create(['name' => 'No Revenue Co']);
    expect(rawAnnualRevenue($organization))->toBeNull();

    Livewire::test(OrganizationEdit::class, ['organization' => $organization])
        ->assertSet('annual_revenue', null)
        ->call('save')
        ->assertHasNoErrors();

    expect(rawAnnualRevenue($organization))->toBeNull();
});

it('changes only the display when the CRM currency changes', function () {
    setCrmCurrency('AUD');

    $organization = Organization::create(['name' => 'Switch Co', 'annual_revenue' => '1500000.50']);

    Livewire::test(OrganizationShow::class, ['organization' => $organization])
        ->assertSee('A$1,500,000.50');

    setCrmCurrency('EUR');

    Livewire::test(OrganizationShow::class, ['organization' => $organization->fresh()])
        ->assertSee('€1,500,000.50')
        ->assertDontSee('A$1,500,000.50');

    expect(rawAnnualRevenue($organization))->toBe(150000050);
});

it('resolves currency symbols with a fallback to the code', function () {
    app()->setLocale('en');

    expect(Money::currencySymbol('AUD'))->toBe('A$')
        ->and(Money::currencySymbol('EUR'))->toBe('€')
        ->and(Money::currencySymbol('XYZ'))->toBe('XYZ');

    setCrmCurrency('GBP');

    expect(Money::crmCurrency())->toBe('GBP')
        ->and(Money::currencySymbol())->toBe('£');
});
