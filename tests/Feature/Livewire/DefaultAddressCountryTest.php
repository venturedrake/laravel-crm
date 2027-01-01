<?php

/*
 * The lead and deal forms ignored the configured country (#186).
 *
 * Their organization address always started with United States. It now starts
 * with the country from the CRM settings, like the other address forms.
 *
 * LeadEdit also read the saved address under names that are not columns
 * (`line_1`, `suburb`, `postcode`), so the edit form only showed its state and
 * country.
 */

use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Livewire\Livewire;
use VentureDrake\LaravelCrm\Livewire\Deals\DealCreate;
use VentureDrake\LaravelCrm\Livewire\Deals\DealEdit;
use VentureDrake\LaravelCrm\Livewire\Leads\LeadCreate;
use VentureDrake\LaravelCrm\Livewire\Leads\LeadEdit;
use VentureDrake\LaravelCrm\Models\Deal;
use VentureDrake\LaravelCrm\Models\Lead;
use VentureDrake\LaravelCrm\Models\Organization;
use VentureDrake\LaravelCrm\Models\Pipeline;
use VentureDrake\LaravelCrm\Models\Setting;

class DefaultCountryLeadCreate extends LeadCreate
{
    public function render()
    {
        return '<div></div>';
    }
}

class DefaultCountryLeadEdit extends LeadEdit
{
    public function render()
    {
        return '<div></div>';
    }
}

class DefaultCountryDealCreate extends DealCreate
{
    public function render()
    {
        return '<div></div>';
    }
}

class DefaultCountryDealEdit extends DealEdit
{
    public function render()
    {
        return '<div></div>';
    }
}

function defaultCountryPipeline(string $model): void
{
    $pipeline = Pipeline::create([
        'external_id' => Str::uuid()->toString(),
        'name' => class_basename($model).' Pipeline',
        'model' => $model,
    ]);
    $pipeline->pipelineStages()->create([
        'external_id' => Str::uuid()->toString(),
        'name' => 'First',
        'order' => 0,
    ]);
}

function setDefaultCountry(string $country): void
{
    Setting::updateOrCreate(['name' => 'country'], ['value' => $country]);
    app('laravel-crm.settings')->forgetCache();
}

function defaultCountryLead(array $address = []): Lead
{
    $organization = Organization::create(['name' => 'Harbour Co']);

    if ($address) {
        $organization->addresses()->create($address + ['primary' => 1]);
    }

    return Lead::create([
        'title' => 'Harbour lead',
        'amount' => 100,
        'currency' => 'USD',
        'organization_id' => $organization->id,
    ]);
}

beforeEach(function () {
    $this->actingAsUser(['crm_access' => 1]);
    Gate::before(fn () => true);

    Setting::updateOrCreate(['name' => 'currency'], ['value' => 'USD']);
    Setting::updateOrCreate(['name' => 'team'], ['value' => 'related']);
    Setting::where('name', 'country')->delete();
    app('laravel-crm.settings')->forgetCache();

    defaultCountryPipeline(Lead::class);
    defaultCountryPipeline(Deal::class);
});

it('starts a new lead or deal with the configured country', function (string $component, string $country) {
    setDefaultCountry($country);

    Livewire::test($component)->assertSet('address_country', $country);
})->with([
    'lead' => DefaultCountryLeadCreate::class,
    'deal' => DefaultCountryDealCreate::class,
])->with(['Australia', 'New Zealand']);

it('falls back to United States when no country is configured', function (string $component) {
    Livewire::test($component)->assertSet('address_country', 'United States');
})->with([
    'lead' => DefaultCountryLeadCreate::class,
    'deal' => DefaultCountryDealCreate::class,
]);

it('saves the configured country with the address of a new organization', function () {
    setDefaultCountry('Australia');

    Livewire::test(DefaultCountryLeadCreate::class)
        ->set('title', 'Harbour lead')
        ->set('organization_name', 'Harbour Co')
        ->set('address_line_1', '1 Harbour Street')
        ->call('save')
        ->assertHasNoErrors();

    $address = Organization::where('name', 'Harbour Co')->firstOrFail()->getPrimaryAddress();

    expect($address->line1)->toBe('1 Harbour Street')
        ->and($address->country)->toBe('Australia');
});

it('shows the whole saved address when a lead is edited', function () {
    setDefaultCountry('Australia');

    $lead = defaultCountryLead([
        'line1' => '1 Queen Street',
        'line2' => 'Building B',
        'line3' => 'Level 2',
        'city' => 'Auckland',
        'state' => 'AUK',
        'code' => '1010',
        'country' => 'New Zealand',
    ]);

    Livewire::test(DefaultCountryLeadEdit::class, ['lead' => $lead])
        ->assertSet('address_line_1', '1 Queen Street')
        ->assertSet('address_line_2', 'Building B')
        ->assertSet('address_line_3', 'Level 2')
        ->assertSet('address_suburb', 'Auckland')
        ->assertSet('address_state', 'AUK')
        ->assertSet('address_postcode', '1010')
        ->assertSet('address_country', 'New Zealand');
});

it('uses the configured country when a lead without an address is edited', function () {
    setDefaultCountry('Australia');

    Livewire::test(DefaultCountryLeadEdit::class, ['lead' => defaultCountryLead()])
        ->assertSet('address_country', 'Australia');
});

it('uses the configured country when a deal is edited', function () {
    setDefaultCountry('Australia');

    $deal = Deal::create(['title' => 'Harbour deal', 'amount' => 100, 'currency' => 'USD']);

    Livewire::test(DefaultCountryDealEdit::class, ['deal' => $deal])
        ->assertSet('address_country', 'Australia');
});
