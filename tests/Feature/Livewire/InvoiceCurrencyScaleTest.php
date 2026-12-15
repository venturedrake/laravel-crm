<?php

/*
 * Issue #171: an invoice's totals changed scale in JPY and KWD.
 *
 * Every amount is stored as the amount x 100, whatever the currency, but the
 * views formatted it with money(), which reads an integer in the currency's
 * ISO minor units. A 220 invoice showed as ¥22,000 in JPY (no minor unit)
 * and KWD 22.000 in KWD (three), while the Pay drawer - which divides by
 * 100 - offered 220.
 */

use Carbon\Carbon;
use Illuminate\Http\Request;
use Livewire\Livewire;
use VentureDrake\LaravelCrm\Livewire\Invoices\InvoiceIndex;
use VentureDrake\LaravelCrm\Livewire\Invoices\InvoicePay;
use VentureDrake\LaravelCrm\Livewire\Invoices\InvoiceShow;
use VentureDrake\LaravelCrm\Models\Invoice;
use VentureDrake\LaravelCrm\Models\Product;
use VentureDrake\LaravelCrm\Models\Setting;
use VentureDrake\LaravelCrm\Models\TaxRate;
use VentureDrake\LaravelCrm\Services\InvoiceService;

beforeEach(function () {
    Carbon::setTestNow('2026-06-15 12:00:00');

    // The show page and the list's row actions mount the Send drawer, whose
    // subject reads this setting.
    Setting::query()->delete();
    app('laravel-crm.settings')->set('organization_name', 'Test Organization');
    app('laravel-crm.settings')->forgetCache();

    $this->actingAsUserWithPermissions(['view crm invoices', 'edit crm invoices']);
});

afterEach(function () {
    Carbon::setTestNow();
});

/**
 * 2 x 100 + 10% tax = 220, made the way the form makes one.
 */
function currencyScaleInvoice(string $currency, $unitPrice = 100, $quantity = 2): Invoice
{
    $tax = TaxRate::create(['name' => 'Tax', 'rate' => 10, 'default' => false]);
    $product = Product::create(['name' => 'Taxed', 'tax_rate_id' => $tax->id]);

    return app(InvoiceService::class)->create(new Request([
        'currency' => $currency,
        'issue_date' => '2026-06-01',
        'due_date' => '2026-06-30',
        'products' => [[
            'id' => $product->id,
            'quantity' => $quantity,
            'unit_price' => $unitPrice,
            'amount' => $unitPrice * $quantity,
            'comments' => null,
        ]],
    ]))->fresh();
}

dataset('currencies', [
    'JPY' => ['JPY', '¥220', '¥200', '¥20'],
    'USD' => ['USD', '$220.00', '$200.00', '$20.00'],
    'KWD' => ['KWD', '220.000', '200.000', '20.000'],
]);

test('an invoice is stored x 100 in every currency', function (string $currency) {
    $invoice = currencyScaleInvoice($currency);

    expect((int) $invoice->getRawOriginal('subtotal'))->toBe(20000)
        ->and((int) $invoice->getRawOriginal('tax'))->toBe(2000)
        ->and((int) $invoice->getRawOriginal('total'))->toBe(22000);
})->with('currencies');

test('the invoice page shows the total in the invoice currency', function (string $currency, string $total, string $subtotal, string $tax) {
    $invoice = currencyScaleInvoice($currency);

    $html = Livewire::test(InvoiceShow::class, ['invoice' => $invoice])
        ->assertOk()
        ->html();

    expect($html)->toContain($total)
        ->toContain($subtotal)
        ->toContain($tax);

    // What the issue saw: 100x too big in yen, 10x too small in dinar.
    expect($html)->not->toContain('22,000')
        ->not->toMatch('/(?<![0-9])22\.000/');
})->with('currencies');

test('the invoice list shows the total in the invoice currency', function (string $currency, string $total) {
    currencyScaleInvoice($currency);

    Livewire::test(InvoiceIndex::class)
        ->assertOk()
        ->assertSee($total);
})->with('currencies');

test('the record title shows the total in the invoice currency', function (string $currency, string $total) {
    expect(currencyScaleInvoice($currency)->title)->toContain($total);
})->with('currencies');

