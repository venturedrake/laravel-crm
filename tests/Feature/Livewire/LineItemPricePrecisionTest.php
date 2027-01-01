<?php

/*
 * Issue #177 on the other forms that share the line items: an order, invoice
 * or purchase order in a currency with no decimals takes whole unit prices
 * only - except where the price is carried over and cannot be edited: on an
 * order made from a quote, or an invoice made from an order, while it stays in
 * the currency of the document it comes from. The order keeps the amount of
 * the quote. The invoice is billed at the whole price, as in 2.7.9.
 */

use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Livewire\Livewire;
use VentureDrake\LaravelCrm\Livewire\Invoices\InvoiceCreate;
use VentureDrake\LaravelCrm\Livewire\Invoices\InvoiceEdit;
use VentureDrake\LaravelCrm\Livewire\ModelProducts;
use VentureDrake\LaravelCrm\Livewire\Orders\OrderCreate;
use VentureDrake\LaravelCrm\Livewire\PurchaseOrders\PurchaseOrderCreate;
use VentureDrake\LaravelCrm\Livewire\Quotes\QuoteCreate;
use VentureDrake\LaravelCrm\Models\Deal;
use VentureDrake\LaravelCrm\Models\Invoice;
use VentureDrake\LaravelCrm\Models\Order;
use VentureDrake\LaravelCrm\Models\Organization;
use VentureDrake\LaravelCrm\Models\Pipeline;
use VentureDrake\LaravelCrm\Models\Product;
use VentureDrake\LaravelCrm\Models\PurchaseOrder;
use VentureDrake\LaravelCrm\Models\Quote;
use VentureDrake\LaravelCrm\Models\Setting;
use VentureDrake\LaravelCrm\Models\TaxRate;
use VentureDrake\LaravelCrm\Services\InvoiceService;

use function VentureDrake\LaravelCrm\Http\Helpers\CheckAmount\lineAmount;
use function VentureDrake\LaravelCrm\Http\Helpers\CheckAmount\subTotal;
use function VentureDrake\LaravelCrm\Http\Helpers\CheckAmount\total;

beforeEach(function () {
    $this->actingAsUserWithPermissions([
        'view crm quotes', 'create crm quotes', 'edit crm quotes',
        'view crm orders', 'create crm orders', 'edit crm orders',
        'view crm invoices', 'create crm invoices', 'edit crm invoices',
        'view crm purchase orders', 'create crm purchase orders', 'edit crm purchase orders',
    ]);

    Setting::updateOrCreate(['name' => 'currency'], ['value' => 'USD']);
    Setting::updateOrCreate(['name' => 'team'], ['value' => 'related']);
    app('laravel-crm.settings')->forgetCache();

    foreach ([Quote::class, Order::class, Invoice::class, PurchaseOrder::class] as $model) {
        Pipeline::create(['external_id' => Str::uuid()->toString(), 'name' => class_basename($model), 'model' => $model])
            ->pipelineStages()->create(['external_id' => Str::uuid()->toString(), 'name' => 'Draft', 'order' => 0]);
    }

    $this->product = Product::create(['name' => 'Bolt']);
    $this->customer = Organization::create(['name' => 'Customer Co']);
});

/**
 * Save the way the browser does: the line items component prepares the rows
 * Save captured, and the form saves what came back.
 */
function savePrecisionLines($form, $lines)
{
    $lines->call('prepareForSave', $lines->get('products'));

    return $form->call('saveWithProducts', ['products' => $lines->get('products')]);
}

/**
 * The line items component, with a currency the test can change as the parent
 * form does: Livewire refuses to set a reactive prop on a component under test.
 */
class PrecisionModelProducts extends ModelProducts
{
    public ?string $currency = null;
}

/**
 * A quote or order saved before unit prices had to be whole yen: 18.49 x 25,
 * priced at ¥18 unless given another amount.
 */
function olderYenDocument(string $model, string $relation, float $amount = 450, string $currency = 'JPY')
{
    $document = $model::create(array_merge(
        ['currency' => $currency, 'subtotal' => $amount, 'tax' => 0, 'total' => $amount, 'organization_id' => test()->customer->id],
        $model === Quote::class ? ['title' => 'Older yen quote'] : [],
    ));
    $document->{$relation}()->create([
        'product_id' => test()->product->id, 'quantity' => 25, 'price' => 18.49,
        'amount' => $amount, 'tax_amount' => 0, 'tax_rate' => 0, 'currency' => $currency,
    ]);

    return $document->fresh();
}

