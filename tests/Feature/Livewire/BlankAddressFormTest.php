<?php

/*
 * Issue #115: orders and deliveries saved with their address left blank get
 * none, so their edit forms must start an empty slot with the type and default
 * country the create forms give it - otherwise one filled in later is saved
 * with no type.
 */

use Illuminate\Support\Str;
use Livewire\Livewire;
use VentureDrake\LaravelCrm\Livewire\Deliveries\DeliveryCreate;
use VentureDrake\LaravelCrm\Livewire\Deliveries\DeliveryEdit;
use VentureDrake\LaravelCrm\Livewire\Orders\OrderEdit;
use VentureDrake\LaravelCrm\Models\AddressType;
use VentureDrake\LaravelCrm\Models\Delivery;
use VentureDrake\LaravelCrm\Models\Invoice;
use VentureDrake\LaravelCrm\Models\Order;
use VentureDrake\LaravelCrm\Models\Pipeline;
use VentureDrake\LaravelCrm\Models\Setting;

beforeEach(function () {
    $this->actingAsUser();

    Setting::updateOrCreate(['name' => 'currency'], ['value' => 'USD']);
    Setting::updateOrCreate(['name' => 'team'], ['value' => 'related']);
    Setting::updateOrCreate(['name' => 'country'], ['value' => 'Australia']);
    app('laravel-crm.settings')->forgetCache();

    foreach ([Order::class, Invoice::class, Delivery::class] as $model) {
        Pipeline::create([
            'external_id' => Str::uuid()->toString(), 'name' => class_basename($model), 'model' => $model,
        ])->pipelineStages()->create(['external_id' => Str::uuid()->toString(), 'name' => 'Draft', 'order' => 0]);
    }

    $this->billingTypeId = AddressType::firstOrCreate(['name' => 'Billing'])->id;
    $this->shippingTypeId = AddressType::firstOrCreate(['name' => 'Shipping'])->id;

    $this->order = Order::create(['currency' => 'USD']);
});

test('the order edit form gives an empty address slot its type and country', function () {
    Livewire::test(OrderEdit::class, ['order' => $this->order])
        ->assertSet('addresses.billing.address_type_id', $this->billingTypeId)
        ->assertSet('addresses.billing.country', 'Australia')
        ->assertSet('addresses.shipping.address_type_id', $this->shippingTypeId)
        ->assertSet('addresses.shipping.country', 'Australia');
});

test('the order edit form leaves a saved address as it is', function () {
    $this->order->addresses()->create([
        'external_id' => Str::uuid()->toString(), 'address_type_id' => $this->shippingTypeId,
        'line1' => '1 Dock Road', 'country' => 'New Zealand',
    ]);

    Livewire::test(OrderEdit::class, ['order' => $this->order->fresh()])
        ->assertSet('addresses.shipping.country', 'New Zealand')
        ->assertSet('addresses.billing.country', 'Australia');
});

test('a delivery created with a blank address has none, and can be given one on edit', function () {
    Livewire::test(DeliveryCreate::class, ['fromModelType' => 'order', 'fromModelId' => $this->order->id])
        ->set('products', [])
        ->call('save')
        ->assertHasNoErrors();

    $delivery = Delivery::sole();

    expect($delivery->addresses()->count())->toBe(0);

    Livewire::test(DeliveryEdit::class, ['delivery' => $delivery])
        ->assertSet('addresses.shipping.address_type_id', $this->shippingTypeId)
        ->assertSet('addresses.shipping.country', 'Australia')
        ->set('addresses.shipping.line1', '1 Dock Road')
        ->call('save')
        ->assertHasNoErrors();

    expect($delivery->addresses()->sole())
        ->line1->toBe('1 Dock Road')
        ->country->toBe('Australia')
        ->address_type_id->toBe($this->shippingTypeId);
});

/*
 * Issue #150: a delivery created from an order starts from the order's
 * shipping address, saved as the delivery's own copy.
 */

