<?php

/*
 * Issue #179 over the API: a product or variation price is stored to 2
 * decimals, so a third decimal of a dinar is refused. The currency checked has
 * to be the one the price is saved in, whichever way that is decided.
 */

use VentureDrake\LaravelCrm\Models\Product;
use VentureDrake\LaravelCrm\Tests\Stubs\User;

beforeEach(function () {
    $user = User::create([
        'name' => 'Product Price API User',
        'email' => 'product-price-api-'.uniqid().'@example.com',
        'password' => bcrypt('secret-password'),
        'crm_access' => true,
    ]);

    $this->withHeaders([
        'Authorization' => 'Bearer '.$user->createToken('product-price-api-test')->plainTextToken,
        'Accept' => 'application/json',
    ]);

    app('laravel-crm.settings')->set('currency', 'USD');
});

function productPricedIn(?string $currency): Product
{
    $product = Product::create(['name' => 'Widget']);

    if ($currency) {
        $product->productPrices()->create(['unit_price' => 10, 'currency' => $currency]);
    }

    return $product->refresh();
}

test('POST /products refuses a third decimal of a dinar and takes two', function () {
    $this->postJson('/crm/api/v2/products', ['name' => 'Widget', 'unit_price' => 3.456, 'currency' => 'KWD'])
        ->assertStatus(422)
        ->assertJsonValidationErrors(['unit_price' => 'KWD amounts can have at most 2 decimal places']);

    expect(Product::count())->toBe(0);

    $this->postJson('/crm/api/v2/products', ['name' => 'Widget', 'unit_price' => 3.45, 'currency' => 'KWD'])->assertCreated();

    expect((int) Product::sole()->getPrimaryPrice()->getRawOriginal('unit_price'))->toBe(345);
});

test('POST /products still rounds other currencies, and takes a fraction of a yen', function (array $currency) {
    $this->postJson('/crm/api/v2/products', ['name' => 'Widget', 'unit_price' => 18.499] + $currency)->assertCreated();

    expect((int) Product::sole()->getPrimaryPrice()->getRawOriginal('unit_price'))->toBe(1850);
})->with([
    'dollars' => [['currency' => 'USD']],
    'dollars, by default' => [[]],
    'yen' => [['currency' => 'JPY']],
]);

test('PUT /products checks the price in the currency it is saved in', function (?string $priced, array $currency, bool $refused) {
    $product = productPricedIn($priced);

    $response = $this->putJson("/crm/api/v2/products/{$product->external_id}", ['unit_price' => 3.456] + $currency);

    $refused
        ? $response->assertStatus(422)->assertJsonValidationErrors('unit_price')
        : $response->assertOk();

    expect((int) $product->fresh()->getPrimaryPrice()?->getRawOriginal('unit_price'))
        ->toBe($refused ? ($priced ? 1000 : 0) : 346);
})->with([
    'a dinar product' => ['KWD', [], true],
    'a dinar product, dollars sent' => ['KWD', ['currency' => 'USD'], true],
    'a dollar product, dinar sent' => ['USD', ['currency' => 'KWD'], false],
    'no price yet, dinar sent' => [null, ['currency' => 'KWD'], true],
    'no price yet, dollars by default' => [null, [], false],
]);

test('a variation price is checked in the currency it is saved in', function (?string $priced, string $setting, array $currency, bool $refused) {
    app('laravel-crm.settings')->set('currency', $setting);

    $product = productPricedIn($priced);
    $variation = $product->productVariations()->create(['name' => 'Small', 'order' => 1])->refresh();
    $url = "/crm/api/v2/products/{$product->external_id}/variations";

    $post = $this->postJson($url, ['name' => 'Large', 'unit_price' => 3.456] + $currency);
    $put = $this->putJson("$url/{$variation->external_id}", ['unit_price' => 3.456] + $currency);

    if ($refused) {
        $post->assertStatus(422)->assertJsonValidationErrors(['unit_price' => 'KWD amounts can have at most 2 decimal places']);
        $put->assertStatus(422)->assertJsonValidationErrors('unit_price');

        expect($product->productVariations()->count())->toBe(1)
            ->and($variation->productPrices()->count())->toBe(0);

        $this->putJson("$url/{$variation->external_id}", ['unit_price' => 3.45] + $currency)->assertOk();

        expect((int) $variation->productPrices()->sole()->getRawOriginal('unit_price'))->toBe(345)
            ->and($variation->productPrices()->sole()->currency)->toBe('KWD');
    } else {
        $post->assertCreated();
        $put->assertOk();

        expect((int) $variation->productPrices()->sole()->getRawOriginal('unit_price'))->toBe(346);
    }
})->with([
    'the currency sent' => ['USD', 'USD', ['currency' => 'KWD'], true],
    'the currency of the product' => ['KWD', 'USD', [], true],
    'the CRM currency' => [null, 'KWD', [], true],
    'dollars sent for a dinar product' => ['KWD', 'KWD', ['currency' => 'USD'], false],
    'a dollar product' => ['USD', 'USD', [], false],
]);

test('a malformed currency is a 422 on the currency, not an error', function () {
    $product = productPricedIn(null);

    $this->postJson('/crm/api/v2/products', ['name' => 'Widget', 'unit_price' => 3.456, 'currency' => ['KWD']])
        ->assertStatus(422)->assertJsonValidationErrors('currency')->assertJsonMissingValidationErrors('unit_price');

    $this->postJson("/crm/api/v2/products/{$product->external_id}/variations", ['name' => 'Large', 'unit_price' => 3.456, 'currency' => ['KWD']])
        ->assertStatus(422)->assertJsonValidationErrors('currency')->assertJsonMissingValidationErrors('unit_price');
});