/**
 * An invoice line at 18.49 x 25 = ¥450, with a payment recorded.
 */
function paidYenInvoice(): Invoice
{
    $invoice = app(InvoiceService::class)->create(new Request([
        'currency' => 'JPY',
        'products' => [['id' => test()->product->id, 'quantity' => 25, 'unit_price' => 18.49, 'amount' => 450, 'comments' => null]],
    ]), null, test()->customer);

    $invoice->update(['amount_paid' => 100, 'amount_due' => 350]);

    return $invoice->fresh();
}

test('each form refuses a fraction of a yen and takes a whole price', function (string $form, string $model, string $relation) {
    $lines = Livewire::test(ModelProducts::class, ['currency' => 'JPY', 'creating' => class_basename($model), 'from' => null])
        ->set('products.0.id', $this->product->id)
        ->set('products.0.quantity', 25)
        ->set('products.0.unit_price', '18.49')
        ->assertHasErrors('products.0.unit_price');

    $component = Livewire::test($form)
        ->set('organization_id', $this->customer->id)
        ->set('organization_name', $this->customer->name)
        ->set('currency', 'JPY');

    savePrecisionLines($component, $lines)->assertHasErrors('products.0.unit_price');

    expect($model::count())->toBe(0);

    savePrecisionLines($component, $lines->set('products.0.unit_price', '18'))->assertHasNoErrors();

    $line = $model::sole()->{$relation}()->sole();

    expect((int) $line->price)->toBe(1800)
        ->and((int) $line->amount)->toBe(45000)
        ->and((int) $model::sole()->total)->toBe(45000);
})->with([
    'order' => [OrderCreate::class, Order::class, 'orderProducts'],
    'invoice' => [InvoiceCreate::class, Invoice::class, 'invoiceLines'],
    'purchase order' => [PurchaseOrderCreate::class, PurchaseOrder::class, 'purchaseOrderLines'],
]);

test('a dollar order still takes a price with cents', function () {
    $lines = Livewire::test(ModelProducts::class, ['currency' => 'USD', 'from' => null])
        ->set('products.0.id', $this->product->id)
        ->set('products.0.quantity', 25)
        ->set('products.0.unit_price', '18.49');

    savePrecisionLines(
        Livewire::test(OrderCreate::class)->set('organization_id', $this->customer->id)->set('organization_name', $this->customer->name),
        $lines
    )->assertHasNoErrors();

    expect((int) Order::sole()->orderProducts()->sole()->price)->toBe(1849)
        ->and((int) Order::sole()->subtotal)->toBe(46225);
});

test('an order made from an older yen quote keeps the amounts of the quote', function () {
    $quote = olderYenDocument(Quote::class, 'quoteProducts');

    $lines = Livewire::test(ModelProducts::class, ['model' => $quote, 'currency' => 'JPY', 'from' => 'Quote'])
        ->assertHasNoErrors()
        ->assertSet('products.0.unit_price', 18.49)
        ->assertSet('products.0.amount', 450);

    savePrecisionLines(Livewire::test(OrderCreate::class, ['fromModelType' => 'quote', 'fromModelId' => $quote->id]), $lines)
        ->assertHasNoErrors();

    $order = Order::sole();

    expect((int) $order->orderProducts()->sole()->price)->toBe(1849)
        ->and((int) $order->orderProducts()->sole()->amount)->toBe(45000)
        ->and((int) $order->total)->toBe(45000)
        ->and(subTotal($order))->toBeTrue()
        ->and(total($order))->toBeTrue();
});

test('an invoice made from an older yen order is billed at the whole price', function (float $amount) {
    $order = olderYenDocument(Order::class, 'orderProducts', $amount);

    $lines = Livewire::test(ModelProducts::class, ['model' => $order, 'currency' => 'JPY', 'creating' => 'Invoice', 'from' => 'Order'])
        ->assertHasNoErrors()
        ->assertSet('products.0.amount', 450);

    savePrecisionLines(Livewire::test(InvoiceCreate::class, ['fromModelType' => 'order', 'fromModelId' => $order->id]), $lines)
        ->assertHasNoErrors();

    expect((int) Invoice::sole()->total)->toBe(45000)
        ->and(lineAmount(Invoice::sole()->invoiceLines()->sole()))->toBeTrue();

    // Edited, it still comes to the same.
    $lines = Livewire::test(ModelProducts::class, ['model' => Invoice::sole(), 'currency' => 'JPY', 'creating' => 'Invoice', 'from' => null])
        ->assertSet('products.0.unit_price', 18);

    savePrecisionLines(Livewire::test(InvoiceEdit::class, ['invoice' => Invoice::sole()]), $lines)->assertHasNoErrors();

    expect((int) Invoice::sole()->total)->toBe(45000)
        ->and(lineAmount(Invoice::sole()->invoiceLines()->sole()))->toBeTrue();
})->with([450, 462, 462.25]);

