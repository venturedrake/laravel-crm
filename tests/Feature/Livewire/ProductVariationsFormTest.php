<?php

use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Facade;
use Livewire\Livewire;
use VentureDrake\LaravelCrm\Livewire\Products\ProductCreate;
use VentureDrake\LaravelCrm\Livewire\Products\ProductEdit;
use VentureDrake\LaravelCrm\Livewire\Products\ProductIndex;
use VentureDrake\LaravelCrm\Livewire\Products\ProductShow;
use VentureDrake\LaravelCrm\Models\Product;
use VentureDrake\LaravelCrm\Models\ProductPrice;
use VentureDrake\LaravelCrm\Models\ProductVariation;
use VentureDrake\LaravelCrm\Tests\Stubs\User;

/*
 * The product form edits a product's variations as an in-memory list of rows
 * which ProductService::syncVariations() persists on save. These tests drive
 * the real ProductCreate / ProductEdit components (and their blades) end to end.
 */

beforeEach(function () {
    app('laravel-crm.settings')->set('currency', 'USD');

    $this->user = $this->actingAsUser(['crm_access' => 1]);
});

function variationRow(array $overrides = []): array
{
    return array_merge([
        'id' => null,
        'name' => '',
        'code' => null,
        'barcode' => null,
        'unit_price' => null,
        'active' => true,
    ], $overrides);
}

/**
 * The form's rows without their row keys, which are random.
 */
function variationsWithoutKeys($component): array
{
    return array_map(fn ($row) => Arr::except($row, 'row_key'), $component->get('variations'));
}

/**
 * A product priced at $10.00 with Small ($12.50) and Large (no own price).
 */
function productWithVariations(): Product
{
    $product = Product::create(['name' => 'Widget', 'user_owner_id' => auth()->id()]);
    $product->productPrices()->create(['unit_price' => 10, 'currency' => 'USD']);

    $small = $product->productVariations()->create(['name' => 'Small', 'code' => 'W-S', 'order' => 1, 'active' => true]);
    $small->productPrices()->create(['product_id' => $product->id, 'unit_price' => '12.50', 'currency' => 'USD']);

    $product->productVariations()->create(['name' => 'Large', 'code' => 'W-L', 'order' => 2, 'active' => false]);

    return $product;
}

test('the create form starts with no variation rows and can add one', function () {
    $component = Livewire::test(ProductCreate::class)
        ->assertSet('variations', [])
        ->assertSee(ucfirst(__('laravel-crm::lang.add_variation')))
        ->call('addVariation');

    expect(variationsWithoutKeys($component))->toBe([variationRow()]);
});

test('creating a product persists its variations, prices and audit columns', function () {
    Livewire::test(ProductCreate::class)
        ->set('name', 'Widget')
        ->set('unit_price', '10.00')
        ->call('addVariation')
        ->call('addVariation')
        ->set('variations.0.name', 'Small')
        ->set('variations.0.code', 'W-S')
        ->set('variations.0.barcode', '111')
        ->set('variations.0.unit_price', '1,234.50')
        ->set('variations.1.name', 'Large')
        ->set('variations.1.code', 'W-L')
        ->set('variations.1.active', false)
        ->call('save')
        ->assertHasNoErrors();

    $product = Product::where('name', 'Widget')->firstOrFail();
    [$small, $large] = $product->productVariations()->get()->all();

    expect($small->only(['name', 'code', 'barcode', 'order', 'active']))
        ->toBe(['name' => 'Small', 'code' => 'W-S', 'barcode' => '111', 'order' => 1, 'active' => true]);
    expect($large->only(['name', 'code', 'order', 'active']))
        ->toBe(['name' => 'Large', 'code' => 'W-L', 'order' => 2, 'active' => false]);

    $smallPrice = $small->productPrices()->sole();
    expect($smallPrice->product_id)->toBe($product->id)
        ->and($smallPrice->product_variation_id)->toBe($small->id)
        ->and($smallPrice->currency)->toBe('USD')
        ->and((int) $smallPrice->getRawOriginal('unit_price'))->toBe(123450);
    expect($large->productPrices()->count())->toBe(0);

    // The product's own price is product-level, and is still its default price.
    $productPrice = ProductPrice::where('product_id', $product->id)->whereNull('product_variation_id')->sole();
    expect($product->getDefaultPrice()->id)->toBe($productPrice->id)
        ->and((int) $productPrice->getRawOriginal('unit_price'))->toBe(1000);

    foreach ([$small, $large] as $variation) {
        expect($variation->external_id)->toMatch('/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/')
            ->and($variation->user_created_id)->toBe($this->user->id);
    }
});

