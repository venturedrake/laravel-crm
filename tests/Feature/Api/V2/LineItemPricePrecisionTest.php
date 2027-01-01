<?php

/*
 * Issue #177 over the API: a `unit_price` the document currency cannot hold
 * is refused, so a yen quote cannot be stored at 18.49 a unit.
 */

use VentureDrake\LaravelCrm\Models\Invoice;
use VentureDrake\LaravelCrm\Models\Order;
use VentureDrake\LaravelCrm\Models\Product;
use VentureDrake\LaravelCrm\Models\Quote;
use VentureDrake\LaravelCrm\Tests\Stubs\User;

use function VentureDrake\LaravelCrm\Http\Helpers\CheckAmount\subTotal;
use function VentureDrake\LaravelCrm\Http\Helpers\CheckAmount\total;

beforeEach(function () {
    $user = User::create([
        'name' => 'Price API User',
        'email' => 'price-api-'.uniqid().'@example.com',
        'password' => bcrypt('secret-password'),
        'crm_access' => true,
    ]);

    $this->withHeaders([
        'Authorization' => 'Bearer '.$user->createToken('price-api-test')->plainTextToken,
        'Accept' => 'application/json',
    ]);

    $this->product = Product::create(['name' => 'Bolt'])->refresh();
});

function pricePayload($unitPrice, $amount, array $attributes = []): array
{
    return $attributes + ['line_items' => [[
        'product_id' => test()->product->external_id, 'quantity' => 25, 'unit_price' => $unitPrice, 'amount' => $amount,
    ]]];
}

dataset('priced resources', [
    'quotes' => ['quotes', Quote::class, 'quoteProducts', ['title' => 'Price quote']],
    'orders' => ['orders', Order::class, 'orderProducts', []],
    'invoices' => ['invoices', Invoice::class, 'invoiceLines', []],
]);

test('POST refuses a fraction of a yen', function (string $resource, string $model, string $relation, array $attributes) {
    $this->postJson("/crm/api/v2/$resource", pricePayload(18.49, 450, $attributes + ['currency' => 'JPY']))
        ->assertStatus(422)
        ->assertJsonValidationErrors(['line_items.0.unit_price' => 'JPY has no decimals']);

    expect($model::count())->toBe(0);

    $this->postJson("/crm/api/v2/$resource", pricePayload(18, 450, $attributes + ['currency' => 'JPY']))->assertCreated();

    expect((int) $model::sole()->{$relation}()->sole()->price)->toBe(1800);
})->with('priced resources');

test('PUT refuses a fraction of a yen, with the currency sent or left to the record', function (string $resource, string $model, string $relation, array $attributes) {
    $id = $this->postJson("/crm/api/v2/$resource", pricePayload(18, 450, $attributes + ['currency' => 'JPY']))->json('data.id');

    foreach ([[], ['currency' => 'JPY']] as $currency) {
        $this->putJson("/crm/api/v2/$resource/$id", pricePayload(18.49, 450, $currency))
            ->assertStatus(422)
            ->assertJsonValidationErrors('line_items.0.unit_price');
    }

    expect((int) $model::sole()->{$relation}()->sole()->price)->toBe(1800);

    // Moved to dollars in the same request, the price is one it can hold.
    $this->putJson("/crm/api/v2/$resource/$id", pricePayload(18.49, 462.25, ['currency' => 'USD']))->assertOk();

    expect((int) $model::sole()->{$relation}()->sole()->price)->toBe(1849);
})->with('priced resources');

test('a third decimal of a dinar is refused, with the currency sent or left to the record', function (string $resource, string $model, string $relation, array $attributes) {
    $this->postJson("/crm/api/v2/$resource", pricePayload(3.456, 86.4, $attributes + ['currency' => 'KWD']))
        ->assertStatus(422)
        ->assertJsonValidationErrors(['line_items.0.unit_price' => 'KWD amounts can have at most 2 decimal places']);

    expect($model::count())->toBe(0);

    $id = $this->postJson("/crm/api/v2/$resource", pricePayload(3.45, 86.25, $attributes + ['currency' => 'KWD']))->assertCreated()->json('data.id');

    foreach ([[], ['currency' => 'KWD']] as $currency) {
        $this->putJson("/crm/api/v2/$resource/$id", pricePayload(3.456, 86.4, $currency))
            ->assertStatus(422)
            ->assertJsonValidationErrors('line_items.0.unit_price');
    }

    expect((int) $model::sole()->{$relation}()->sole()->price)->toBe(345);
})->with('priced resources');

test('a dollar price with a third decimal is still rounded to the cent', function (string $resource, string $model, string $relation, array $attributes) {
    $this->postJson("/crm/api/v2/$resource", pricePayload(18.499, 462.5, $attributes + ['currency' => 'USD']))->assertCreated();

    expect((int) $model::sole()->{$relation}()->sole()->price)->toBe(1850);
})->with('priced resources');

test('a dollar price with cents is still accepted, and dollars are the default', function (string $resource, string $model, string $relation, array $attributes) {
    foreach ([['currency' => 'USD'], []] as $currency) {
        $id = $this->postJson("/crm/api/v2/$resource", pricePayload(18.49, 462.25, $attributes + $currency))->assertCreated()->json('data.id');

        $this->putJson("/crm/api/v2/$resource/$id", pricePayload(18.51, 462.75))->assertOk();
    }
})->with('priced resources');

