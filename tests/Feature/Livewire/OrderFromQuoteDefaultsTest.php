<?php

/*
 * Creating an order from a quote prefills the quote's reference and the
 * organization's billing and shipping addresses (#157). The addresses are
 * copied into the form only: the order gets its own address rows, and the
 * quote and the organization are never changed.
 */

use Illuminate\Support\Str;
use Livewire\Livewire;
use VentureDrake\LaravelCrm\Livewire\Orders\OrderCreate;
use VentureDrake\LaravelCrm\Models\Address;
use VentureDrake\LaravelCrm\Models\AddressType;
use VentureDrake\LaravelCrm\Models\Order;
use VentureDrake\LaravelCrm\Models\Organization;
use VentureDrake\LaravelCrm\Models\Person;
use VentureDrake\LaravelCrm\Models\Pipeline;
use VentureDrake\LaravelCrm\Models\Quote;
use VentureDrake\LaravelCrm\Models\Setting;

beforeEach(function () {
    $this->user = $this->actingAsUserWithPermissions([
        'view crm orders', 'create crm orders', 'edit crm orders',
    ]);

    Setting::updateOrCreate(['name' => 'currency'], ['value' => 'USD']);
    Setting::updateOrCreate(['name' => 'team'], ['value' => 'related']);

    $pipeline = Pipeline::create([
        'external_id' => Str::uuid()->toString(),
        'name' => 'Order Pipeline',
        'model' => Order::class,
    ]);
    $pipeline->pipelineStages()->create([
        'external_id' => Str::uuid()->toString(),
        'name' => 'Draft',
        'order' => 0,
    ]);

    $this->billingType = AddressType::firstOrCreate(['name' => 'Billing']);
    $this->shippingType = AddressType::firstOrCreate(['name' => 'Shipping']);

    $this->defaultCountry = app('laravel-crm.settings')->get('country', 'United States');
});

function quoteOrgAddress(Organization $organization, AddressType $type, array $attributes = []): Address
{
    return $organization->addresses()->create(array_merge([
        'external_id' => Str::uuid()->toString(),
        'address_type_id' => $type->id,
        'contact' => 'Jo Receiver',
        'phone' => '0400 000 000',
        'line1' => '1 QA Test Street',
        'line2' => 'Unit 4',
        'line3' => null,
        'city' => 'Sydney',
        'state' => 'NSW',
        'code' => '2000',
        'country' => 'Australia',
        'primary' => 1,
    ], $attributes));
}

/**
 * A quote for an organization with a primary shipping address and a billing
 * address.
 */
function quoteWithOrganizationAddresses(): Quote
{
    $organization = Organization::create(['name' => 'Urban Nurseries']);

    test()->shippingAddress = quoteOrgAddress($organization, test()->shippingType);
    test()->billingAddress = quoteOrgAddress($organization, test()->billingType, [
        'contact' => 'Accounts',
        'line1' => '99 Ledger Lane',
        'line2' => null,
        'city' => 'Melbourne',
        'state' => 'VIC',
        'code' => '3000',
    ]);

    return Quote::create([
        'organization_id' => $organization->id,
        'title' => 'Spring planting',
        'reference' => 'QA-20261129-PACKAGE',
        'description' => 'Quoted for 40 hedges',
        'amount' => 1500,
        'currency' => 'AUD',
    ]);
}

function mountOrderFromQuote(Quote $quote)
{
    return Livewire::test(OrderCreate::class, ['fromModelType' => 'quote', 'fromModelId' => $quote->id]);
}

function orderAddressOfType(Order $order, AddressType $type): ?Address
{
    return $order->addresses()->where('address_type_id', $type->id)->first();
}

function expectSlotMatches(array $slot, Address $address): void
{
    foreach (['contact', 'phone', 'line1', 'line2', 'line3', 'city', 'state', 'code', 'country'] as $field) {
        expect($slot[$field])->toBe($address->{$field}, "slot field {$field}");
    }

    expect($slot['id'])->toBeNull()
        ->and($slot['address_type_id'])->toBe($address->address_type_id);
}

test('the quote reference and organization addresses are prefilled', function () {
    $quote = quoteWithOrganizationAddresses();

    $component = mountOrderFromQuote($quote)
        ->assertSet('reference', 'QA-20261129-PACKAGE')
        ->assertSet('currency', 'AUD')
        ->assertSet('description', 'Quoted for 40 hedges')
        ->assertSet('organization_id', $quote->organization_id)
        ->assertSet('amount', $quote->amount / 100);

    $addresses = $component->get('addresses');

    expectSlotMatches($addresses['shipping'], $this->shippingAddress);
    expectSlotMatches($addresses['billing'], $this->billingAddress);

    expect($addresses['shipping']['line1'])->toBe('1 QA Test Street')
        ->and($addresses['shipping']['city'])->toBe('Sydney')
        ->and($addresses['shipping']['state'])->toBe('NSW')
        ->and($addresses['shipping']['code'])->toBe('2000')
        ->and($addresses['shipping']['country'])->toBe('Australia');
});