test('prices carried over from a dollar document are refused when it is changed to yen', function (string $form, string $source, string $relation, string $created) {
    $document = olderYenDocument($source, $relation, 462.25, 'USD');
    $from = class_basename($source);

    $lines = Livewire::test(PrecisionModelProducts::class, ['model' => $document, 'currency' => 'USD', 'creating' => class_basename($created), 'from' => $from])
        ->assertHasNoErrors()
        ->set('currency', 'JPY')
        ->assertHasErrors('products.0.unit_price')
        ->assertSee('JPY has no decimals - change the currency back to USD');

    $component = Livewire::test($form, ['fromModelType' => strtolower($from), 'fromModelId' => $document->id])->set('currency', 'JPY');

    savePrecisionLines($component, $lines)->assertHasErrors('products.0.unit_price');

    expect($created::count())->toBe(0);

    // Changed back, it saves as it was agreed.
    savePrecisionLines($component->set('currency', 'USD'), $lines->set('currency', 'USD')->assertHasNoErrors())->assertHasNoErrors();

    expect((int) $created::sole()->total)->toBe(46225);

    // So does a quantity typed while it was refused.
    Livewire::test(PrecisionModelProducts::class, ['model' => $document, 'currency' => 'USD', 'creating' => class_basename($created), 'from' => 'Quote'])
        ->set('currency', 'JPY')
        ->set('products.0.quantity', 5)
        ->set('currency', 'USD')
        ->assertSet('products.0.amount', 92.45);
})->with([
    'order from a quote' => [OrderCreate::class, Quote::class, 'quoteProducts', Order::class],
    'invoice from an order' => [InvoiceCreate::class, Order::class, 'orderProducts', Invoice::class],
]);

test('a purchase order made from an older yen order opens at a whole price, as it can be edited', function () {
    $order = olderYenDocument(Order::class, 'orderProducts');

    $lines = Livewire::test(ModelProducts::class, ['model' => $order, 'currency' => 'JPY', 'creating' => 'PurchaseOrder', 'from' => 'Order'])
        ->assertHasNoErrors()
        ->assertSet('products.0.unit_price', 18)
        ->set('products.0.unit_price', '18.49')
        ->assertHasErrors('products.0.unit_price');

    savePrecisionLines(
        Livewire::test(PurchaseOrderCreate::class, ['fromModelType' => 'order', 'fromModelId' => $order->id])
            ->set('organization_id', $this->customer->id)->set('organization_name', $this->customer->name),
        $lines
    )->assertHasErrors('products.0.unit_price');
});

test('the terms of a paid yen invoice with a fractional price can still be edited', function (float $savedAmount) {
    $invoice = paidYenInvoice();

    // The larger amounts are from before lines were rounded to whole yen.
    $invoice->invoiceLines()->sole()->update(['amount' => $savedAmount]);
    $invoice->update(['subtotal' => $savedAmount, 'total' => $savedAmount]);
    $before = $invoice->invoiceLines()->sole()->getRawOriginal();

    $lines = Livewire::test(ModelProducts::class, ['model' => $invoice, 'currency' => 'JPY', 'creating' => 'Invoice', 'from' => null])
        ->assertHasNoErrors()
        ->assertSet('products.0.unit_price', 18)
        ->assertSet('products.0.amount', $savedAmount);

    savePrecisionLines(Livewire::test(InvoiceEdit::class, ['invoice' => $invoice])->set('terms', 'Net 30'), $lines)
        ->assertHasNoErrors()
        ->assertRedirect();

    $invoice = $invoice->fresh();
    $line = $invoice->invoiceLines()->sole();

    // The line stays exactly as it was billed, price included.
    expect($invoice->terms)->toBe('Net 30')
        ->and((int) $line->price)->toBe((int) $before['price'])
        ->and((int) $line->amount)->toBe((int) $before['amount'])
        ->and((int) $invoice->getRawOriginal('total'))->toBe((int) round($savedAmount * 100))
        ->and(lineAmount($line))->toBeTrue();
})->with([450, 462, 462.25]);