test('the drawer layout create form also saves variations', function () {
    Livewire::test(ProductCreate::class, ['layout' => 'drawer'])
        ->set('name', 'Gadget')
        ->call('addVariation')
        ->set('variations.0.name', 'Blue')
        ->call('createProduct')
        ->assertHasNoErrors()
        ->assertDispatched('product-created');

    expect(Product::where('name', 'Gadget')->sole()->productVariations()->pluck('name')->all())->toBe(['Blue']);
});

test('the edit form loads variation rows with their prices', function () {
    $product = productWithVariations();
    [$small, $large] = $product->productVariations()->get()->all();

    $component = Livewire::test(ProductEdit::class, ['product' => $product])
        ->assertSet('currency', 'USD')
        // wire:model values are filled client-side, so check the bound inputs.
        ->assertSeeHtml('wire:model="variations.1.name"')
        ->assertSeeHtml('wire:model="variations.1.active"')
        // No "up" on the first row, no "down" on the last.
        ->assertDontSeeHtml('wire:click="moveVariationUp(0)"')
        ->assertSeeHtml('wire:click="moveVariationDown(0)"')
        ->assertSeeHtml('wire:click="moveVariationUp(1)"')
        ->assertDontSeeHtml('wire:click="moveVariationDown(1)"');

    expect(variationsWithoutKeys($component))->toBe([
        ['id' => $small->id, 'name' => 'Small', 'code' => 'W-S', 'barcode' => null, 'unit_price' => 12.5, 'active' => true],
        ['id' => $large->id, 'name' => 'Large', 'code' => 'W-L', 'barcode' => null, 'unit_price' => null, 'active' => false],
    ]);
});

// resources/js/product-form-submit.js follows a row by its key, so that a value
// typed while a request is in flight stays with the row it was typed in.
test('each variation row keeps a key of its own when rows are added, moved and removed', function () {
    $component = Livewire::test(ProductEdit::class, ['product' => productWithVariations()])
        ->assertSeeHtml('data-crm-product-form')
        ->call('addVariation');

    [$small, $large, $added] = $keys = array_column($component->get('variations'), 'row_key');
    expect(array_filter(array_unique($keys)))->toHaveCount(3);

    $component->call('moveVariationDown', 0);
    expect(array_column($component->get('variations'), 'row_key'))->toBe([$large, $small, $added]);

    $component->call('removeVariation', 0)->set('currency', 'EUR');
    expect(array_column($component->get('variations'), 'row_key'))->toBe([$small, $added]);
});

test('editing renames, reorders, removes, clears a price and adds variations', function () {
    $product = productWithVariations();
    $medium = $product->productVariations()->create(['name' => 'Medium', 'code' => 'W-M', 'order' => 3]);
    $medium->productPrices()->create(['product_id' => $product->id, 'unit_price' => 11, 'currency' => 'USD']);
    [$small, $large] = $product->productVariations()->get()->all();

    Livewire::test(ProductEdit::class, ['product' => $product])
        // Rows: Small, Large, Medium.
        ->set('variations.0.name', 'Petite')
        ->call('moveVariationDown', 0)
        // Rows: Large, Petite, Medium.
        ->call('removeVariation', 0)
        // Rows: Petite, Medium.
        ->set('variations.1.unit_price', '')
        ->call('addVariation')
        ->set('variations.2.name', 'Huge')
        ->set('variations.2.code', 'W-H')
        ->set('variations.2.unit_price', '20')
        ->call('save')
        ->assertHasNoErrors();

    $rows = $product->productVariations()->get();

    expect($rows->pluck('name')->all())->toBe(['Petite', 'Medium', 'Huge'])
        ->and($rows->pluck('order')->all())->toBe([1, 2, 3])
        ->and($rows[0]->id)->toBe($small->id)
        ->and($rows[1]->id)->toBe($medium->id);

    // Removed: soft-deleted, still resolvable for lines that reference it.
    expect(ProductVariation::find($large->id))->toBeNull();
    $trashed = ProductVariation::withTrashed()->find($large->id);
    expect($trashed)->not->toBeNull()
        ->and($trashed->deleted_at)->not->toBeNull();

    // Cleared price: Medium now falls back to the product price.
    expect($medium->fresh()->productPrices()->count())->toBe(0)
        ->and($product->unitPriceFor($medium->fresh(), 'USD'))->toBe(1000);

    // Untouched price survives the rename and move.
    expect((int) $small->fresh()->priceFor('USD')->getRawOriginal('unit_price'))->toBe(1250);

    $huge = $rows[2];
    expect($huge->code)->toBe('W-H')
        ->and($huge->user_created_id)->toBe($this->user->id)
        ->and((int) $huge->priceFor('USD')->getRawOriginal('unit_price'))->toBe(2000);
});

