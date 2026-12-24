<?php

/*
 * Issue #165. On a 390px screen the product page was ~432px wide, so the
 * whole page scrolled sideways. Below `lg` the page grid and its two columns
 * had no column template, so each got one implicit `auto` track, whose minimum
 * is the min-content width of its items. The variations table's width flowed
 * up through its `overflow-x-auto` wrapper, the card and both tracks, so the
 * wrapper never got a bounded width to scroll inside.
 *
 * The browser spec (tests/browser/product-show-narrow.spec.js) measures the
 * layout. This pins the classes that fix it, and checks that the built CSS
 * has them: hosts only load public/vendor/laravel-crm, so a stale build would
 * quietly undo the fix.
 */

use Livewire\Livewire;
use VentureDrake\LaravelCrm\Livewire\Products\ProductShow;
use VentureDrake\LaravelCrm\Models\Field;
use VentureDrake\LaravelCrm\Models\Product;

beforeEach(function () {
    app('laravel-crm.settings')->set('currency', 'USD');

    $this->actingAsUser(['crm_access' => 1]);

    $this->product = Product::create([
        'name' => 'Narrow product',
        'code' => 'SKU-HYDRAULIC-REGULATOR-ASSEMBLY-0001234567',
        'barcode' => '9780201379624978020137962497802013796249',
    ]);
    foreach (['USD' => 10, 'EUR' => 9, 'GBP' => 8] as $currency => $price) {
        $this->product->productPrices()->create(['currency' => $currency, 'unit_price' => $price]);
    }
    foreach (['Small', 'Medium', 'Large'] as $order => $name) {
        $this->product->productVariations()->create(['name' => $name, 'code' => 'SKU-'.$name, 'order' => $order, 'active' => true]);
    }
    $field = Field::create(['name' => 'Datasheet', 'type' => 'text']);
    $this->product->fields()->create(['field_id' => $field->id, 'value' => 'https://example.test/datasheets/regulator.pdf']);
});

/**
 * The class lists of the elements an XPath query finds in rendered HTML.
 */
function productNarrowClasses(string $html, string $query): array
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

const PRODUCT_NARROW_GRID = '//div[contains(concat(" ", normalize-space(@class), " "), " crm-content ")]/div[contains(concat(" ", normalize-space(@class), " "), " lg:grid-cols-2 ")]';

it('gives the page grid and both columns a shrinkable single column below lg', function () {
    $html = Livewire::test(ProductShow::class, ['product' => $this->product])->html();

    $grid = productNarrowClasses($html, PRODUCT_NARROW_GRID);
    expect($grid)->toHaveCount(1)
        ->and($grid[0])->toContain('grid', 'grid-cols-1', 'lg:grid-cols-2');

    $columns = productNarrowClasses($html, PRODUCT_NARROW_GRID.'/div');
    expect($columns)->toHaveCount(2);
    foreach ($columns as $column) {
        expect($column)->toContain('grid', 'grid-cols-1', 'min-w-0');
    }
});

it('keeps the prices and variations tables inside their own scrollers', function () {
    $html = Livewire::test(ProductShow::class, ['product' => $this->product])->html();

    $scrollers = productNarrowClasses($html, '//div[contains(concat(" ", normalize-space(@class), " "), " overflow-x-auto ")]');
    expect($scrollers)->toHaveCount(2);

    $tables = productNarrowClasses($html, '//div[contains(concat(" ", normalize-space(@class), " "), " overflow-x-auto ")]/table');
    expect($tables)->toHaveCount(2);
});

it('lets long detail and custom field values wrap', function () {
    $html = Livewire::test(ProductShow::class, ['product' => $this->product])
        ->assertSee('SKU-HYDRAULIC-REGULATOR-ASSEMBLY-0001234567')
        ->assertSee('https://example.test/datasheets/regulator.pdf')
        ->html();

    // Eleven product details plus the Datasheet custom field.
    $values = productNarrowClasses($html, PRODUCT_NARROW_GRID.'//div[contains(concat(" ", normalize-space(@class), " "), " flex-row ")][strong]/span');
    expect($values)->toHaveCount(12);
    foreach ($values as $value) {
        expect($value)->toContain('min-w-0', 'wrap-anywhere');
    }
});

it('lets a long product name wrap in the header', function () {
    $html = Livewire::test(ProductShow::class, ['product' => $this->product])->html();

    $header = productNarrowClasses($html, '//div[contains(concat(" ", normalize-space(@class), " "), " crm-content ")]/div[1]');
    expect($header[0])->toContain('wrap-anywhere');
});

it('ships the product page layout utilities in the built CSS', function () {
    $root = __DIR__.'/../../../';
    $manifestPath = $root.'public/vendor/laravel-crm/manifest.json';

    expect(is_file($manifestPath))->toBeTrue('no built manifest — run `npm run build`');

    $manifest = json_decode(file_get_contents($manifestPath), true);
    $css = $root.'public/vendor/laravel-crm/'.$manifest['resources/css/app.css']['file'];

    expect(is_file($css))->toBeTrue('manifest points at a missing app stylesheet');

    expect(file_get_contents($css))
        ->toContain('.grid-cols-1{grid-template-columns:repeat(1,minmax(0,1fr))}')
        ->toContain('.lg\:grid-cols-2{grid-template-columns:repeat(2,minmax(0,1fr))}')
        ->toContain('.min-w-0{')
        ->toContain('.overflow-x-auto{')
        ->toContain('.wrap-anywhere{overflow-wrap:anywhere}');
});