test('repricing a line of a paid yen invoice is still refused', function () {
    $invoice = paidYenInvoice();

    $lines = Livewire::test(ModelProducts::class, ['model' => $invoice, 'currency' => 'JPY', 'creating' => 'Invoice', 'from' => null])
        ->set('products.0.unit_price', '19');

    savePrecisionLines(Livewire::test(InvoiceEdit::class, ['invoice' => $invoice])->set('terms', 'Net 30'), $lines)
        ->assertNoRedirect();

    expect((int) $invoice->fresh()->invoiceLines()->sole()->price)->toBe(1849)
        ->and((int) $invoice->fresh()->getRawOriginal('total'))->toBe(45000);
});

test('a paid dollar invoice cannot be changed to yen at the rounded price', function () {
    $invoice = app(InvoiceService::class)->create(new Request([
        'currency' => 'USD',
        'products' => [['id' => $this->product->id, 'quantity' => 25, 'unit_price' => 18.49, 'amount' => 462.25, 'comments' => null]],
    ]), null, $this->customer);
    $invoice->update(['amount_paid' => 100, 'amount_due' => 362.25]);

    $lines = Livewire::test(PrecisionModelProducts::class, ['model' => $invoice->fresh(), 'currency' => 'USD', 'creating' => 'Invoice', 'from' => null])
        ->set('currency', 'JPY')
        ->assertHasErrors('products.0.unit_price')
        ->set('products.0.unit_price', '18')
        ->assertHasNoErrors()
        ->assertSet('products.0.amount', 450);

    savePrecisionLines(Livewire::test(InvoiceEdit::class, ['invoice' => $invoice->fresh()])->set('currency', 'JPY'), $lines)
        ->assertNoRedirect();

    expect($invoice->fresh()->currency)->toBe('USD')
        ->and((int) $invoice->fresh()->invoiceLines()->sole()->price)->toBe(1849)
        ->and((int) $invoice->fresh()->getRawOriginal('total'))->toBe(46225);
});

test('an unpaid invoice 2.7.9 made from an older yen order keeps its total when something else is edited', function (float $ordered, float $price) {
    $order = olderYenDocument(Order::class, 'orderProducts', $ordered);
    $invoice = Invoice::create(['order_id' => $order->id, 'organization_id' => $this->customer->id, 'currency' => 'JPY', 'subtotal' => 450, 'tax' => 0, 'total' => 450, 'amount_due' => 450]);
    $invoice->invoiceLines()->create([
        'order_product_id' => $order->orderProducts()->sole()->id, 'product_id' => $this->product->id, 'quantity' => 25,
        'price' => $price, 'amount' => 450, 'tax_amount' => 0, 'tax_rate' => 0, 'currency' => 'JPY',
    ]);

    // Twice, as the first save stores the price as 18.
    foreach (['Net 30', 'Net 60'] as $terms) {
        $lines = Livewire::test(ModelProducts::class, ['model' => $invoice->fresh(), 'currency' => 'JPY', 'creating' => 'Invoice', 'from' => null])
            ->assertSet('products.0.unit_price', 18)
            ->assertSet('products.0.amount', 450)
            ->assertHasNoErrors();

        savePrecisionLines(Livewire::test(InvoiceEdit::class, ['invoice' => $invoice->fresh()])->set('terms', $terms), $lines)
            ->assertHasNoErrors()
            ->assertRedirect();

        expect($invoice->fresh()->terms)->toBe($terms)
            ->and((int) $invoice->fresh()->getRawOriginal('total'))->toBe(45000)
            ->and((int) $invoice->fresh()->getRawOriginal('amount_due'))->toBe(45000);
    }

    // A quantity changed and put back is the saved line again; a new price is not.
    $lines->set('products.0.quantity', 10)
        ->set('products.0.quantity', 25)
        ->assertSet('products.0.amount', 450)
        ->set('products.0.unit_price', '20')
        ->assertSet('products.0.amount', 500);

    savePrecisionLines(Livewire::test(InvoiceEdit::class, ['invoice' => $invoice->fresh()]), $lines)->assertHasNoErrors();

    expect((int) $invoice->fresh()->getRawOriginal('total'))->toBe(50000)
        ->and((int) $invoice->fresh()->invoiceLines()->sole()->price)->toBe(2000);
})->with([450, 462, 462.25])->with(['price as stored by 2.7.9' => 18.49, 'price corrected to 18' => 18.0]);