test('editing a variation price with another currency selected keeps it in the product price currency', function () {
    $product = productWithVariations();
    $small = $product->productVariations()->firstWhere('name', 'Small');

    // The product price ignores the currency select on edit, so the variation
    // prices follow it rather than starting a second, hidden EUR row.
    Livewire::test(ProductEdit::class, ['product' => $product])
        ->set('currency', 'EUR')
        ->set('variations.0.unit_price', '15')
        ->call('save')
        ->assertHasNoErrors();

    expect($small->productPrices()->pluck('currency')->all())->toBe(['USD'])
        ->and((int) $small->priceFor('USD')->getRawOriginal('unit_price'))->toBe(1500);

    Livewire::test(ProductEdit::class, ['product' => $product->fresh()])
        ->assertSet('variations.0.unit_price', 15);
});

test('editing a product priced only in another currency keeps its prices', function () {
    $product = Product::create(['name' => 'Widget', 'user_owner_id' => auth()->id()]);
    $product->productPrices()->create(['unit_price' => 10, 'currency' => 'EUR']);
    $small = $product->productVariations()->create(['name' => 'Small', 'order' => 1, 'active' => true]);
    $small->productPrices()->create(['product_id' => $product->id, 'unit_price' => 12, 'currency' => 'EUR']);

    // There is no USD row, so the form loads the EUR prices rather than
    // blanks - which saving would then have cleared.
    Livewire::test(ProductEdit::class, ['product' => $product])
        ->assertSet('currency', 'EUR')
        ->assertSet('unit_price', 10)
        ->assertSet('variations.0.unit_price', 12)
        ->call('save')
        ->assertHasNoErrors();

    expect($product->productPrices()->get()->map->only(['currency', 'unit_price'])->all())
        ->toBe([['currency' => 'EUR', 'unit_price' => 1000]])
        ->and($small->productPrices()->get()->map->only(['currency', 'unit_price'])->all())
        ->toBe([['currency' => 'EUR', 'unit_price' => 1200]]);
});

test('row reordering and removal ignore out of range indexes', function () {
    $component = Livewire::test(ProductCreate::class)
        ->call('addVariation')
        ->set('variations.0.name', 'Only')
        ->call('moveVariationUp', 0)
        ->call('moveVariationDown', 0)
        ->call('removeVariation', 5);

    expect(variationsWithoutKeys($component))->toBe([variationRow(['name' => 'Only'])]);
});

test('a variation needs a name', function () {
    Livewire::test(ProductCreate::class)
        ->set('name', 'Widget')
        ->call('addVariation')
        ->call('save')
        ->assertHasErrors(['variations.0.name' => 'required']);

    expect(Product::count())->toBe(0);
});

test('a variation price must be a non-negative amount', function () {
    Livewire::test(ProductCreate::class)
        ->set('name', 'Widget')
        ->call('addVariation')
        ->call('addVariation')
        ->set('variations.0.name', 'A')
        ->set('variations.0.unit_price', 'abc')
        ->set('variations.1.name', 'B')
        ->set('variations.1.unit_price', '-5')
        ->call('save')
        ->assertHasErrors(['variations.0.unit_price', 'variations.1.unit_price']);
});

