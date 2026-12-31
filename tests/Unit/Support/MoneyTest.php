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
    'thousandths, kept to 2 decimals' => ['18.495', 'KWD', true],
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