test('the pay drawer offers the total and a full payment settles the invoice', function (string $currency) {
    $invoice = currencyScaleInvoice($currency);

    Livewire::test(InvoicePay::class, ['invoice' => $invoice])
        ->assertSet('amount', 220)
        ->set('amount', '220')
        ->call('pay')
        ->assertHasNoErrors();

    $invoice->refresh();

    expect((int) $invoice->getRawOriginal('amount_paid'))->toBe(22000)
        ->and((int) $invoice->getRawOriginal('amount_due'))->toBe(0)
        ->and($invoice->fully_paid_at)->not->toBeNull();
})->with('currencies');

test('a yen invoice bills whole yen', function () {
    // ¥205 at 10% is ¥20.5 of tax, which yen cannot hold.
    $invoice = currencyScaleInvoice('JPY', 205, 1);

    expect((int) $invoice->getRawOriginal('tax'))->toBe(2100)
        ->and((int) $invoice->getRawOriginal('total'))->toBe(22600);

    $html = Livewire::test(InvoiceShow::class, ['invoice' => $invoice])->html();

    expect($html)->toContain('¥226')->toContain('¥21');
});

test('a yen invoice saved with a fraction of a yen can still be paid in full', function () {
    // Saved before amounts were rounded to whole yen: ¥307.50.
    $invoice = Invoice::create(['currency' => 'JPY', 'subtotal' => 307.5, 'tax' => 0, 'total' => 307.5])->fresh();

    Livewire::test(InvoicePay::class, ['invoice' => $invoice])
        ->assertSet('amount', 307.5)
        ->call('pay')
        ->assertHasNoErrors();

    $invoice->refresh();

    expect((int) $invoice->getRawOriginal('amount_paid'))->toBe(30750)
        ->and($invoice->fully_paid_at)->not->toBeNull();
});

test('a yen invoice owing a fraction that rounds down can still be paid in full', function () {
    // ¥307.40, shown as ¥307 due. Rounding the payment down to ¥307 used to
    // leave ¥0.40 owing - shown as ¥0 due, and unpayable.
    $invoice = Invoice::create(['currency' => 'JPY', 'subtotal' => 307.4, 'tax' => 0, 'total' => 307.4])->fresh();

    Livewire::test(InvoicePay::class, ['invoice' => $invoice])
        ->assertSet('amount', 307.4)
        ->call('pay')
        ->assertHasNoErrors();

    $invoice->refresh();

    expect((int) $invoice->getRawOriginal('amount_paid'))->toBe(30740)
        ->and($invoice->fully_paid_at)->not->toBeNull();
});

test('typing the whole-yen balance shown settles a fractional yen invoice', function ($typed, $total) {
    $invoice = Invoice::create(['currency' => 'JPY', 'subtotal' => $total, 'tax' => 0, 'total' => $total])->fresh();

    Livewire::test(InvoicePay::class, ['invoice' => $invoice])
        ->set('amount', $typed)
        ->call('pay')
        ->assertHasNoErrors();

    $invoice->refresh();

    expect((int) $invoice->getRawOriginal('amount_paid'))->toBe((int) round($total * 100))
        ->and($invoice->fully_paid_at)->not->toBeNull();
})->with([
    'rounds down' => ['307', 307.4],
    'rounds up' => ['101', 100.5],
]);

test('a yen part payment is not stretched to the balance', function () {
    $invoice = Invoice::create(['currency' => 'JPY', 'subtotal' => 307.4, 'tax' => 0, 'total' => 307.4])->fresh();

    Livewire::test(InvoicePay::class, ['invoice' => $invoice])
        ->set('amount', '306')
        ->call('pay')
        ->assertHasNoErrors();

    $invoice->refresh();

    expect((int) $invoice->getRawOriginal('amount_paid'))->toBe(30600)
        ->and($invoice->fully_paid_at)->toBeNull();
});

test('a yen payment that rounds to nothing is refused', function () {
    $invoice = currencyScaleInvoice('JPY');

    Livewire::test(InvoicePay::class, ['invoice' => $invoice])
        ->set('amount', '0.4')
        ->call('pay');

    $invoice->refresh();

    expect((int) $invoice->getRawOriginal('amount_paid'))->toBe(0)
        ->and($invoice->fully_paid_at)->toBeNull();
});

test('a yen payment is rounded to a whole yen', function () {
    $invoice = currencyScaleInvoice('JPY');

    Livewire::test(InvoicePay::class, ['invoice' => $invoice])
        ->set('amount', '100.4')
        ->call('pay')
        ->assertHasNoErrors();

    expect((int) $invoice->fresh()->getRawOriginal('amount_paid'))->toBe(10000);
});
