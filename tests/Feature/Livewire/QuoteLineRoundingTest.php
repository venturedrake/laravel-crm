<?php

/*
 * A quote saved from the form must pass its own amount checks.
 *
 * The form priced a line in float dollars and the CheckAmount helpers in
 * integer cents, so a line of $333.33 x 2.5 saved as 833.32 and the show page
 * then flagged the quote as broken and hid Send/Accept.
 */

use Illuminate\Support\Str;
use Livewire\Livewire;
use VentureDrake\LaravelCrm\Livewire\ModelProducts;
use VentureDrake\LaravelCrm\Livewire\Quotes\QuoteCreate;
use VentureDrake\LaravelCrm\Livewire\Quotes\QuoteEdit;
use VentureDrake\LaravelCrm\Livewire\Quotes\QuoteShow;
use VentureDrake\LaravelCrm\Models\Organization;
use VentureDrake\LaravelCrm\Models\Pipeline;
use VentureDrake\LaravelCrm\Models\Product;
use VentureDrake\LaravelCrm\Models\ProductPrice;
use VentureDrake\LaravelCrm\Models\Quote;
use VentureDrake\LaravelCrm\Models\Setting;

use function VentureDrake\LaravelCrm\Http\Helpers\CheckAmount\lineAmount;
use function VentureDrake\LaravelCrm\Http\Helpers\CheckAmount\subTotal;
use function VentureDrake\LaravelCrm\Http\Helpers\CheckAmount\total;

class RoundingQuoteCreate extends QuoteCreate
{
    public function render()
    {
        return '<div></div>';
    }
}

class RoundingQuoteEdit extends QuoteEdit
{
    public function render()
    {
        return '<div></div>';
    }
}

beforeEach(function () {
    $this->actingAsUserWithPermissions(['view crm quotes', 'create crm quotes', 'edit crm quotes']);

    Setting::updateOrCreate(['name' => 'currency'], ['value' => 'USD']);
    // The show page mounts the Send drawer, whose subject reads this one.
    Setting::updateOrCreate(['name' => 'organization_name'], ['value' => 'Test Organization']);
    app('laravel-crm.settings')->forgetCache();

    Pipeline::create(['external_id' => Str::uuid()->toString(), 'name' => 'Quote Pipeline', 'model' => Quote::class])
        ->pipelineStages()->create(['external_id' => Str::uuid()->toString(), 'name' => 'Draft', 'order' => 0]);
});

test('a quote saved with half-cent lines passes its amount checks', function () {
    $productA = Product::create(['name' => 'A']);
    $productB = Product::create(['name' => 'B']);
    $productC = Product::create(['name' => 'C']);

    // A blank form starts with one row.
    $lines = Livewire::test(ModelProducts::class)->call('add')->call('add');

    foreach ([[0, $productA, '333.33', 2.5], [1, $productB, '9.99', 3.5], [2, $productC, '9.99', 0.5]] as [$index, $product, $price, $quantity]) {
        $lines->set("products.$index.id", $product->id);
        $lines->set("products.$index.unit_price", $price);
        $lines->set("products.$index.quantity", $quantity);
    }

    Livewire::test(RoundingQuoteCreate::class)
        ->set('person_name', 'Jane Buyer')
        ->set('title', 'Rounding quote')
        ->call('updateProducts', $lines->get('products'), $lines->get('sub_total'), $lines->get('tax'), $lines->get('total'))
        ->call('save')
        ->assertHasNoErrors();

    $quote = Quote::with('quoteProducts')->sole();

    expect($quote->quoteProducts->pluck('amount')->all())->toBe([83333, 3497, 500])
        ->and($quote->subtotal)->toBe(87330)
        ->and(subTotal($quote))->toBeTrue()
        ->and(total($quote))->toBeTrue();

    foreach ($quote->quoteProducts as $quoteProduct) {
        expect(lineAmount($quoteProduct))->toBeTrue();
    }
});

/*
 * Issue #177: a yen quote with a unit price of 18.49 was priced at ¥18 and
 * stored at 18.49, so it lost Send, Accept and Reject the moment it was saved.
 */

/**
 * Save the way the browser does: the line items component prepares the rows
 * Save captured, and the form saves what came back.
 */
function saveQuoteLines($form, $lines)
{
    $lines->call('prepareForSave', $lines->get('products'));

    return $form->call('saveWithProducts', [
        'products' => $lines->get('products'),
        'sub_total' => $lines->get('sub_total'),
        'tax' => $lines->get('tax'),
        'total' => $lines->get('total'),
    ]);
}

function yenQuoteForm()
{
    return Livewire::test(RoundingQuoteCreate::class)
        ->set('person_name', 'Jane Buyer')
        ->set('title', 'Yen quote')
        ->set('currency', 'JPY');
}

/**
 * A quote with one line at 18.49 x 25, stored with the amount given.
 */