test('an unpaid yen invoice line that is not its price x quantity is still worked out again', function () {
    $order = olderYenDocument(Order::class, 'orderProducts', 462);
    $invoice = Invoice::create(['order_id' => $order->id, 'organization_id' => $this->customer->id, 'currency' => 'JPY', 'subtotal' => 462, 'tax' => 0, 'total' => 462]);
    // The whole order line's amount against part of its quantity.
    $invoice->invoiceLines()->create([
        'order_product_id' => $order->orderProducts()->sole()->id, 'product_id' => $this->product->id, 'quantity' => 10,
        'price' => 18.49, 'amount' => 462, 'tax_amount' => 0, 'tax_rate' => 0, 'currency' => 'JPY',
    ]);

    Livewire::test(ModelProducts::class, ['model' => $invoice->fresh(), 'currency' => 'JPY', 'creating' => 'Invoice', 'from' => null])
        ->assertSet('products.0.amount', 180);
});

test('a change to yen that is refused loses no cents when it is changed back', function (string $form, string $model, string $relation, ?string $field, mixed $value, int $expected) {
    $lines = Livewire::test(PrecisionModelProducts::class, ['currency' => 'USD', 'creating' => class_basename($model), 'from' => null])
        ->set('products.0.id', $this->product->id)
        ->set('products.0.quantity', 25)
        ->set('products.0.unit_price', '18.49')
        ->set('currency', 'JPY');

    $component = Livewire::test($form)
        ->set('organization_id', $this->customer->id)
        ->set('organization_name', $this->customer->name)
        ->set('currency', 'JPY');

    savePrecisionLines($component, $lines)->assertHasErrors('products.0.unit_price');

    if ($field) {
        $lines->set("products.0.$field", $value)->assertHasErrors('products.0.unit_price');
    }

    savePrecisionLines($component->set('currency', 'USD'), $lines->set('currency', 'USD'))->assertHasNoErrors();

    $line = $model::sole()->{$relation}()->sole();

    expect((int) $line->amount)->toBe($expected)
        ->and((int) $model::sole()->total)->toBe($expected)
        ->and(lineAmount($line))->toBeTrue();
})->with([
    'order' => [OrderCreate::class, Order::class, 'orderProducts'],
    'purchase order' => [PurchaseOrderCreate::class, PurchaseOrder::class, 'purchaseOrderLines'],
    'invoice' => [InvoiceCreate::class, Invoice::class, 'invoiceLines'],
])->with([
    'nothing else changed' => [null, null, 46225],
    'a comment typed' => ['comments', 'Zinc', 46225],
    'a quantity typed' => ['quantity', 5, 9245],
]);

test('a new tax rate moves only the tax of an unpaid invoice made from an older yen order', function () {
    $order = olderYenDocument(Order::class, 'orderProducts', 462);
    $invoice = Invoice::create(['order_id' => $order->id, 'organization_id' => $this->customer->id, 'currency' => 'JPY', 'subtotal' => 450, 'tax' => 0, 'total' => 450]);
    $invoice->invoiceLines()->create([
        'order_product_id' => $order->orderProducts()->sole()->id, 'product_id' => $this->product->id, 'quantity' => 25,
        'price' => 18.49, 'amount' => 450, 'tax_amount' => 0, 'tax_rate' => 0, 'currency' => 'JPY',
    ]);
    $this->product->update(['tax_rate' => 10]);

    $lines = Livewire::test(ModelProducts::class, ['model' => $invoice->fresh(), 'currency' => 'JPY', 'creating' => 'Invoice', 'from' => null])
        ->assertSet('products.0.amount', 450)
        ->assertSet('products.0.tax_amount', 45);

    savePrecisionLines(Livewire::test(InvoiceEdit::class, ['invoice' => $invoice->fresh()])->set('terms', 'Net 30'), $lines)->assertHasNoErrors();

    expect((int) $invoice->fresh()->getRawOriginal('subtotal'))->toBe(45000)
        ->and((int) $invoice->fresh()->getRawOriginal('total'))->toBe(49500);
});

