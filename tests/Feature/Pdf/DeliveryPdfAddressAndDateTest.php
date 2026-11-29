<?php

use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\View;
use VentureDrake\LaravelCrm\Models\Address;
use VentureDrake\LaravelCrm\Models\Delivery;
use VentureDrake\LaravelCrm\Models\Order;
use VentureDrake\LaravelCrm\Support\PdfTemplateRegistry;

/*
 * Issue #151. The delivery blades printed `delivery_expected` raw (a datetime cast,
 * so "2026-08-02 09:13:24"), the direct-address branch dropped state and postcode,
 * and the organization fallback read `->postcode`, which is not a column; the
 * Address postcode lives in `code`.
 *
 * Every slug is rendered because each of the five delivery blades has its own copy
 * of the address markup.
 */

beforeEach(function () {
    if (! Schema::hasTable('crm_delivery_products')) {
        $this->markTestSkipped('crm_delivery_products table not present in this test schema');
    }
});

/**
 * Unsaved, like PdfSampleData::address(); the blades only read attributes.
 */
function deliveryPdfAddress(array $attributes): Address
{
    $address = new Address;

    foreach ($attributes as $key => $value) {
        $address->{$key} = $value;
    }

    return $address;
}

/**
 * The delivery blade view data, with the two address variables supplied by the caller.
 * It has its own name because deliveryViewData() is already declared globally by
 * DeliveryPdfLineItemTest.
 */
function deliveryAddressViewData(Delivery $delivery, Order $order, ?Address $address, ?Address $organizationAddress): array
{
    return [
        'delivery' => $delivery,
        'order' => $order,
        'dateFormat' => 'M j, Y',
        'taxName' => 'Tax',
        'contactDetails' => null,
        'paymentInstructions' => null,
        'fromName' => 'Sample Organization',
        'logo' => null,
        'email' => null,
        'phone' => null,
        'address' => $address,
        'organization_address' => $organizationAddress,
    ];
}

function renderDeliveryPdf(string $slug, array $data): string
{
    return View::make(PdfTemplateRegistry::viewFor('delivery', $slug), $data)->render();
}

dataset('delivery address template slugs', ['modern', 'classic', 'bold', 'compact', 'professional']);

test('the direct shipping address prints state and postcode, and the expected date is formatted', function (string $slug) {
    $order = Order::create([]);
    $delivery = Delivery::create([
        'order_id' => $order->id,
        'delivery_expected' => '2026-08-02 09:13:24',
    ]);

    $html = renderDeliveryPdf($slug, deliveryAddressViewData(
        $delivery->fresh(),
        $order,
        deliveryPdfAddress([
            'line1' => '1 Shipping Lane',
            'city' => 'Sydney',
            'state' => 'NSW',
            'code' => '2000',
            'country' => 'Australia',
        ]),
        null,
    ));

    expect($html)->toContain('1 Shipping Lane')
        ->and($html)->toContain('Sydney NSW 2000')
        ->and($html)->toContain('Australia')
        ->and($html)->toContain('Aug 2, 2026')
        ->and($html)->not->toContain('09:13:24');
})->with('delivery address template slugs');

test('the organization address fallback prints state and postcode', function (string $slug) {
    $order = Order::create([]);
    $delivery = Delivery::create(['order_id' => $order->id]);

    $html = renderDeliveryPdf($slug, deliveryAddressViewData(
        $delivery->fresh(),
        $order,
        null,
        deliveryPdfAddress([
            'line1' => '9 Head Office Road',
            'city' => 'Melbourne',
            'state' => 'VIC',
            'code' => '3000',
            'country' => 'Australia',
        ]),
    ));

    expect($html)->toContain('9 Head Office Road')
        ->and($html)->toContain('Melbourne VIC 3000')
        ->and($html)->toContain('Australia');
})->with('delivery address template slugs');

test('a delivery with no expected date and a country-only address renders', function (string $slug) {
    $order = Order::create([]);
    $delivery = Delivery::create(['order_id' => $order->id]);

    $html = renderDeliveryPdf($slug, deliveryAddressViewData(
        $delivery->fresh(),
        $order,
        deliveryPdfAddress(['country' => 'New Zealand']),
        null,
    ));

    expect($html)->toContain('New Zealand');
})->with('delivery address template slugs');

test('address parts are HTML-escaped', function (string $slug) {
    $order = Order::create([]);
    $delivery = Delivery::create(['order_id' => $order->id]);

    $html = renderDeliveryPdf($slug, deliveryAddressViewData(
        $delivery->fresh(),
        $order,
        deliveryPdfAddress([
            'city' => 'Sydney',
            'state' => '<b>X</b>',
            'code' => '2000',
            'country' => 'Australia',
        ]),
        null,
    ));

    expect($html)->toContain('&lt;b&gt;X&lt;/b&gt;')
        ->and($html)->not->toContain('<b>X</b>');
})->with('delivery address template slugs');
