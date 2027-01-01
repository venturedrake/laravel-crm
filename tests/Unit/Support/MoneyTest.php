<?php

use VentureDrake\LaravelCrm\Support\Money;

test('money converts plain numeric values', function () {
    expect(Money::toFloat(12.5))->toBe(12.5);
    expect(Money::toFloat(12))->toBe(12.0);
    expect(Money::toFloat('12.50'))->toBe(12.5);
    expect(Money::toFloat('-4.25'))->toBe(-4.25);
});

test('money converts formatted values from the money mask', function () {
    expect(Money::toFloat('1,234.56'))->toBe(1234.56);
    expect(Money::toFloat('$1,234.56'))->toBe(1234.56);
    expect(Money::toFloat('1 234.56'))->toBe(1234.56);
});

test('money treats empty and unparseable values as zero', function () {
    expect(Money::toFloat(null))->toBe(0.0);
    expect(Money::toFloat(''))->toBe(0.0);
    expect(Money::toFloat('abc'))->toBe(0.0);
});

test('money converts to integer cents', function () {
    expect(Money::toInteger('1,234.56'))->toBe(123456);
    expect(Money::toInteger('$1,234.56'))->toBe(123456);
    expect(Money::toInteger(99.99))->toBe(9999);
    expect(Money::toInteger(0))->toBe(0);
});

test('money returns null for empty values', function () {
    expect(Money::toInteger(null))->toBeNull();
    expect(Money::toInteger(''))->toBeNull();
});

/*
 * Amounts are stored x 100 in every currency, but money() reads an integer
 * in the currency's ISO minor units - so 22000 (220) showed as ¥22,000 in
 * JPY and KWD 22.000 in KWD. See issue #171.
 */

test('money knows how many decimals a currency has', function () {
    expect(Money::decimals('JPY'))->toBe(0)
        ->and(Money::decimals('jpy'))->toBe(0)
        ->and(Money::decimals('USD'))->toBe(2)
        ->and(Money::decimals('KWD'))->toBe(3)
        ->and(Money::decimals('XYZ'))->toBe(2)
        ->and(Money::decimals(''))->toBe(2);
});

test('money rescales a stored amount to the currency minor units', function () {
    expect(Money::storedToMinor(22000, 'JPY'))->toBe(220)
        ->and(Money::storedToMinor(22000, 'USD'))->toBe(22000)
        ->and(Money::storedToMinor(22000, 'KWD'))->toBe(220000)
        ->and(Money::storedToMinor(22049, 'JPY'))->toBe(220)
        ->and(Money::storedToMinor(22050, 'JPY'))->toBe(221)
        ->and(Money::storedToMinor(-22050, 'JPY'))->toBe(-221);
});

test('money formats a stored amount in any currency', function () {
    expect((string) Money::format(22000, 'JPY'))->toBe('¥220')
        ->and((string) Money::format(22000, 'USD'))->toBe('$220.00')
        ->and((string) Money::format(22000, 'KWD'))->toContain('220.000')
        ->and((string) Money::format(null, 'USD'))->toBe('$0.00')
        ->and((string) Money::format('22000', 'JPY'))->toBe('¥220');
});

test('the crm_money helper formats a stored amount', function () {
    expect((string) crm_money(22000, 'JPY'))->toBe('¥220')
        ->and((string) crm_money(22000, 'USD'))->toBe('$220.00')
        ->and(crm_money(22000, 'KWD')->getAmount())->toBe('220000');
});

test('money rounds an entered amount to what the currency can hold', function () {
    expect(Money::toInteger('100.5', 'JPY'))->toBe(10100)
        ->and(Money::toInteger('100.4', 'JPY'))->toBe(10000)
        ->and(Money::toInteger('1,234.56', 'USD'))->toBe(123456)
        ->and(Money::toInteger('100.5', 'KWD'))->toBe(10050)
        ->and(Money::toInteger(null, 'JPY'))->toBeNull();
});

test('money rounds a stored amount to the currency step', function () {
    expect(Money::storedStep('JPY'))->toBe(100)
        ->and(Money::storedStep('USD'))->toBe(1)
        ->and(Money::storedStep('KWD'))->toBe(1)
        ->and(Money::roundStored(2050, 'JPY'))->toBe(2100)
        ->and(Money::roundStored(2049, 'JPY'))->toBe(2000)
        ->and(Money::roundStored(2049, 'USD'))->toBe(2049);
});

