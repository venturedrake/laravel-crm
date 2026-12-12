<?php

/*
 * Editing a person who has no address created an address that held only a
 * country (#168).
 *
 * PersonEdit adds an empty address row when the person has none, and
 * addAddress() fills its country from settings. PersonService saved every
 * submitted row without an id, so changing only the description left the
 * person with a country-only address. PersonCreate, OrganizationEdit and
 * OrganizationCreate add the same row. The services now skip an address with
 * nothing typed in it (AddressContent::isBlank(), as orders do since #115), so
 * a saved address cleared of everything typed is deleted.
 */

use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Livewire\Livewire;
use VentureDrake\LaravelCrm\Livewire\Organizations\OrganizationEdit;
use VentureDrake\LaravelCrm\Livewire\People\PersonCreate;
use VentureDrake\LaravelCrm\Livewire\People\PersonEdit;
use VentureDrake\LaravelCrm\Models\Address;
use VentureDrake\LaravelCrm\Models\Organization;
use VentureDrake\LaravelCrm\Models\Person;
use VentureDrake\LaravelCrm\Models\Setting;

class BlankAddressPersonEdit extends PersonEdit
{
    public function render()
    {
        return '<div></div>';
    }
}

class BlankAddressPersonCreate extends PersonCreate
{
    public function render()
    {
        return '<div></div>';
    }
}

class BlankAddressOrganizationEdit extends OrganizationEdit
{
    public function render()
    {
        return '<div></div>';
    }
}

function blankAddressPersonWithAddress(): array
{
    $person = Person::create(['first_name' => 'Alex', 'last_name' => 'Stone']);

    $address = $person->addresses()->create([
        'external_id' => Str::uuid()->toString(),
        'line1' => '1 Main Street',
        'city' => 'Springfield',
        'state' => 'IL',
        'code' => '62701',
        'country' => 'United States',
        'primary' => 1,
    ]);

    return [$person, $address];
}

beforeEach(function () {
    $this->actingAsUser(['crm_access' => 1]);
    Gate::before(fn () => true);

    Setting::updateOrCreate(['name' => 'country'], ['value' => 'United States']);
    app('laravel-crm.settings')->forgetCache();
});

it('saves no address when only the description of an address-free person changes', function () {
    $person = Person::create(['first_name' => 'Alex', 'last_name' => 'Stone']);

    Livewire::test(BlankAddressPersonEdit::class, ['person' => $person])
        ->assertSet('addresses.0.id', null)
        ->assertSet('addresses.0.country', 'United States')
        ->assertSet('addresses.0.line1', null)
        ->set('description', 'Met at the trade show')
        ->call('save')
        ->assertHasNoErrors();

    $person->refresh();

    expect($person->description)->toBe('Met at the trade show')
        ->and($person->addresses()->count())->toBe(0);

    // Reloading the edit page shows the blank row again, not a saved address.
    $component = Livewire::test(BlankAddressPersonEdit::class, ['person' => $person->fresh()])
        ->assertSet('addresses.0.id', null)
        ->assertSet('addresses.0.line1', null);

    expect($component->get('addresses'))->toHaveCount(1);
});

it('saves an address typed into the empty row', function () {
    $person = Person::create(['first_name' => 'Alex', 'last_name' => 'Stone']);

    Livewire::test(BlankAddressPersonEdit::class, ['person' => $person])
        ->set('addresses.0.line1', '22 Elm Road')
        ->set('addresses.0.city', 'Portland')
        ->call('save')
        ->assertHasNoErrors();

    $address = $person->addresses()->sole();

    expect($address->line1)->toBe('22 Elm Road')
        ->and($address->city)->toBe('Portland')
        ->and($address->country)->toBe('United States');
});

it('updates an existing address', function () {
    [$person, $address] = blankAddressPersonWithAddress();

    Livewire::test(BlankAddressPersonEdit::class, ['person' => $person])
        ->assertSet('addresses.0.id', $address->id)
        ->set('addresses.0.city', 'Chicago')
        ->call('save')
        ->assertHasNoErrors();

    expect($person->addresses()->count())->toBe(1)
        ->and(Address::find($address->id)->city)->toBe('Chicago')
        ->and(Address::find($address->id)->line1)->toBe('1 Main Street');
});

it('removes an existing address when everything typed in it is cleared', function () {
    [$person] = blankAddressPersonWithAddress();

    Livewire::test(BlankAddressPersonEdit::class, ['person' => $person])
        ->set('addresses.0.line1', '')
        ->set('addresses.0.city', '')
        ->set('addresses.0.state', '')
        ->set('addresses.0.code', '')
        ->call('save')
        ->assertHasNoErrors();

    expect($person->addresses()->count())->toBe(0);
});

it('saves no address when a person is created with the empty row', function () {
    Livewire::test(BlankAddressPersonCreate::class)
        ->assertSet('addresses.0.country', 'United States')
        ->set('first_name', 'Jordan')
        ->set('last_name', 'Reed')
        ->call('save')
        ->assertHasNoErrors();

    $person = Person::all()->firstWhere('first_name', 'Jordan');

    expect($person)->not->toBeNull()
        ->and($person->addresses()->count())->toBe(0);
});

it('saves no address when only the description of an address-free organization changes', function () {
    $organization = Organization::create(['name' => 'Stone & Co']);

    Livewire::test(BlankAddressOrganizationEdit::class, ['organization' => $organization])
        ->assertSet('addresses.0.id', null)
        ->assertSet('addresses.0.country', 'United States')
        ->set('description', 'Wholesale buyer')
        ->call('save')
        ->assertHasNoErrors();

    $organization->refresh();

    expect($organization->description)->toBe('Wholesale buyer')
        ->and($organization->addresses()->count())->toBe(0);
});