test('the form of an invoice made from an older yen order shows the total it saves', function () {
    // Two lines saved to the cent by 2.7.8.
    $order = olderYenDocument(Order::class, 'orderProducts', 462.25);
    $order->orderProducts()->create([
        'product_id' => Product::create(['name' => 'Nut'])->id, 'quantity' => 25, 'price' => 18.49,
        'amount' => 462.25, 'tax_amount' => 0, 'tax_rate' => 0, 'currency' => 'JPY',
    ]);

    $lines = Livewire::test(ModelProducts::class, ['model' => $order->fresh(), 'currency' => 'JPY', 'creating' => 'Invoice', 'from' => 'Order'])
        ->assertSet('total', 900.0);

    savePrecisionLines(Livewire::test(InvoiceCreate::class, ['fromModelType' => 'order', 'fromModelId' => $order->id]), $lines)->assertHasNoErrors();

    expect((int) Invoice::sole()->total)->toBe(90000);
});

/**
 * A yen form with 10% tax: a ¥5 line, and one at 18.49 that is refused. The
 * quantity typed on the first meanwhile makes it 14.50, to the cent.
 */
function yenFormWithRefusedPrice(string $creating)
{
    // The rate of every product, new ones included.
    TaxRate::create(['name' => 'Tax', 'rate' => 10, 'default' => 1]);
    test()->product->update(['tax_rate' => 10]);

    return Livewire::test(ModelProducts::class, ['currency' => 'JPY', 'creating' => $creating, 'from' => null])
        ->call('add')
        ->set('products.0.id', test()->product->id)
        ->set('products.0.unit_price', '5')
        ->set('products.1.id', Product::create(['name' => 'Nut'])->id)
        ->set('products.1.unit_price', '18.49')
        ->set('products.0.quantity', 2.9)
        ->assertHasErrors('products.1.unit_price');
}

test('once the refused price is gone the form shows the whole yen it will save', function (string $creating, string $fix, int $total) {
    $lines = yenFormWithRefusedPrice($creating);
    $nut = Product::where('name', 'Nut')->sole();
    // Priced in dollars, the install's currency, which the yen form falls back to.
    $nut->productPrices()->create(['currency' => 'USD', 'unit_price' => 18]);

    match ($fix) {
        'correct' => $lines->set('products.1.unit_price', '18'),
        'remove' => $lines->call('remove', 1),
        'pick again' => $lines->set('products.1.id', $nut->id),
    };

    $lines->assertHasNoErrors()
        ->assertSet('products.0.amount', 15)
        ->assertSet('products.0.tax_amount', 2)
        ->assertSet('total', (float) $total);

    // Save prepares the rows again, and comes to the same.
    $lines->call('prepareForSave', $lines->get('products'))
        ->assertSet('products.0.amount', 15)
        ->assertSet('total', (float) $total);
})->with(['Quote', 'Order', 'Invoice', 'PurchaseOrder'])->with([
    'corrected' => ['correct', 37],
    'removed' => ['remove', 17],
    'its product picked again' => ['pick again', 37],
]);

test('a product picked in place of the refused price as it saves leaves no fraction of a yen', function (string $form, string $model, string $relation) {
    $lines = yenFormWithRefusedPrice(class_basename($model));
    $washer = Product::create(['name' => 'Washer']);
    $washer->productPrices()->create(['currency' => 'USD', 'unit_price' => 20]);

    // The pick reaches the server in the rows Save captured.
    $rows = $lines->get('products');
    $rows[1]['id'] = $washer->id;
    $lines->call('prepareForSave', $rows);

    Livewire::test($form)
        ->set('organization_id', $this->customer->id)
        ->set('organization_name', $this->customer->name)
        ->set('currency', 'JPY')
        ->call('saveWithProducts', ['products' => $lines->get('products')])
        ->assertHasNoErrors();

    $saved = $model::sole();

    expect($saved->{$relation}()->orderBy('id')->get()->map(fn ($line) => [(int) $line->amount, (int) $line->tax_amount])->all())
        ->toBe([[1500, 200], [2000, 200]])
        ->and((int) $saved->subtotal)->toBe(3500)
        ->and((int) $saved->total)->toBe(3900)
        ->and($lines->get('total'))->toBe(39.0);
})->with([
    'order' => [OrderCreate::class, Order::class, 'orderProducts'],
    'purchase order' => [PurchaseOrderCreate::class, PurchaseOrder::class, 'purchaseOrderLines'],
    'invoice' => [InvoiceCreate::class, Invoice::class, 'invoiceLines'],
]);

