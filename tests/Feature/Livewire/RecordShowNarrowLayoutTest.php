<?php

/*
 * Issue #180. On a 390px screen the order page was 845px wide, the quote page
 * 608px and the lead, deal, invoice, delivery and purchase order pages 533px, so
 * the whole page scrolled sideways; at 320px so did the dashboard and the
 * feature page. Same cause as #165 and #169: below `lg` the page grid and its
 * columns had no column template, so each got one implicit `auto` track, whose
 * minimum is the min-content width of its items: Mary's activity tab strip, or a
 * Chart.js canvas. The line-item tables and the header's buttons, which could
 * neither scroll nor wrap, came next.
 *
 * The browser spec (tests/browser/record-show-narrow.spec.js) measures the
 * layout. This pins the classes that fix it, and checks that the built CSS has
 * them: hosts only load public/vendor/laravel-crm, so a stale build would
 * quietly undo the fix.
 */

use Illuminate\Support\Str;
use Livewire\Livewire;
use VentureDrake\LaravelCrm\Livewire\Dashboard;
use VentureDrake\LaravelCrm\Livewire\Features\FeatureShow;
use VentureDrake\LaravelCrm\Models\Deal;
use VentureDrake\LaravelCrm\Models\Delivery;
use VentureDrake\LaravelCrm\Models\Feature;
use VentureDrake\LaravelCrm\Models\Invoice;
use VentureDrake\LaravelCrm\Models\Lead;
use VentureDrake\LaravelCrm\Models\Order;
use VentureDrake\LaravelCrm\Models\Organization;
use VentureDrake\LaravelCrm\Models\Person;
use VentureDrake\LaravelCrm\Models\Product;
use VentureDrake\LaravelCrm\Models\PurchaseOrder;
use VentureDrake\LaravelCrm\Models\Quote;
use VentureDrake\LaravelCrm\Models\Task;

/** An XPath test for elements that have a class. */
function recordNarrowHas(string $class): string
{
    return 'contains(concat(" ", normalize-space(@class), " "), " '.$class.' ")';
}

/** The class lists of the elements an XPath query finds in rendered HTML. */
function recordNarrowClasses(string $html, string $query): array
{
    $document = new DOMDocument;
    libxml_use_internal_errors(true);
    $document->loadHTML('<?xml encoding="utf-8"?>'.$html);
    libxml_clear_errors();

    $classes = [];
    foreach ((new DOMXPath($document))->query($query) as $element) {
        $classes[] = preg_split('/\s+/', trim($element->getAttribute('class')));
    }

    return $classes;
}

/** Renders the show page of a record with a contact, an address and a line. */
function recordNarrowHtml(string $type): string
{
    $class = 'VentureDrake\\LaravelCrm\\Models\\'.$type;
    $contacts = [
        'person_id' => Person::create(['first_name' => 'Maximilian', 'last_name' => 'Wolverhampton-Cholmondeley'])->id,
        'organization_id' => Organization::create(['name' => 'Narrow Screen Holdings'])->id,
    ];
    $address = ['line1' => 'Receiving Dock 17', 'city' => 'Eastern Creek', 'state' => 'NSW', 'code' => '2766', 'country' => 'Australia', 'address_type_id' => 6];
    $product = Product::create(['name' => 'Pressure regulator']);
    $line = ['product_id' => $product->id, 'quantity' => 1, 'price' => 10, 'amount' => 10];

    if ($class === Delivery::class) {
        $order = Order::create($contacts);
        $record = Delivery::create(['order_id' => $order->id]);
        $record->deliveryProducts()->create(['order_product_id' => $order->orderProducts()->create($line)->id, 'quantity' => 1]);
    } else {
        $titled = in_array($class, [Quote::class, Lead::class, Deal::class]);
        $record = $class::create($contacts + ($titled ? ['title' => 'Narrow screen'] : []));
    }

    match ($class) {
        Order::class => $record->orderProducts()->create($line),
        Quote::class => $record->quoteProducts()->create($line),
        Deal::class => $record->dealProducts()->create($line),
        Invoice::class => $record->invoiceLines()->create($line),
        PurchaseOrder::class => $record->purchaseOrderLines()->create($line),
        default => null,
    };
    match ($class) {
        Order::class, Delivery::class => $record->addresses()->create($address),
        PurchaseOrder::class => $record->address()->create($address),
        default => null,
    };

    $component = 'VentureDrake\\LaravelCrm\\Livewire\\'.Str::plural($type).'\\'.$type.'Show';

    return Livewire::test($component, [lcfirst($type) => $record->fresh()])->html();
}

define('RECORD_NARROW_GRID', '//div['.recordNarrowHas('crm-content').']/div['.recordNarrowHas('lg:grid-cols-2').']');

beforeEach(function () {
    $this->actingAsUser(['crm_access' => 1]);
});

dataset('record show pages', ['Order', 'Quote', 'Lead', 'Deal', 'Invoice', 'Delivery', 'PurchaseOrder']);

it('gives the page grid and both columns a shrinkable single column below lg', function (string $type) {
    $html = recordNarrowHtml($type);

    $grid = recordNarrowClasses($html, RECORD_NARROW_GRID);
    expect($grid)->toHaveCount(1)
        ->and($grid[0])->toContain('grid', 'grid-cols-1', 'lg:grid-cols-2');

    $columns = recordNarrowClasses($html, RECORD_NARROW_GRID.'/div');
    expect($columns)->toHaveCount(2);
    foreach ($columns as $column) {
        expect($column)->toContain('grid', 'grid-cols-1', 'min-w-0');
    }
})->with('record show pages');