test('money knows whether a currency can hold an amount', function ($value, ?string $currency, bool $fits) {
    expect(Money::fitsCurrency($value, $currency))->toBe($fits);
})->with([
    'a fraction of a yen' => [18.49, 'JPY', false],
    'a fraction of a yen, masked' => ['1,234.50', 'JPY', false],
    'whole yen' => ['18.00', 'JPY', true],
    'lower case code' => ['18.49', 'jpy', false],
    'cents' => ['18.49', 'USD', true],
    'thousandths, which cannot be stored' => ['18.495', 'KWD', false],
    'thousandths, masked' => ['1,234.567', 'KWD', false],
    'thousandths, lower case code' => [3.456, 'kwd', false],
    'thousandths of another dinar' => ['3.456', 'BHD', false],
    'thousandths, negative' => ['-3.456', 'KWD', false],
    'a zero third decimal' => ['3.450', 'KWD', true],
    'a zero third decimal, masked' => ['1,234.500', 'KWD', true],
    'float noise' => [0.1 + 0.2, 'KWD', true],
    'two decimals of a dinar' => [3.45, 'KWD', true],
    'thousandths of a dollar, rounded' => ['18.495', 'USD', true],
    'too large to store, in dinar' => [1e30, 'KWD', true],
    'infinite, in dinar' => [INF, 'KWD', true],
    'blank dinar' => ['', 'KWD', true],
    'unknown currency' => ['18.49', 'XYZ', true],
    'no currency' => ['18.49', null, true],
    'blank currency' => ['18.49', '', true],
    'blank' => ['', 'JPY', true],
    'null' => [null, 'JPY', true],
    'too large to store' => [1e30, 'JPY', true],
    'too large to store, negative' => [-1e30, 'JPY', true],
    'too large to store, in dollars' => [1e30, 'USD', true],
    'infinite' => [INF, 'JPY', true],
]);

test('money knows whether two codes are the same currency', function (?string $a, ?string $b, bool $same) {
    expect(Money::sameCurrency($a, $b))->toBe($same);
})->with([
    'the same' => ['JPY', 'JPY', true],
    'in another case' => ['jpy', 'JPY', true],
    'different' => ['USD', 'JPY', false],
    'one not recorded' => [null, 'JPY', true],
    'one blank' => ['JPY', '', true],
]);

/*
 * Issue #179: a third decimal of a dinar cannot be stored, so it has to stay
 * in the field to be refused.
 */

test('a money input takes the decimals of its currency, and never fewer than 2', function (?string $currency, int $decimals) {
    expect(Money::inputDecimals($currency))->toBe($decimals);
})->with([
    ['KWD', 3], ['bhd', 3], ['OMR', 3], ['USD', 2], ['JPY', 2], ['XYZ', 2], [null, 2], ['', 2],
]);

test('a price cut to 2 decimals is the price that is stored', function () {
    $differ = array_filter(range(0, 99999), function (int $thousandths) {
        $price = sprintf('%d.%03d', intdiv($thousandths, 1000), $thousandths % 1000);

        return Money::toInteger(Money::withoutExcessDecimals($price, 'USD')) !== Money::toInteger($price);
    });

    expect($differ)->toBe([]);
});

test('a price is cut to 2 decimals only in a currency that has no more', function ($value, ?string $currency, $expected) {
    expect(Money::withoutExcessDecimals($value, $currency))->toBe($expected);
})->with([
    'dinar to dollars' => ['3.456', 'USD', 3.46],
    'dinar to yen' => ['3.456', 'JPY', 3.46],
    'masked' => ['1,234.567', 'USD', 1234.57],
    // As toInteger() stores it: round(1.005, 2) is 1.01 from PHP 8.4.
    'a half cent, as it is stored' => ['1.005', 'USD', 1.0],
    'whole dollars, still a float' => ['12.001', 'USD', 12.0],
    'too large to be stored' => [1.0e30, 'USD', 1.0e30],
    'no currency' => ['3.456', null, 3.46],
    'still in dinar' => ['3.456', 'KWD', '3.456'],
    'two decimals, as typed' => ['1,234.50', 'USD', '1,234.50'],
    'a zero third decimal, as typed' => ['3.450', 'USD', '3.450'],
    'a number' => [18.49, 'JPY', 18.49],
    'blank' => ['', 'USD', ''],
    'null' => [null, 'USD', null],
    'not a number' => ['abc', 'USD', 'abc'],
    'not a price at all' => [['3.456'], 'USD', ['3.456']],
]);