test('the show page lists variations with their own or the fallback price', function () {
    $product = productWithVariations();

    Livewire::test(ProductShow::class, ['product' => $product])
        ->assertSee('Small')
        ->assertSee('W-S')
        ->assertSee('Large')
        ->assertSee(money(1250, 'USD'))
        ->assertDontSee(ucfirst(__('laravel-crm::lang.no_variations')));
});

test('the show page prices variations of a product priced only in another currency', function () {
    $product = Product::create(['name' => 'Widget', 'user_owner_id' => auth()->id()]);
    $product->productPrices()->create(['unit_price' => 10, 'currency' => 'EUR']);
    $small = $product->productVariations()->create(['name' => 'Small', 'order' => 1, 'active' => true]);
    $small->productPrices()->create(['product_id' => $product->id, 'unit_price' => 12, 'currency' => 'EUR']);
    $product->productVariations()->create(['name' => 'Large', 'order' => 2, 'active' => true]);

    // Small at its own price, Large at the product's fallback price.
    Livewire::test(ProductShow::class, ['product' => $product])
        ->assertSee(money(1200, 'EUR'))
        ->assertSee(money(1000, 'EUR'));
});

test('the show page says when a product has no variations', function () {
    $product = Product::create(['name' => 'Plain']);

    Livewire::test(ProductShow::class, ['product' => $product])
        ->assertSee(ucfirst(__('laravel-crm::lang.no_variations')));
});

test('searching the product index by a variation code finds the parent product', function () {
    productWithVariations();
    Product::create(['name' => 'Gizmo']);

    $component = Livewire::test(ProductIndex::class)->set('search', 'W-L');

    expect($component->instance()->products()->pluck('name')->all())->toBe(['Widget']);

    $component->set('search', 'Giz');

    expect($component->instance()->products()->pluck('name')->all())->toBe(['Gizmo']);
});

test('searching the product index by a base product code finds the product', function () {
    Product::create(['name' => 'QA Gadget', 'code' => 'QAG-1', 'user_owner_id' => $this->user->id]);
    Product::create(['name' => 'Gizmo', 'code' => 'GZ-9', 'user_owner_id' => $this->user->id]);

    $component = Livewire::test(ProductIndex::class);
    $names = fn () => $component->instance()->products()->pluck('name')->all();

    $component->set('search', 'QAG-1');
    expect($names())->toBe(['QA Gadget']);

    $component->set('search', 'QAG');
    expect($names())->toBe(['QA Gadget']);

    $component->set('search', 'GZ');
    expect($names())->toBe(['Gizmo']);
});

test('a base product code match still respects the owner filter', function () {
    $other = User::create(['name' => 'Other User', 'email' => 'other'.uniqid().'@example.com', 'password' => bcrypt('secret')]);

    Product::create(['name' => 'Mine', 'code' => 'QAG-1', 'user_owner_id' => $this->user->id]);
    Product::create(['name' => 'Theirs', 'code' => 'QAG-2', 'user_owner_id' => $other->id]);

    $component = Livewire::test(ProductIndex::class)
        ->set('search', 'QAG')
        ->set('user_id', [$this->user->id]);

    expect($component->instance()->products()->pluck('name')->all())->toBe(['Mine']);
});

/**
 * A connected Xero that records the Items it is sent.
 */
function connectedXeroForProducts(): object
{
    $xero = new class
    {
        public array $posted = [];

        public function isConnected(): bool
        {
            return true;
        }

        public function post(string $endpoint, array $payload): array
        {
            $this->posted[] = $payload;

            return ['body' => ['Items' => [[
                'ItemID' => 'xero-item-1', 'Code' => $payload['Code'], 'Name' => $payload['Name'],
                'IsTrackedAsInventory' => false, 'IsSold' => true, 'IsPurchased' => true,
                'SalesDetails' => $payload['SalesDetails'],
            ]]]];
        }

        public function __call($name, $args)
        {
            return null;
        }
    };

    app()->instance('xero', $xero);
    Facade::clearResolvedInstance('xero');

    return $xero;
}

