<?php

use VentureDrake\LaravelCrm\Support\LineAmount;

test('a line exactly on the half cent rounds up', function () {
    // 33333 x 2.5 is exactly 83332.5 cents. Multiplying float dollars gave
    // 833.3249999... and rounded down to 833.32.
    expect(LineAmount::amountCents(33333, 2.5))->toBe(83333);
});

test('a fractional quantity rounds half up to the cent', function () {
    expect(LineAmount::amountCents(999, 3.5))->toBe(3497)
        ->and(LineAmount::amountCents(999, 0.5))->toBe(500);
});

test('it reads the string shapes a quantity arrives in', function () {
    expect(LineAmount::amountCents(1000, '3.500'))->toBe(3500)
        ->and(LineAmount::amountCents(1000, null))->toBe(0)
        ->and(LineAmount::amountCents(1000, 0))->toBe(0);
});

test('tax rounds to the cent', function () {
    expect(LineAmount::taxCents(83333, 10))->toBe(8333)
        ->and(LineAmount::taxCents(3497, 10))->toBe(350)
        ->and(LineAmount::taxCents(1000, 0))->toBe(0)
        ->and(LineAmount::taxCents(1001, 12.5))->toBe(125);
});

test('the form helper takes masked dollar prices', function () {
    expect(LineAmount::forForm('333.33', 2.5, 10))->toBe(['amount' => 83333, 'tax' => 8333])
        ->and(LineAmount::forForm('1,200.00', 4, 10))->toBe(['amount' => 480000, 'tax' => 48000])
        ->and(LineAmount::forForm(null, 4, null))->toBe(['amount' => 0, 'tax' => 0]);
});

test('a zero-decimal currency rounds tax to a whole unit', function () {
    // ¥205 at 10% is ¥20.5 of tax, which yen cannot hold.
    expect(LineAmount::taxCents(20500, 10, 'JPY'))->toBe(2100)
        ->and(LineAmount::taxCents(20500, 10))->toBe(2050)
        ->and(LineAmount::taxCents(20500, 10, 'USD'))->toBe(2050);
});

test('a zero-decimal currency rounds a line amount to a whole unit', function () {
    // ¥205 x 1.5 is ¥307.5.
    expect(LineAmount::amountCents(20500, 1.5, 'JPY'))->toBe(30800)
        ->and(LineAmount::amountCents(20500, 1.5, 'USD'))->toBe(30750)
        // Rounded to the yen in one step: 307.495 is not pushed up to a
        // half yen by rounding to the cent first.
        ->and(LineAmount::amountCents(30749.5, 1, 'JPY'))->toBe(30700);
});

test('the form helper rounds a zero-decimal price and line', function () {
    expect(LineAmount::forForm('100.5', 2, 10, 'JPY'))->toBe(['amount' => 20200, 'tax' => 2000])
        ->and(LineAmount::forForm('205', 1, 10, 'JPY'))->toBe(['amount' => 20500, 'tax' => 2100])
        ->and(LineAmount::forForm('333.33', 2.5, 10, 'USD'))->toBe(['amount' => 83333, 'tax' => 8333]);
});
