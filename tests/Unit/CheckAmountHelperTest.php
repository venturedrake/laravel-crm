<?php

use VentureDrake\LaravelCrm\Models\Quote;
use VentureDrake\LaravelCrm\Models\QuoteProduct;

use function VentureDrake\LaravelCrm\Http\Helpers\CheckAmount\lineAmount;
use function VentureDrake\LaravelCrm\Http\Helpers\CheckAmount\subTotal;
use function VentureDrake\LaravelCrm\Http\Helpers\CheckAmount\total;

test('line amount returns true when price times quantity equals amount', function () {
    $item = new stdClass;
    $item->price = 10;
    $item->quantity = 3;
    $item->amount = 30;

    expect(lineAmount($item))->toBeTrue();
});

test('line amount returns false when amount does not equal price times quantity', function () {
    $item = new stdClass;
    $item->price = 10;
    $item->quantity = 3;
    $item->amount = 25;

    expect(lineAmount($item))->toBeFalse();
});

test('line amount handles float values', function () {
    $item = new stdClass;
    $item->price = 9.99;
    $item->quantity = 2;
    $item->amount = 19.98;

    expect(lineAmount($item))->toBeTrue();
});

test('line amount returns true for zero quantities', function () {
    $item = new stdClass;
    $item->price = 100;
    $item->quantity = 0;
    $item->amount = 0;

    expect(lineAmount($item))->toBeTrue();
});

test('line amount returns false when amount is null', function () {
    $item = new stdClass;
    $item->price = 10;
    $item->quantity = 2;
    $item->amount = null;

    expect(lineAmount($item))->toBeFalse();
});

test('line amount returns false when price is null', function () {
    $item = new stdClass;
    $item->price = null;
    $item->quantity = 2;
    $item->amount = 0;

    expect(lineAmount($item))->toBeFalse();
});

test('line amount returns false when quantity is null', function () {
    $item = new stdClass;
    $item->price = 10;
    $item->quantity = null;
    $item->amount = 0;

    expect(lineAmount($item))->toBeFalse();
});

/*
 * Decimal quantities. Price is integer cents, so a fractional line computes a
 * half-cent remainder that an exact == would flag as a mismatch on every
 * show page and index.
 */

test('line amount accepts a fractional quantity within half a cent', function () {
    // $9.99 x 3.5 is 3496.5 cents; the stored amount rounds to 3497.
    $item = new stdClass;
    $item->price = 999;
    $item->quantity = 3.5;
    $item->amount = 3497;

    expect(lineAmount($item))->toBeTrue();
});

test('line amount still rejects a fractional quantity priced wrong', function () {
    $item = new stdClass;
    $item->price = 1000;
    $item->quantity = 3.5;
    $item->amount = 3000;

    expect(lineAmount($item))->toBeFalse();
});

test('line amount reads the string shape a decimal column returns', function () {
    $item = new stdClass;
    $item->price = 1000;
    $item->quantity = '3.500';
    $item->amount = 3500;

    expect(lineAmount($item))->toBeTrue();
});

test('line amount agrees with the form on a line exactly on the half cent', function () {
    // $333.33 x 2.5 is exactly 83332.5 cents, which the form now saves as 83333.
    $item = new stdClass;
    $item->price = 33333;
    $item->quantity = 2.5;
    $item->amount = 83333;

    expect(lineAmount($item))->toBeTrue();
});

test('line amount rejects the old round-down of a half-cent line', function () {
    $item = new stdClass;
    $item->price = 33333;
    $item->quantity = 2.5;
    $item->amount = 83332;

    expect(lineAmount($item))->toBeFalse();
});

test('line amount accepts a yen line rounded to a whole yen', function () {
    // ¥205 x 1.5 is ¥307.5, billed as ¥308.
    $item = new stdClass;
    $item->price = 20500;
    $item->quantity = 1.5;
    $item->amount = 30800;
    $item->currency = 'JPY';

    expect(lineAmount($item))->toBeTrue();
});

test('line amount still accepts a yen line saved to the cent before rounding to the yen', function () {
    $item = new stdClass;
    $item->price = 20500;
    $item->quantity = 1.5;
    $item->amount = 30750;
    $item->currency = 'JPY';

    expect(lineAmount($item))->toBeTrue();
});

test('line amount does not round a dollar line to a whole dollar', function () {
    $item = new stdClass;
    $item->price = 20500;
    $item->quantity = 1.5;
    $item->amount = 30800;
    $item->currency = 'USD';

    expect(lineAmount($item))->toBeFalse();
});

/*
 * Issue #177: a yen line typed at 18.49 was priced at the rounded ¥18 but
 * stored at 1849, so the check expected ¥462 where the form had saved ¥450
 * and the quote could no longer be sent or accepted.
 */

dataset('fractional price lines', [
    'priced from the rounded price' => ['JPY', 45000, true],
    'priced from the price as stored' => ['JPY', 46200, true],
    'priced to the cent' => ['JPY', 46225, true],
    'a yen amount that is neither' => ['JPY', 46000, false],
    'a dollar line is never priced from a rounded price' => ['USD', 45000, false],
    'a dollar line' => ['USD', 46225, true],
]);

test('a line at 18.49 x 25 is checked against how it was priced', function (string $currency, int $amount, bool $expected) {
    $item = new stdClass;
    $item->price = 1849;
    $item->quantity = 25;
    $item->amount = $amount;
    $item->currency = $currency;

    expect(lineAmount($item))->toBe($expected);
})->with('fractional price lines');

test('a quote with a line at 18.49 x 25 is checked against how it was priced', function (string $currency, int $amount, bool $expected) {
    $quote = (new Quote)->setRawAttributes(['currency' => $currency, 'subtotal' => $amount, 'discount' => 0, 'tax' => 0, 'adjustments' => 0, 'total' => $amount]);
    $quote->setRelation('quoteProducts', $quote->newCollection([
        (new QuoteProduct)->setRawAttributes(['product_id' => 1, 'price' => 1849, 'quantity' => 25, 'amount' => $amount]),
    ]));

    expect(subTotal($quote))->toBe($expected)
        ->and(total($quote))->toBe($expected);
})->with('fractional price lines');

test('lines priced in different ways are checked one by one', function (string $currency, int $total, array $lines, bool $expected) {
    $quote = (new Quote)->setRawAttributes(['currency' => $currency, 'subtotal' => $total, 'discount' => 0, 'tax' => 0, 'adjustments' => 0, 'total' => $total]);
    $quote->setRelation('quoteProducts', $quote->newCollection(array_map(
        fn ($line) => (new QuoteProduct)->setRawAttributes(['product_id' => 1, 'price' => 1849, 'quantity' => $line[0], 'amount' => $line[1]]),
        $lines
    )));

    expect(subTotal($quote))->toBe($expected)
        ->and(total($quote))->toBe($expected);
})->with([
    'rounded and stored price' => ['JPY', 136200, [[50, 90000], [25, 46200]], true],
    'lines that do not add up' => ['JPY', 137000, [[50, 90000], [25, 46200]], false],
    'one line that is wrong' => ['JPY', 137000, [[50, 90000], [25, 47000]], false],
    'dollars from a rounded price' => ['USD', 136225, [[50, 90000], [25, 46225]], false],
]);