function fractionalYenQuote(float $amount = 450, ?float $subtotal = null): Quote
{
    $quote = Quote::create([
        'title' => 'Stuck quote', 'currency' => 'JPY', 'organization_id' => Organization::create(['name' => 'Customer Co'])->id,
        'subtotal' => $subtotal ?? $amount, 'tax' => 0, 'total' => $subtotal ?? $amount,
    ]);
    $quote->quoteProducts()->create([
        'product_id' => Product::create(['name' => 'Bolt'])->id, 'quantity' => 25, 'price' => 18.49,
        'amount' => $amount, 'tax_amount' => 0, 'tax_rate' => 0, 'currency' => 'JPY',
    ]);

    return $quote->fresh();
}

test('a fraction of a yen typed as a unit price is refused with an error on the price', function () {
    $lines = Livewire::test(ModelProducts::class, ['currency' => 'JPY'])
        ->set('products.0.id', Product::create(['name' => 'Bolt'])->id)
        ->set('products.0.quantity', 25)
        ->set('products.0.unit_price', '18.49')
        ->assertHasErrors('products.0.unit_price')
        ->assertSee('JPY has no decimals');

    saveQuoteLines(yenQuoteForm(), $lines)->assertHasErrors('products.0.unit_price');

    // Still shown once Save has been through.
    $lines->assertHasErrors('products.0.unit_price');

    expect(Quote::count())->toBe(0);

    $lines->set('products.0.unit_price', '18')->assertHasNoErrors();
});

test('a yen quote at a whole unit price passes its amount checks, saved and saved again', function () {
    $lines = Livewire::test(ModelProducts::class, ['currency' => 'JPY'])
        ->set('products.0.id', Product::create(['name' => 'Bolt'])->id)
        ->set('products.0.quantity', 25)
        ->set('products.0.unit_price', '18.00');

    saveQuoteLines(yenQuoteForm(), $lines)->assertHasNoErrors();

    $assertSaved = function (int $amount) {
        $quote = Quote::with('quoteProducts')->sole();

        expect((int) $quote->quoteProducts->sole()->price)->toBe(1800)
            ->and((int) $quote->quoteProducts->sole()->amount)->toBe($amount)
            ->and((int) $quote->subtotal)->toBe($amount)
            ->and(subTotal($quote))->toBeTrue()
            ->and(total($quote))->toBeTrue();

        return $quote;
    };

    $quote = $assertSaved(45000);

    $lines = Livewire::test(ModelProducts::class, ['model' => $quote, 'currency' => 'JPY'])
        ->set('products.0.quantity', 2.5);

    saveQuoteLines(Livewire::test(RoundingQuoteEdit::class, ['quote' => $quote]), $lines)->assertHasNoErrors();

    $assertSaved(4500);
});

test('switching a quote to yen shows the error on a price with cents, and switching back clears it', function () {
    $lines = Livewire::test(ModelProducts::class, ['currency' => 'USD'])
        ->set('products.0.id', Product::create(['name' => 'Bolt'])->id)
        ->set('products.0.unit_price', '18.49')
        ->assertHasNoErrors();

    // The prop is reactive, so the test sets it on the instance as the form would.
    $component = $lines->instance();
    $component->currency = 'JPY';
    $component->render();
    expect($component->getErrorBag()->has('products.0.unit_price'))->toBeTrue();

    $component->currency = 'USD';
    $component->render();
    expect($component->getErrorBag()->isEmpty())->toBeTrue();
});

test('the error follows its row when another is removed or moved', function () {
    $product = Product::create(['name' => 'Bolt']);

    $lines = Livewire::test(ModelProducts::class, ['currency' => 'JPY'])
        ->call('add')
        ->set('products.0.id', $product->id)
        ->set('products.1.id', $product->id)
        ->set('products.0.unit_price', '10')
        ->set('products.1.unit_price', '18.49')
        ->assertHasErrors('products.1.unit_price')
        ->call('moveProduct', 1, 0)
        ->assertHasErrors('products.0.unit_price')
        ->assertHasNoErrors('products.1.unit_price')
        ->call('remove', 0)
        ->assertHasNoErrors();

    expect($lines->get('products'))->toHaveCount(1);
});

test('a picked product or variation fills a price the currency can hold', function () {
    $product = Product::create(['name' => 'Bolt']);
    ProductPrice::create(['product_id' => $product->id, 'currency' => 'USD', 'unit_price' => 18.49]);
    $variation = $product->productVariations()->create(['name' => 'Long']);
    ProductPrice::create(['product_id' => $product->id, 'product_variation_id' => $variation->id, 'currency' => 'JPY', 'unit_price' => 20.5]);

    Livewire::test(ModelProducts::class, ['currency' => 'JPY'])
        ->set('products.0.id', $product->id)
        ->assertSet('products.0.unit_price', 18)
        ->set('products.0.product_variation_id', $variation->id)
        ->assertSet('products.0.unit_price', 21)
        ->assertHasNoErrors();

    Livewire::test(ModelProducts::class, ['currency' => 'USD'])
        ->set('products.0.id', $product->id)
        ->assertSet('products.0.unit_price', 18.49);
});