test('a dollar document changed to yen and back keeps the cents of the lines left alone', function (string $form, string $model, string $relation, string $edit) {
    $nut = Product::create(['name' => 'Nut']);
    $lines = Livewire::test(PrecisionModelProducts::class, ['currency' => 'USD', 'creating' => class_basename($model), 'from' => null])
        ->call('add')->call('add')
        ->set('products.0.id', $this->product->id)->set('products.0.unit_price', '18')->set('products.0.quantity', 2.9)
        ->set('products.1.id', $nut->id)->set('products.1.unit_price', '5')
        ->set('products.2.id', $nut->id)->set('products.2.unit_price', '1')
        ->assertSet('products.0.amount', 52.2)
        ->set('currency', 'JPY')
        ->assertHasNoErrors();

    match ($edit) {
        'comment' => $lines->set('products.1.comments', 'Zinc'),
        'quantity' => $lines->set('products.1.quantity', 2),
        'remove' => $lines->call('remove', 2),
        'price refused, then corrected' => $lines->set('products.1.unit_price', '5.49')->assertHasErrors('products.1.unit_price')->set('products.1.unit_price', '5'),
        'price refused, then removed' => $lines->set('products.2.unit_price', '5.49')->assertHasErrors('products.2.unit_price')->call('remove', 2),
    };

    $lines->assertHasNoErrors()->assertSet('products.0.amount', 52.2)->set('currency', 'USD');

    savePrecisionLines(
        Livewire::test($form)->set('organization_id', $this->customer->id)->set('organization_name', $this->customer->name),
        $lines
    )->assertHasNoErrors();

    $saved = $model::sole();

    expect((int) $saved->{$relation}()->orderBy('id')->first()->amount)->toBe(5220)
        ->and((int) $saved->subtotal)->toBe((int) $saved->{$relation}()->sum('amount'))
        ->and($saved->{$relation}()->get()->every(fn ($line) => lineAmount($line)))->toBeTrue();
})->with([
    'order' => [OrderCreate::class, Order::class, 'orderProducts'],
    'purchase order' => [PurchaseOrderCreate::class, PurchaseOrder::class, 'purchaseOrderLines'],
    'invoice' => [InvoiceCreate::class, Invoice::class, 'invoiceLines'],
])->with(['comment', 'quantity', 'remove', 'price refused, then corrected', 'price refused, then removed']);

test('a quote made from a deal opens at whole yen prices', function () {
    $deal = Deal::create(['title' => 'Deal', 'currency' => 'JPY']);
    $deal->dealProducts()->create(['product_id' => $this->product->id, 'quantity' => 25, 'price' => 18.49, 'amount' => 462.25, 'currency' => 'JPY']);

    Livewire::test(ModelProducts::class, ['model' => $deal->fresh(), 'currency' => 'JPY', 'creating' => 'Quote', 'from' => null])
        ->assertHasNoErrors()
        ->assertSet('products.0.unit_price', 18)
        ->assertSet('products.0.amount', 450)
        ->assertSet('total', 450.0);
});

/*
 * Issue #179: amounts are stored to 2 decimals, so a third decimal of a dinar
 * is refused rather than rounded away.
 */

dataset('priced forms', [
    'quote' => [QuoteCreate::class, Quote::class, 'quoteProducts'],
    'order' => [OrderCreate::class, Order::class, 'orderProducts'],
    'invoice' => [InvoiceCreate::class, Invoice::class, 'invoiceLines'],
    'purchase order' => [PurchaseOrderCreate::class, PurchaseOrder::class, 'purchaseOrderLines'],
]);

function precisionForm(string $form, string $currency)
{
    $component = Livewire::test($form)
        ->set('organization_id', test()->customer->id)
        ->set('organization_name', test()->customer->name)
        ->set('currency', $currency);

    return $form === QuoteCreate::class ? $component->set('title', 'Precision quote') : $component;
}