function giveOrderShippingAddress(Order $order, int $shippingTypeId): void
{
    $order->addresses()->create([
        'external_id' => Str::uuid()->toString(), 'address_type_id' => $shippingTypeId,
        'contact' => 'Jane Receiver', 'phone' => '0400 000 000',
        'line1' => '12 Test Street', 'city' => 'Sydney', 'state' => 'NSW', 'code' => '2000',
        'country' => 'United States',
    ]);
}

function assertShippingPrefilled($component, int $shippingTypeId)
{
    return $component
        ->assertSet('addresses.shipping.id', null)
        ->assertSet('addresses.shipping.address_type_id', $shippingTypeId)
        ->assertSet('addresses.shipping.contact', 'Jane Receiver')
        ->assertSet('addresses.shipping.phone', '0400 000 000')
        ->assertSet('addresses.shipping.line1', '12 Test Street')
        ->assertSet('addresses.shipping.city', 'Sydney')
        ->assertSet('addresses.shipping.state', 'NSW')
        ->assertSet('addresses.shipping.code', '2000')
        ->assertSet('addresses.shipping.country', 'United States');
}

test('a delivery from an order is prefilled with the order shipping address', function () {
    giveOrderShippingAddress($this->order, $this->shippingTypeId);

    assertShippingPrefilled(
        Livewire::test(DeliveryCreate::class, ['fromModelType' => 'order', 'fromModelId' => $this->order->id]),
        $this->shippingTypeId
    );
});

test('editing the prefilled address saves it on the delivery and leaves the order alone', function () {
    giveOrderShippingAddress($this->order, $this->shippingTypeId);

    Livewire::test(DeliveryCreate::class, ['fromModelType' => 'order', 'fromModelId' => $this->order->id])
        ->set('addresses.shipping.line1', '99 Changed Road')
        ->set('products', [])
        ->call('save')
        ->assertHasNoErrors();

    expect(Delivery::sole()->addresses()->sole())
        ->line1->toBe('99 Changed Road')
        ->city->toBe('Sydney')
        ->address_type_id->toBe($this->shippingTypeId);

    expect($this->order->addresses()->count())->toBe(1);
    expect($this->order->addresses()->sole()->line1)->toBe('12 Test Street');
});

test('every partial delivery from an order gets the same prefill', function () {
    giveOrderShippingAddress($this->order, $this->shippingTypeId);

    Livewire::test(DeliveryCreate::class, ['fromModelType' => 'order', 'fromModelId' => $this->order->id])
        ->set('products', [])
        ->call('save')
        ->assertHasNoErrors();

    assertShippingPrefilled(
        Livewire::test(DeliveryCreate::class, ['fromModelType' => 'order', 'fromModelId' => $this->order->id]),
        $this->shippingTypeId
    );
});

test('an order with no shipping address leaves the delivery address blank', function () {
    $this->order->addresses()->create([
        'external_id' => Str::uuid()->toString(), 'address_type_id' => $this->billingTypeId,
        'line1' => '1 Billing Lane', 'city' => 'Melbourne', 'country' => 'New Zealand',
    ]);

    Livewire::test(DeliveryCreate::class, ['fromModelType' => 'order', 'fromModelId' => $this->order->id])
        ->assertSet('addresses.shipping.line1', null)
        ->assertSet('addresses.shipping.city', null)
        ->assertSet('addresses.shipping.country', 'Australia')
        ->assertSet('addresses.shipping.address_type_id', $this->shippingTypeId);
});

test('a country-only shipping address on the order is ignored', function () {
    $this->order->addresses()->create([
        'external_id' => Str::uuid()->toString(), 'address_type_id' => $this->shippingTypeId,
        'country' => 'New Zealand',
    ]);

    Livewire::test(DeliveryCreate::class, ['fromModelType' => 'order', 'fromModelId' => $this->order->id])
        ->assertSet('addresses.shipping.line1', null)
        ->assertSet('addresses.shipping.country', 'Australia');
});