test('a quote already stuck on a fraction of a yen can be sent, accepted and rejected', function () {
    Livewire::test(QuoteShow::class, ['quote' => fractionalYenQuote()])
        ->assertSeeHtml('wire:click="accept(')
        ->assertSeeHtml('wire:click="reject(')
        ->assertSeeLivewire('crm-quote-send')
        ->assertDontSee('Error with quote, check amounts');
});

test('a quote whose total does not match its lines is still blocked', function () {
    Livewire::test(QuoteShow::class, ['quote' => fractionalYenQuote(450, subtotal: 460)])
        ->assertDontSeeHtml('wire:click="accept(')
        ->assertDontSeeHtml('wire:click="reject(')
        ->assertDontSeeLivewire('crm-quote-send')
        ->assertSee('Error with quote, check amounts');
});

test('an older yen line opens at a whole price and saves at it', function (float $amount) {
    $quote = fractionalYenQuote($amount);

    $lines = Livewire::test(ModelProducts::class, ['model' => $quote, 'currency' => 'JPY'])
        ->assertSet('products.0.unit_price', 18)
        ->assertSet('products.0.amount', 450)
        ->assertSet('sub_total', 450.0)
        ->assertHasNoErrors();

    // Opening it saves nothing.
    expect((int) $quote->quoteProducts()->sole()->price)->toBe(1849);

    saveQuoteLines(Livewire::test(RoundingQuoteEdit::class, ['quote' => $quote]), $lines)->assertHasNoErrors();

    $quote = $quote->fresh();

    expect((int) $quote->quoteProducts()->sole()->price)->toBe(1800)
        ->and((int) $quote->quoteProducts()->sole()->amount)->toBe(45000)
        ->and((int) $quote->total)->toBe(45000)
        ->and(total($quote))->toBeTrue();
})->with(['priced from the rounded price' => 450, 'priced from the stored price' => 462]);

test('an older dollar line opens as it was saved', function () {
    $quote = Quote::create(['title' => 'Dollar quote', 'currency' => 'USD', 'subtotal' => 400, 'tax' => 0, 'total' => 400]);
    // A discounted line: not its price x quantity.
    $quote->quoteProducts()->create([
        'product_id' => Product::create(['name' => 'Bolt'])->id, 'quantity' => 25, 'price' => 18.49,
        'amount' => 400, 'tax_amount' => 0, 'tax_rate' => 0, 'currency' => 'USD',
    ]);

    Livewire::test(ModelProducts::class, ['model' => $quote, 'currency' => 'USD'])
        ->assertSet('products.0.unit_price', 18.49)
        ->assertSet('products.0.amount', 400)
        ->assertHasNoErrors();
});

test('a stuck quote whose lines were priced in different ways works again', function () {
    // 25 at 18.49 from before yen rounding, and 50 edited since: 462 + 900.
    $quote = fractionalYenQuote(462, subtotal: 1362);
    $quote->quoteProducts()->create([
        'product_id' => Product::create(['name' => 'Nut'])->id, 'quantity' => 50, 'price' => 18.49,
        'amount' => 900, 'tax_amount' => 0, 'tax_rate' => 0, 'currency' => 'JPY',
    ]);

    Livewire::test(QuoteShow::class, ['quote' => $quote->fresh()])
        ->assertSeeHtml('wire:click="accept(')
        ->assertDontSee('Error with quote, check amounts');

    $quote->update(['subtotal' => 1370, 'total' => 1370]);

    Livewire::test(QuoteShow::class, ['quote' => $quote->fresh()])
        ->assertDontSeeHtml('wire:click="accept(')
        ->assertSee('Error with quote, check amounts');
});

test('a whole price next to a fractional one is still rounded to whole yen', function () {
    $lines = Livewire::test(ModelProducts::class, ['currency' => 'JPY'])
        ->call('add')
        ->set('products.0.id', Product::create(['name' => 'Bolt'])->id)
        ->set('products.1.id', Product::create(['name' => 'Nut'])->id)
        ->set('products.1.unit_price', '18.49')
        ->set('products.0.unit_price', '5')
        ->set('products.0.quantity', 7.499)
        ->set('products.1.unit_price', '18')
        ->assertSet('products.0.amount', 37)
        ->assertSet('total', 55.0);

    saveQuoteLines(yenQuoteForm(), $lines)->assertHasNoErrors();

    $quote = Quote::with('quoteProducts')->sole();

    // 5 x 7.499 is 37.495, so 37 - and not 38 by way of 37.50.
    expect($quote->quoteProducts->map(fn ($line) => (int) $line->amount)->all())->toBe([3700, 1800])
        ->and(total($quote))->toBeTrue();
});