test('each form refuses a third decimal of a dinar and takes two', function (string $form, string $model, string $relation) {
    $this->product->update(['tax_rate' => 10]);

    $lines = Livewire::test(ModelProducts::class, ['currency' => 'KWD', 'creating' => class_basename($model), 'from' => null])
        ->set('products.0.id', $this->product->id)
        ->set('products.0.quantity', 10)
        ->set('products.0.unit_price', '3.456')
        ->assertHasErrors('products.0.unit_price')
        ->assertSee('KWD amounts can have at most 2 decimal places')
        // Still there to be corrected.
        ->assertSet('products.0.unit_price', '3.456');

    $component = precisionForm($form, 'KWD');

    savePrecisionLines($component, $lines)->assertHasErrors('products.0.unit_price');

    expect($model::count())->toBe(0);

    savePrecisionLines($component, $lines->set('products.0.unit_price', '3.450')->assertHasNoErrors())->assertHasNoErrors();

    $document = $model::sole();
    $line = $document->{$relation}()->sole();

    expect((int) $line->price)->toBe(345)
        ->and((int) $line->amount)->toBe(3450)
        ->and((int) $line->tax_amount)->toBe(345)
        ->and((int) $document->total)->toBe(3795)
        ->and(lineAmount($line))->toBeTrue();

    Livewire::test(ModelProducts::class, ['model' => $document->fresh(), 'currency' => 'KWD', 'creating' => class_basename($model), 'from' => null])
        ->assertHasNoErrors()
        ->assertSet('products.0.unit_price', 3.45)
        ->assertSet('products.0.amount', 34.5)
        ->assertSet('total', 37.95);
})->with('priced forms');

test('a dollar price is still rounded to the cent, not refused', function (string $form, string $model, string $relation) {
    $lines = Livewire::test(ModelProducts::class, ['currency' => 'USD', 'creating' => class_basename($model), 'from' => null])
        ->set('products.0.id', $this->product->id)
        ->set('products.0.quantity', 10)
        ->set('products.0.unit_price', '3.456')
        ->assertHasNoErrors();

    savePrecisionLines(precisionForm($form, 'USD'), $lines)->assertHasNoErrors();

    expect((int) $model::sole()->{$relation}()->sole()->price)->toBe(346)
        ->and((int) $model::sole()->total)->toBe(3460);
})->with('priced forms');

test('a dinar price changed to dollars is held as the field shows it', function () {
    Livewire::test(PrecisionModelProducts::class, ['currency' => 'KWD', 'creating' => 'Order', 'from' => null])
        ->set('products.0.id', $this->product->id)
        ->set('products.0.quantity', 10)
        ->set('products.0.unit_price', '3.456')
        ->assertHasErrors('products.0.unit_price')
        ->set('currency', 'USD')
        ->assertHasNoErrors()
        ->assertSet('products.0.unit_price', 3.46)
        ->assertSet('products.0.amount', 34.6);
});

// round(1.005, 2) is 1.01 from PHP 8.4, and round(1.005 * 100) is 100: with the
// price cut one way and the amount worked out the other, the quote could not
// be accepted.
test('a dinar price changed to dollars and saved agrees with its amount', function (string $form, string $model, string $relation, string $price) {
    $lines = Livewire::test(PrecisionModelProducts::class, ['currency' => 'KWD', 'creating' => class_basename($model), 'from' => null])
        ->set('products.0.id', $this->product->id)
        ->set('products.0.quantity', 10)
        ->set('products.0.unit_price', $price)
        ->assertHasErrors('products.0.unit_price')
        ->set('currency', 'USD')
        ->assertHasNoErrors();

    $row = $lines->get('products.0');
    expect(round($row['unit_price'] * 10, 2))->toBe((float) $row['amount']);

    savePrecisionLines(precisionForm($form, 'USD'), $lines)->assertHasNoErrors();

    $document = $model::sole();
    $line = $document->{$relation}()->sole();

    expect((int) $line->amount)->toBe((int) $line->price * 10)
        ->and((int) $document->subtotal)->toBe((int) $line->amount)
        ->and((int) $document->total)->toBe((int) $line->amount)
        ->and(lineAmount($line))->toBeTrue();

    // These two checks only read the lines of a quote or an order.
    if (in_array($model, [Quote::class, Order::class], true)) {
        expect(subTotal($document))->toBeTrue()->and(total($document))->toBeTrue();
    }
})->with('priced forms')->with(['1.005', '2.135', '3.456']);

test('the price input takes a third decimal only in a currency that has one', function (string $currency, int $decimals) {
    Livewire::test(PrecisionModelProducts::class, ['currency' => $currency === 'KWD' ? 'USD' : 'KWD', 'creating' => 'Order', 'from' => null])
        ->set('currency', $currency)
        ->assertSeeHtml('data-decimals="'.$decimals.'"')
        ->assertDontSeeHtml('data-decimals="'.($decimals === 3 ? 2 : 3).'"');
})->with([['KWD', 3], ['USD', 2], ['JPY', 2]]);