test('with Xero connected, a product priced only in another currency creates and saves', function () {
    $xero = connectedXeroForProducts();

    Livewire::test(ProductCreate::class)
        ->set('name', 'Widget')
        ->set('currency', 'EUR')
        ->set('unit_price', '10.00')
        ->call('save')
        ->assertHasNoErrors();

    $product = Product::where('name', 'Widget')->sole();

    Livewire::test(ProductEdit::class, ['product' => $product])
        ->set('unit_price', '20.00')
        ->call('save')
        ->assertHasNoErrors();

    // Xero gets the price the product actually has, not a missing USD one.
    expect(array_column(array_column($xero->posted, 'SalesDetails'), 'UnitPrice'))->toBe([10, 20]);
});

/*
 * Issue #179: a price is stored to 2 decimals, so a third decimal of a dinar
 * is refused rather than rounded away.
 */

test('a new product refuses a third decimal of a dinar, on its price and on its variations', function () {
    $form = Livewire::test(ProductCreate::class)
        ->set('name', 'Widget')
        ->set('currency', 'KWD')
        ->set('unit_price', '3.456')
        ->call('addVariation')
        ->set('variations.0.name', 'Small')
        ->set('variations.0.unit_price', '1,234.567')
        ->assertSeeHtml('data-decimals="3"')
        ->call('save')
        ->assertHasErrors(['unit_price', 'variations.0.unit_price'])
        ->assertSee('KWD amounts can have at most 2 decimal places');

    expect(Product::count())->toBe(0);

    $form->set('unit_price', '3.45')
        ->set('variations.0.unit_price', '1,234.500')
        ->call('save')
        ->assertHasNoErrors();

    $product = Product::sole();

    expect((int) $product->getPrimaryPrice()->getRawOriginal('unit_price'))->toBe(345)
        ->and((int) $product->productVariations()->sole()->productPrices()->sole()->getRawOriginal('unit_price'))->toBe(123450);
});

test('a new product in dollars or yen takes the prices it took before', function (string $currency) {
    Livewire::test(ProductCreate::class)
        ->set('name', 'Widget')
        ->set('currency', $currency)
        ->set('unit_price', '18.49')
        ->assertSeeHtml('data-decimals="2"')
        ->call('save')
        ->assertHasNoErrors();

    expect((int) Product::sole()->getPrimaryPrice()->getRawOriginal('unit_price'))->toBe(1849);
})->with(['USD', 'JPY']);

test('changing a new product from dinar to dollars holds the prices as the fields show them', function () {
    Livewire::test(ProductCreate::class)
        ->set('currency', 'KWD')
        ->set('unit_price', '3.456')
        ->call('addVariation')
        ->call('addVariation')
        ->set('variations.0.unit_price', '1.234')
        ->set('currency', 'USD')
        ->assertSet('unit_price', 3.46)
        ->assertSet('variations.0.unit_price', 1.23)
        ->assertSet('variations.1.unit_price', null)
        ->assertSeeHtml('data-decimals="2"');
});

test('editing a product checks its prices in the currency they are saved in, not the select', function (string $priced, string $selected, bool $refused) {
    $product = Product::create(['name' => 'Widget', 'user_owner_id' => auth()->id()]);
    $product->productPrices()->create(['unit_price' => 10, 'currency' => $priced]);
    $product->productVariations()->create(['name' => 'Small', 'order' => 1, 'active' => true]);

    $form = Livewire::test(ProductEdit::class, ['product' => $product])
        ->set('currency', $selected)
        ->set('unit_price', '3.456')
        ->set('variations.0.unit_price', '1.234')
        ->assertSeeHtml('data-decimals="'.($refused ? 3 : 2).'"')
        ->call('save');

    $refused
        ? $form->assertHasErrors(['unit_price', 'variations.0.unit_price'])
        : $form->assertHasNoErrors();

    $price = $product->productPrices()->sole();

    expect($price->currency)->toBe($priced)
        ->and((int) $price->getRawOriginal('unit_price'))->toBe($refused ? 1000 : 346);
})->with([
    'dinar' => ['KWD', 'KWD', true],
    'dinar, with dollars selected' => ['KWD', 'USD', true],
    'dollars, with dinar selected' => ['USD', 'KWD', false],
]);