it('lets every detail, contact and organization value wrap', function (string $type) {
    // A row is a label or an icon, then its value.
    $rows = RECORD_NARROW_GRID.'/div[1]//div['.recordNarrowHas('flex-row').' and '.recordNarrowHas('gap-5').']';
    $html = recordNarrowHtml($type);
    $values = recordNarrowClasses($html, $rows.'/span[last()]');

    expect(count($values))->toBeGreaterThanOrEqual(7)
        ->and($values)->toHaveCount(count(recordNarrowClasses($html, $rows)));
    foreach ($values as $value) {
        expect($value)->toContain('min-w-0', 'wrap-anywhere');
    }
})->with('record show pages');

it('scrolls the line items inside their card', function (string $type) {
    $tables = recordNarrowClasses(recordNarrowHtml($type), RECORD_NARROW_GRID.'/div[1]//table/parent::*');

    expect($tables)->toHaveCount(1)
        ->and($tables[0])->toContain('overflow-x-auto');
})->with(['Order', 'Quote', 'Deal', 'Invoice', 'Delivery', 'PurchaseOrder']);

it('lets a long title and a long row of buttons wrap in the header', function (string $type) {
    $html = recordNarrowHtml($type);
    $header = '//div['.recordNarrowHas('crm-content').']/div[1]';

    expect(recordNarrowClasses($html, $header)[0])->toContain('wrap-anywhere')
        // The title and the actions; the actions come last.
        ->and(recordNarrowClasses($html, $header.'/div[1]/div[last()]')[0])->toContain('flex', 'flex-wrap');
})->with('record show pages');

it('keeps the feature page inside a narrow screen', function () {
    $feature = Feature::create(['title' => 'Narrow screen', 'description' => 'A feature']);
    $html = Livewire::test(FeatureShow::class, ['feature' => $feature])->html();

    $grids = recordNarrowClasses($html, RECORD_NARROW_GRID);
    expect($grids)->toHaveCount(2);
    foreach ($grids as $grid) {
        expect($grid)->toContain('grid', 'grid-cols-1');
    }

    $values = recordNarrowClasses($html, RECORD_NARROW_GRID.'//div['.recordNarrowHas('flex-row').'][strong]/span');
    expect($values)->toHaveCount(7);
    foreach ($values as $value) {
        expect($value)->toContain('min-w-0', 'wrap-anywhere');
    }

    expect(recordNarrowClasses($html, '//div['.recordNarrowHas('crm-content').']/div[1]')[0])->toContain('wrap-anywhere');
});

it('keeps the dashboard inside a narrow screen', function () {
    Task::create(['name' => 'Confirm-the-installation-schedule', 'due_at' => now()->addWeek()]);
    $html = Livewire::test(Dashboard::class)->assertSee('Confirm-the-installation-schedule')->html();

    $grids = recordNarrowClasses($html, '//div['.recordNarrowHas('crm-content').']/div['.recordNarrowHas('grid').']');
    expect($grids)->toHaveCount(5);
    foreach ($grids as $grid) {
        expect($grid)->toContain('grid-cols-1');
    }

    // The task's name wraps beside its icon and date, which keep their size.
    $name = '//div[normalize-space(text())="Confirm-the-installation-schedule"]';
    expect(recordNarrowClasses($html, $name)[0])->toContain('wrap-anywhere')
        ->and(recordNarrowClasses($html, $name.'/..')[0])->toContain('min-w-0')
        ->and(recordNarrowClasses($html, $name.'/../..')[0])->toContain('min-w-0')
        ->and(recordNarrowClasses($html, $name.'/../../*[name()="svg"]')[0])->toContain('shrink-0')
        ->and(recordNarrowClasses($html, $name.'/../../following-sibling::div')[0])->toContain('shrink-0');
});

it('ships the record page layout utilities in the built CSS', function () {
    $root = __DIR__.'/../../../';
    $manifestPath = $root.'public/vendor/laravel-crm/manifest.json';

    expect(is_file($manifestPath))->toBeTrue('no built manifest — run `npm run build`');

    $manifest = json_decode(file_get_contents($manifestPath), true);
    $css = $root.'public/vendor/laravel-crm/'.$manifest['resources/css/app.css']['file'];

    expect(is_file($css))->toBeTrue('manifest points at a missing app stylesheet');

    expect(file_get_contents($css))
        ->toContain('.grid-cols-1{grid-template-columns:repeat(1,minmax(0,1fr))}')
        ->toContain('.lg\:grid-cols-2{grid-template-columns:repeat(2,minmax(0,1fr))}')
        ->toContain('.lg\:grid-cols-4{grid-template-columns:repeat(4,minmax(0,1fr))}')
        ->toContain('.min-w-0{')
        ->toContain('.shrink-0{flex-shrink:0}')
        ->toContain('.flex-wrap{flex-wrap:wrap}')
        ->toContain('.overflow-x-auto{overflow-x:auto}')
        ->toContain('.wrap-anywhere{overflow-wrap:anywhere}');
});
