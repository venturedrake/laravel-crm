<?php

/*
 * What has been paid, and what is still due, on the invoice PDF (#190).
 *
 * The PDF stopped at the original total, so a customer who got a copy after a
 * part payment could not see what was left to pay. The totals are read from
 * the cells of the rendered table, in order, for each of the five templates.
 */

use Barryvdh\DomPDF\ServiceProvider as DomPdfServiceProvider;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\View;
use Livewire\Livewire;
use VentureDrake\LaravelCrm\Livewire\Invoices\InvoicePay;
use VentureDrake\LaravelCrm\Models\Invoice;

beforeEach(function () {
    $this->app->register(DomPdfServiceProvider::class);

    $this->actingAsUser(['crm_access' => 1]);
    Gate::before(fn () => true);
});

dataset('invoice_pdf_templates', ['modern', 'classic', 'bold', 'compact', 'professional']);

/**
 * The issue's invoice, $275.55, unless told otherwise.
 */
function balanceInvoice(string $slug, array $attributes = []): Invoice
{
    $invoice = Invoice::create(array_merge([
        'issue_date' => now(),
        'due_date' => now()->addDays(30),
        'subtotal' => 250.50,
        'tax' => 25.05,
        'total' => 275.55,
        'currency' => 'USD',
    ], $attributes));

    $invoice->update(['pdf_template' => $slug]);

    return $invoice->fresh();
}

/**
 * The totals as the PDF routes print them: [[label, value], ...], top to
 * bottom. The view and its data are the ones the controller passed to DomPDF.
 */
function invoicePdfTotals($test, Invoice $invoice, string $action = 'download'): array
{
    $captured = null;

    View::composer('laravel-crm::pdfs.*', function ($view) use (&$captured) {
        // The first one is the document, before its layout.
        $captured ??= [$view->name(), $view->getData()];
    });

    $response = $test->get(route('laravel-crm.invoices.'.$action, ['invoice' => $invoice]))->assertOk();

    expect(substr($response->getContent(), 0, 5))->toBe('%PDF-')
        ->and($captured)->not->toBeNull();

    [$name, $data] = $captured;
    unset($data['__env'], $data['app'], $data['errors']);

    $dom = new DOMDocument;
    @$dom->loadHTML('<?xml encoding="utf-8"?>'.View::make($name, $data)->render());
    $xpath = new DOMXPath($dom);

    $totals = [];

    // Classic has its totals in the table's footer, the others in a block.
    foreach ($xpath->query('//tfoot/tr | //td[contains(@class, "-totals-label")]/parent::tr') as $row) {
        $cells = [];

        foreach ($xpath->query('./td', $row) as $cell) {
            $text = trim(preg_replace('/\s+/u', ' ', $cell->textContent));

            if ($text !== '') {
                $cells[] = $text;
            }
        }

        $totals[] = $cells;
    }

    return $totals;
}

test('a part paid invoice shows the amount paid and the balance due', function (string $slug) {
    $invoice = balanceInvoice($slug, ['amount_paid' => 100, 'amount_due' => 175.55]);

    expect(invoicePdfTotals($this, $invoice))->toBe([
        ['Sub total', '$250.50'],
        ['Tax', '$25.05'],
        ['Total', '$275.55'],
        ['Amount paid', '$100.00'],
        ['Balance due', '$175.55'],
    ]);
})->with('invoice_pdf_templates');

test('an unpaid invoice ends at the total', function (string $slug, ?int $paid) {
    $invoice = balanceInvoice($slug, ['amount_paid' => $paid, 'amount_due' => 275.55]);

    expect(invoicePdfTotals($this, $invoice))->toBe([
        ['Sub total', '$250.50'],
        ['Tax', '$25.05'],
        ['Total', '$275.55'],
    ]);
})->with('invoice_pdf_templates')->with(['nothing paid' => 0, 'never set' => null]);

test('a fully paid invoice has nothing due', function (string $slug) {
    $invoice = balanceInvoice($slug, ['amount_paid' => 275.55, 'amount_due' => 0, 'fully_paid_at' => now()]);

    expect(array_slice(invoicePdfTotals($this, $invoice), 2))->toBe([
        ['Total', '$275.55'],
        ['Amount paid', '$275.55'],
        ['Balance due', '$0.00'],
    ]);
})->with('invoice_pdf_templates');

test('an older invoice marked paid with no amount recorded has nothing due', function (string $slug) {
    $invoice = balanceInvoice($slug, ['amount_paid' => 0, 'fully_paid_at' => now()]);

    expect(array_slice(invoicePdfTotals($this, $invoice), 2))->toBe([
        ['Total', '$275.55'],
        ['Amount paid', '$0.00'],
        ['Balance due', '$0.00'],
    ]);
})->with('invoice_pdf_templates');

test('the balance is not read from a stale amount due', function (string $slug) {
    $invoice = balanceInvoice($slug, ['amount_paid' => 100, 'amount_due' => 275.55]);

    expect(last(invoicePdfTotals($this, $invoice)))->toBe(['Balance due', '$175.55']);
})->with('invoice_pdf_templates');

test('an overpaid invoice has nothing due, not a negative balance', function (string $slug) {
    $invoice = balanceInvoice($slug, ['amount_paid' => 300]);

    expect(array_slice(invoicePdfTotals($this, $invoice), 3))->toBe([
        ['Amount paid', '$300.00'],
        ['Balance due', '$0.00'],
    ]);
})->with('invoice_pdf_templates');

test('the amounts are in the currency of the invoice', function (string $slug, string $currency, float $total, float $paid, array $expected) {
    $invoice = balanceInvoice($slug, [
        'currency' => $currency,
        'subtotal' => $total,
        'tax' => 0,
        'total' => $total,
        'amount_paid' => $paid,
    ]);

    expect(array_column(array_slice(invoicePdfTotals($this, $invoice), 2), 1))->toBe($expected);
})->with('invoice_pdf_templates')->with([
    'no decimals' => ['JPY', 5000, 1500, ['¥5,000', '¥1,500', '¥3,500']],
    'three decimals' => ['KWD', 220, 99.5, ['KWD 220.000', 'KWD 99.500', 'KWD 120.500']],
    'cents that do not add up as floats' => ['USD', 1, 0.1 + 0.2, ['$1.00', '$0.30', '$0.70']],
]);

test('a payment recorded in the Pay drawer is on the previewed and the downloaded PDF', function (string $slug) {
    $invoice = balanceInvoice($slug, ['amount_due' => 275.55]);

    Livewire::test(InvoicePay::class, ['invoice' => $invoice])
        ->set('amount', '100.00')
        ->call('pay')
        ->assertHasNoErrors();

    $expected = [
        ['Total', '$275.55'],
        ['Amount paid', '$100.00'],
        ['Balance due', '$175.55'],
    ];

    expect(array_slice(invoicePdfTotals($this, $invoice->fresh(), 'preview'), 2))->toBe($expected)
        ->and(array_slice(invoicePdfTotals($this, $invoice->fresh(), 'download'), 2))->toBe($expected);
})->with('invoice_pdf_templates');