test('a malformed currency or price is a 422, not an error', function (string $resource, string $model, string $relation, array $attributes) {
    $this->postJson("/crm/api/v2/$resource", pricePayload(18.49, 450, $attributes + ['currency' => ['JPY']]))
        ->assertStatus(422)->assertJsonValidationErrors('currency');

    $this->postJson("/crm/api/v2/$resource", pricePayload(['18.49'], 450, $attributes + ['currency' => 'JPY']))
        ->assertStatus(422)->assertJsonValidationErrors('line_items.0.unit_price');
})->with('priced resources');

test('a price too large to store is a 422 where another rule refuses it, not an error', function (string $resource, string $model, string $relation, array $attributes, string $currency) {
    $id = $this->postJson("/crm/api/v2/$resource", pricePayload(18, 450, $attributes + ['currency' => $currency]))->assertCreated()->json('data.id');

    foreach ([-1e30, '-99999999999999999999', '99999999999999999999abc'] as $price) {
        $payload = pricePayload($price, 450, $attributes + ['currency' => $currency]);

        $this->postJson("/crm/api/v2/$resource", $payload)->assertStatus(422)->assertJsonValidationErrors('line_items.0.unit_price');
        $this->putJson("/crm/api/v2/$resource/$id", $payload)->assertStatus(422)->assertJsonValidationErrors('line_items.0.unit_price');
    }

    // The price itself passes here; the product is what is wrong.
    $payload = pricePayload(1e18, 450, $attributes + ['currency' => $currency]);
    $payload['line_items'][0]['product_id'] = 'missing';

    $this->postJson("/crm/api/v2/$resource", $payload)->assertStatus(422)->assertJsonValidationErrors('line_items.0.product_id');
})->with('priced resources')->with(['JPY', 'USD']);

test('PUT cannot move a paid dollar invoice to yen at the rounded price', function () {
    $id = $this->postJson('/crm/api/v2/invoices', pricePayload(18.49, 462.25, ['currency' => 'USD']))->assertCreated()->json('data.id');

    $invoice = Invoice::sole();
    $invoice->update(['amount_paid' => 100, 'amount_due' => 362.25]);

    $payload = pricePayload(18, 450, ['currency' => 'JPY']);
    $payload['line_items'][0]['id'] = $invoice->invoiceLines()->sole()->external_id;

    $this->putJson("/crm/api/v2/invoices/$id", $payload)->assertStatus(422)->assertJsonValidationErrors('line_items');

    expect($invoice->fresh()->currency)->toBe('USD')
        ->and((int) $invoice->fresh()->invoiceLines()->sole()->price)->toBe(1849);
});

test('PUT bills an unpaid invoice line of an older yen order at the price sent', function (float $price, float $amount) {
    $order = Order::create(['currency' => 'JPY']);
    $orderProduct = $order->orderProducts()->create([
        'product_id' => $this->product->id, 'quantity' => 25, 'price' => 18.49, 'amount' => 462, 'tax_amount' => 0, 'tax_rate' => 0, 'currency' => 'JPY',
    ]);
    $invoice = Invoice::create(['order_id' => $order->id, 'currency' => 'JPY', 'subtotal' => $amount, 'tax' => 0, 'total' => $amount])->fresh();
    $line = $invoice->invoiceLines()->create([
        'order_product_id' => $orderProduct->id, 'product_id' => $this->product->id, 'quantity' => 25, 'price' => $price, 'amount' => $amount, 'tax_amount' => 0, 'tax_rate' => 0, 'currency' => 'JPY',
    ])->fresh();

    $payload = pricePayload(18, 450);
    $payload['line_items'][0]['id'] = $line->external_id;

    $this->putJson("/crm/api/v2/invoices/{$invoice->external_id}", $payload)->assertOk();

    expect((int) $line->fresh()->price)->toBe(1800)
        ->and((int) $invoice->fresh()->getRawOriginal('total'))->toBe(45000)
        ->and((int) $line->fresh()->order_product_id)->toBe($orderProduct->id);
})->with([
    'as 2.7.9 billed it' => [18.49, 450],
    'corrected to 18' => [18, 450],
    'billed at the stored price' => [18.49, 462],
]);

test('PUT of an older yen quote line at the whole price and a matching amount keeps the quote sendable', function () {
    $quote = Quote::create(['title' => 'Older quote', 'currency' => 'JPY', 'subtotal' => 462, 'tax' => 0, 'total' => 462])->fresh();
    $line = $quote->quoteProducts()->create([
        'product_id' => $this->product->id, 'quantity' => 25, 'price' => 18.49, 'amount' => 462, 'tax_amount' => 0, 'tax_rate' => 0, 'currency' => 'JPY',
    ])->fresh();

    $payload = pricePayload(18, 450);
    $payload['line_items'][0]['id'] = $line->external_id;

    $this->putJson("/crm/api/v2/quotes/{$quote->external_id}", $payload)->assertOk();

    expect(subTotal($quote->fresh()))->toBeTrue()
        ->and(total($quote->fresh()))->toBeTrue();
});
