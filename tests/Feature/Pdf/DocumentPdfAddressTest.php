<?php

use Illuminate\Support\Facades\View;
use VentureDrake\LaravelCrm\Models\Address;
use VentureDrake\LaravelCrm\Support\PdfSampleData;
use VentureDrake\LaravelCrm\Support\PdfTemplateRegistry;

/*
 * Issue #160. The invoice, quote, order and purchase-order blades read
 * `$organization_address->postcode`, which is not a column; the Address postcode
 * lives in `code`, so the postcode never printed. The `$address` fallback branch
 * printed an empty line for a missing line1 and dropped state and postcode, and the
 * purchase-order delivery-details block had the same `postcode` bug.
 *
 * #151 fixed the same markup in the delivery blades (DeliveryPdfAddressAndDateTest).
 * Every slug is rendered because each blade has its own copy of the address markup.
 */

/**
 * Unsaved, like PdfSampleData::address(); the blades only read attributes.
 * Named apart from deliveryPdfAddress() because Pest helpers are global.
 */
function documentPdfAddress(array $attributes): Address
{
    $address = new Address;

    foreach ($attributes as $key => $value) {
        $address->{$key} = $value;
    }

    return $address;
}

/**
 * The view data the preview controller passes, with the two address variables
 * supplied by the caller. The purchase order's own delivery address is cleared
 * unless given, so it cannot satisfy an assertion meant for the customer block.
 */
function documentPdfViewData(string $docType, ?Address $address, ?Address $organizationAddress, ?Address $deliveryAddress = null): array
{
    $entity = match ($docType) {
        'invoice' => ['invoice' => PdfSampleData::invoice()],
        'quote' => ['quote' => PdfSampleData::quote()],
        'order' => ['order' => PdfSampleData::order()],
        'purchase-order' => ['purchaseOrder' => PdfSampleData::purchaseOrder()],
    };

    if ($docType === 'purchase-order') {
        $entity['purchaseOrder']->setRelation('address', $deliveryAddress);
    }

    return array_merge([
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
    ], $entity);
}

function renderDocumentPdf(string $docType, string $slug, array $data): string
{
    return View::make(PdfTemplateRegistry::viewFor($docType, $slug), $data)->render();
}

/**
 * True when a `<br />` follows another with only whitespace between, i.e. the
 * address printed an empty line.
 */
function documentPdfHasEmptyLine(string $html): bool
{
    return (bool) preg_match('#<br\s*/?>\s*<br\s*/?>#i', $html);
}

dataset('document address pairs', function () {
    $rows = [];

    foreach (['invoice', 'quote', 'order', 'purchase-order'] as $docType) {
        foreach (['modern', 'classic', 'bold', 'compact', 'professional'] as $slug) {
            $rows[$docType.'-'.$slug] = [$docType, $slug];
        }
    }

    return $rows;
});

test('the organization address prints state and postcode', function (string $docType, string $slug) {
    $html = renderDocumentPdf($docType, $slug, documentPdfViewData(
        $docType,
        null,
        documentPdfAddress([
            'line1' => '1 QA Test Street',
            'city' => 'Sydney',
            'state' => 'NSW',
            'code' => '2000',
            'country' => 'Australia',
        ]),
    ));

    expect($html)->toContain('1 QA Test Street')
        ->and($html)->toContain('Sydney NSW 2000')
        ->and($html)->toContain('Australia');
})->with('document address pairs');

test('the address fallback prints state and postcode', function (string $docType, string $slug) {
    $html = renderDocumentPdf($docType, $slug, documentPdfViewData(
        $docType,
        documentPdfAddress([
            'line1' => '9 Fallback Road',
            'city' => 'Melbourne',
            'state' => 'VIC',
            'code' => '3000',
            'country' => 'Australia',
        ]),
        null,
    ));

    expect($html)->toContain('9 Fallback Road')
        ->and($html)->toContain('Melbourne VIC 3000')
        ->and($html)->toContain('Australia');
})->with('document address pairs');

test('a country-only organization address renders without an empty line', function (string $docType, string $slug) {
    $html = renderDocumentPdf($docType, $slug, documentPdfViewData(
        $docType,
        null,
        documentPdfAddress(['country' => 'New Zealand']),
    ));

    expect($html)->toContain('New Zealand')
        ->and(documentPdfHasEmptyLine($html))->toBeFalse();
})->with('document address pairs');

test('a country-only fallback address renders without an empty line', function (string $docType, string $slug) {
    $html = renderDocumentPdf($docType, $slug, documentPdfViewData(
        $docType,
        documentPdfAddress(['country' => 'New Zealand']),
        null,
    ));

    expect($html)->toContain('New Zealand')
        ->and(documentPdfHasEmptyLine($html))->toBeFalse();
})->with('document address pairs');

test('address parts are HTML-escaped', function (string $docType, string $slug) {
    $html = renderDocumentPdf($docType, $slug, documentPdfViewData(
        $docType,
        null,
        documentPdfAddress([
            'city' => 'Sydney',
            'state' => '<b>X</b>',
            'code' => '2000',
            'country' => 'Australia',
        ]),
    ));

    expect($html)->toContain('&lt;b&gt;X&lt;/b&gt;')
        ->and($html)->not->toContain('<b>X</b>');
})->with('document address pairs');

dataset('purchase order template slugs', ['modern', 'classic', 'bold', 'compact', 'professional']);

test('the purchase order delivery address prints state and postcode', function (string $slug) {
    $html = renderDocumentPdf('purchase-order', $slug, documentPdfViewData(
        'purchase-order',
        null,
        null,
        documentPdfAddress([
            'line1' => '5 Warehouse Way',
            'city' => 'Sydney',
            'state' => 'NSW',
            'code' => '2000',
            'country' => 'Australia',
        ]),
    ));

    expect($html)->toContain('5 Warehouse Way')
        ->and($html)->toContain('Sydney NSW 2000')
        ->and($html)->toContain('Australia');
})->with('purchase order template slugs');

test('a country-only purchase order delivery address renders without an empty line', function (string $slug) {
    $html = renderDocumentPdf('purchase-order', $slug, documentPdfViewData(
        'purchase-order',
        null,
        null,
        documentPdfAddress(['country' => 'New Zealand']),
    ));

    expect($html)->toContain('New Zealand')
        ->and(documentPdfHasEmptyLine($html))->toBeFalse();
})->with('purchase order template slugs');