test('the primary address of a type is preferred', function () {
    $organization = Organization::create(['name' => 'Urban Nurseries']);

    // The older, non-primary row would win a plain first().
    quoteOrgAddress($organization, $this->shippingType, ['line1' => '7 Old Depot Rd', 'primary' => 0]);
    $primary = quoteOrgAddress($organization, $this->shippingType, ['line1' => '1 QA Test Street', 'primary' => 1]);

    $quote = Quote::create(['organization_id' => $organization->id, 'title' => 'Hedges', 'currency' => 'USD']);

    $slot = mountOrderFromQuote($quote)->get('addresses')['shipping'];

    expect($slot['line1'])->toBe('1 QA Test Street');
    expectSlotMatches($slot, $primary);
});

test('overridden values are saved on the order and the quote and organization are untouched', function () {
    $quote = quoteWithOrganizationAddresses();
    $shippingBefore = $this->shippingAddress->fresh();

    mountOrderFromQuote($quote)
        ->set('reference', 'PO-OVERRIDE-1')
        ->set('addresses.shipping.city', 'Parramatta')
        ->call('save')
        ->assertHasNoErrors();

    $order = Order::latest('id')->first();
    $shipping = orderAddressOfType($order, $this->shippingType);

    expect($order->reference)->toBe('PO-OVERRIDE-1')
        ->and($shipping->city)->toBe('Parramatta')
        ->and($shipping->line1)->toBe('1 QA Test Street')
        ->and($shipping->id)->not->toBe($this->shippingAddress->id)
        ->and($shipping->addressable_type)->toBe(Order::class)
        ->and(orderAddressOfType($order, $this->billingType)->id)->not->toBe($this->billingAddress->id);

    // The label is rebuilt from the order's own lines, so it shows the override.
    expect($shipping->address)->toContain('Parramatta');

    $shippingAfter = $this->shippingAddress->fresh();

    expect($quote->fresh()->reference)->toBe('QA-20261129-PACKAGE')
        ->and($shippingAfter->city)->toBe('Sydney')
        ->and($shippingAfter->addressable_type)->toBe(Organization::class)
        ->and($shippingAfter->addressable_id)->toBe($quote->organization_id)
        ->and($shippingAfter->updated_at->equalTo($shippingBefore->updated_at))->toBeTrue();
});

test('an untouched order keeps the quote reference and copies both addresses', function () {
    $quote = quoteWithOrganizationAddresses();

    mountOrderFromQuote($quote)->call('save')->assertHasNoErrors();

    $order = Order::latest('id')->first();
    $billing = orderAddressOfType($order, $this->billingType);
    $shipping = orderAddressOfType($order, $this->shippingType);

    expect($order->reference)->toBe('QA-20261129-PACKAGE')
        ->and($order->addresses()->count())->toBe(2)
        ->and($shipping->line1)->toBe('1 QA Test Street')
        ->and($shipping->city)->toBe('Sydney')
        ->and($shipping->state)->toBe('NSW')
        ->and($shipping->code)->toBe('2000')
        ->and($shipping->country)->toBe('Australia')
        ->and($shipping->contact)->toBe('Jo Receiver')
        ->and($billing->line1)->toBe('99 Ledger Lane')
        ->and($billing->city)->toBe('Melbourne');

    // Organization addresses are still only the two it started with.
    expect($quote->organization->addresses()->count())->toBe(2);
});

test('a quote with only a person leaves the addresses blank', function () {
    $person = Person::create(['first_name' => 'Jo', 'last_name' => 'Buyer']);
    $quote = Quote::create([
        'person_id' => $person->id,
        'title' => 'Hedges',
        'reference' => 'QA-PERSON-ONLY',
        'currency' => 'USD',
    ]);

    $component = mountOrderFromQuote($quote)->assertSet('reference', 'QA-PERSON-ONLY');

    foreach (['billing', 'shipping'] as $slot) {
        $address = $component->get('addresses')[$slot];

        expect($address['line1'])->toBeNull()
            ->and($address['city'])->toBeNull()
            ->and($address['country'])->toBe($this->defaultCountry);
    }

    $component->call('save')->assertHasNoErrors();

    expect(Order::latest('id')->first()->addresses()->count())->toBe(0);
});

test('a quote whose organization has no addresses leaves the addresses blank', function () {
    $organization = Organization::create(['name' => 'Urban Nurseries']);
    $quote = Quote::create(['organization_id' => $organization->id, 'title' => 'Hedges', 'currency' => 'USD']);

    $component = mountOrderFromQuote($quote);

    foreach (['billing', 'shipping'] as $slot) {
        $address = $component->get('addresses')[$slot];

        expect($address['line1'])->toBeNull()
            ->and($address['country'])->toBe($this->defaultCountry);
    }

    $component->call('save')->assertHasNoErrors();

    expect(Order::latest('id')->first()->addresses()->count())->toBe(0);
});

test('with only shipping listed a prefilled billing address is not saved', function () {
    config(['laravel-crm.orders.form.addresses' => ['shipping']]);

    $quote = quoteWithOrganizationAddresses();

    mountOrderFromQuote($quote)->call('save')->assertHasNoErrors();

    $order = Order::latest('id')->first();

    expect($order->addresses()->count())->toBe(1)
        ->and(orderAddressOfType($order, $this->shippingType)->line1)->toBe('1 QA Test Street')
        ->and(orderAddressOfType($order, $this->billingType))->toBeNull();
});
