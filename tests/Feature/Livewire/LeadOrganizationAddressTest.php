<?php

/*
 * A lead with a new organization lost the address typed on the lead form (#167).
 *
 * The lead and deal forms send the address as `address_line_1`,
 * `address_suburb`, `address_postcode` and so on, but
 * OrganizationService::createFromRelated() only read the column names, and
 * wrote the city to `suburb`, which is not a column. The organization got an
 * empty primary address, and its Edit form showed blank fields and the first
 * country. The service now reads both sets of keys, writes `city`, and saves
 * no address when nothing was typed.
 */

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Livewire\Livewire;
use VentureDrake\LaravelCrm\Livewire\Deals\DealCreate;
use VentureDrake\LaravelCrm\Livewire\Leads\LeadCreate;
use VentureDrake\LaravelCrm\Livewire\Organizations\OrganizationEdit;
use VentureDrake\LaravelCrm\Models\Address;
use VentureDrake\LaravelCrm\Models\Deal;
use VentureDrake\LaravelCrm\Models\Lead;
use VentureDrake\LaravelCrm\Models\Organization;
use VentureDrake\LaravelCrm\Models\Pipeline;
use VentureDrake\LaravelCrm\Models\Setting;
use VentureDrake\LaravelCrm\Services\OrganizationService;

class AddressLeadCreate extends LeadCreate
{
    public function render()
    {
        return '<div></div>';
    }
}

class AddressOrganizationEdit extends OrganizationEdit
{
    public function render()
    {
        return '<div></div>';
    }
}

function addressPipeline(string $model): void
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

function createLeadWithAddress(array $address = [])
{
    $component = Livewire::test(AddressLeadCreate::class)
        ->set('title', 'Preservation lead')
        ->set('person_name', 'Pat Smith')
        ->set('organization_name', 'Preservation Co');

    foreach ($address as $property => $value) {
        $component->set($property, $value);
    }

    return $component->call('save')->assertHasNoErrors();
}

function fullAddress(): array
{
    return [
        'address_line_1' => '99 Preservation Road',
        'address_line_2' => 'Building B',
        'address_line_3' => 'Level 2',
        'address_suburb' => 'Sydney',
        'address_state' => 'NSW',
        'address_postcode' => '2099',
        'address_country' => 'Australia',
    ];
}

function primaryAddressOf(Organization $organization): Address
{
    return $organization->addresses()->where('primary', 1)->firstOrFail();
}

beforeEach(function () {
    $this->actingAsUser(['crm_access' => 1]);
    Gate::before(fn () => true);

    Setting::updateOrCreate(['name' => 'currency'], ['value' => 'USD']);
    Setting::updateOrCreate(['name' => 'team'], ['value' => 'related']);
    app('laravel-crm.settings')->forgetCache();

    addressPipeline(Lead::class);
    addressPipeline(Deal::class);
});

it('saves the address typed on the lead form to the new organization', function () {
    createLeadWithAddress(fullAddress());

    $organization = Organization::where('name', 'Preservation Co')->firstOrFail();
    $address = primaryAddressOf($organization);

    expect($organization->addresses()->count())->toBe(1)
        ->and($address->line1)->toBe('99 Preservation Road')
        ->and($address->line2)->toBe('Building B')
        ->and($address->line3)->toBe('Level 2')
        ->and($address->city)->toBe('Sydney')
        ->and($address->state)->toBe('NSW')
        ->and($address->code)->toBe('2099')
        ->and($address->country)->toBe('Australia')
        ->and((bool) $address->primary)->toBeTrue();
});

it('leaves the optional lines empty when they are not typed', function () {
    createLeadWithAddress([
        'address_line_1' => '99 Preservation Road',
        'address_suburb' => 'Sydney',
        'address_postcode' => '2099',
        'address_country' => 'Australia',
    ]);

    $address = primaryAddressOf(Organization::where('name', 'Preservation Co')->firstOrFail());

    expect($address->line1)->toBe('99 Preservation Road')
        ->and($address->line2)->toBeNull()
        ->and($address->line3)->toBeNull()
        ->and($address->city)->toBe('Sydney')
        ->and($address->code)->toBe('2099')
        ->and($address->country)->toBe('Australia');
});

it('shows the address on the organization edit form', function () {
    createLeadWithAddress(fullAddress());

    $organization = Organization::where('name', 'Preservation Co')->firstOrFail();

    Livewire::test(AddressOrganizationEdit::class, ['organization' => $organization])
        ->assertSet('addresses.0.line1', '99 Preservation Road')
        ->assertSet('addresses.0.city', 'Sydney')
        ->assertSet('addresses.0.code', '2099')
        ->assertSet('addresses.0.country', 'Australia');
});

it('keeps the address when the lead is converted to a deal', function () {
    createLeadWithAddress(fullAddress());

    $lead = Lead::firstOrFail();
    $organization = $lead->organization;

    Livewire::test(DealCreate::class, ['fromModelType' => 'lead', 'fromModelId' => $lead->id])
        ->set('title', 'Preservation lead')
        ->set('amount', 100)
        ->call('save')
        ->assertHasNoErrors();

    $deal = Deal::firstOrFail();
    $address = primaryAddressOf($organization);

    expect($deal->organization_id)->toBe($organization->id)
        ->and($organization->addresses()->count())->toBe(1)
        ->and($address->line1)->toBe('99 Preservation Road')
        ->and($address->city)->toBe('Sydney')
        ->and($address->state)->toBe('NSW')
        ->and($address->code)->toBe('2099')
        ->and($address->country)->toBe('Australia');
});

it('saves no address when only the default country is set', function () {
    createLeadWithAddress();

    $organization = Organization::where('name', 'Preservation Co')->firstOrFail();

    expect($organization->addresses()->count())->toBe(0);
});

it('still takes an address under the column names', function () {
    $organization = app(OrganizationService::class)->createFromRelated(new Request([
        'organization_name' => 'Legacy Co',
        'line1' => '1 Old Street',
        'city' => 'Melbourne',
        'state' => 'VIC',
        'code' => '3000',
        'country' => 'Australia',
    ]));

    $address = primaryAddressOf($organization);

    expect($address->line1)->toBe('1 Old Street')
        ->and($address->city)->toBe('Melbourne')
        ->and($address->state)->toBe('VIC')
        ->and($address->code)->toBe('3000')
        ->and($address->country)->toBe('Australia');
});
