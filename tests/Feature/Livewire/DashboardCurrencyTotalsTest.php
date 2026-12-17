<?php

/*
 * The dashboard added amounts in different currencies into one number and
 * showed it in the CRM currency, so $100 and €50 of open deals read $150.00.
 * Each money card now shows one total per currency, as the board headers do.
 *
 * Expected values are written out by hand, not worked out with the code under
 * test. Amounts are stored x 100 in every currency.
 */

use Carbon\Carbon;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Livewire\Livewire;
use VentureDrake\LaravelCrm\Livewire\Dashboard;
use VentureDrake\LaravelCrm\Models\Deal;
use VentureDrake\LaravelCrm\Models\Invoice;
use VentureDrake\LaravelCrm\Models\Order;
use VentureDrake\LaravelCrm\Models\Quote;
use VentureDrake\LaravelCrm\Models\Setting;

beforeEach(function () {
    Carbon::setTestNow('2026-06-15 12:00:00');

    dashboardCrmCurrency('USD');

    $this->actingAsUser(['crm_access' => 1]);
});

afterEach(function () {
    Carbon::setTestNow();
});

function dashboardCrmCurrency(string $currency): void
{
    Setting::updateOrCreate(['name' => 'currency'], ['value' => $currency]);
    app('laravel-crm.settings')->forgetCache();
}

/**
 * Insert a row as stored, skipping the mutators and observers.
 */
function dashboardRow(string $model, array $attributes): void
{
    $required = match ($model) {
        Deal::class, Quote::class => ['title' => 'Dashboard row'],
        Invoice::class => ['invoice_id' => 'INV-TEST'],
        default => [],
    };

    DB::table((new $model)->getTable())->insert(array_merge($required, [
        'external_id' => Str::uuid()->toString(),
        'created_at' => '2026-06-10 09:00:00',
        'updated_at' => '2026-06-10 09:00:00',
    ], $attributes));
}

/**
 * The text of one stat card, with its lines joined by " | ".
 */
function dashboardCard(string $html, string $title): string
{
    $dom = new DOMDocument;
    @$dom->loadHTML('<?xml encoding="UTF-8">'.$html);

    $heading = (new DOMXPath($dom))->query('//div[contains(@class, "text-xs") and normalize-space()="'.$title.'"]')->item(0);

    expect($heading)->not->toBeNull("No \"{$title}\" card on the dashboard");

    return collect(preg_split('/\R/', $heading->parentNode->textContent))
        ->map(fn ($line) => trim($line))
        ->filter(fn ($line) => $line !== '')
        ->implode(' | ');
}

// Each card: its title, the row it counts, its amount column, and how it
// reads for the three rows of the first test, for one USD row, and when empty.
dataset('money cards', [
    'pipeline value' => [
        'Pipeline value', Deal::class, 'amount', [],
        'Pipeline value | $1,200.50 | €300.00 | 3 open deals',
        'Pipeline value | $700.25 | 1 open deals',
        'Pipeline value | $0.00 | 0 open deals',
    ],
    'deals won' => [
        'Deals Won', Deal::class, 'amount', ['closed_status' => 'won', 'closed_at' => '2026-06-12 10:00:00'],
        'Deals Won | $1,200.50 | €300.00 | 3 deals won',
        'Deals Won | $700.25 | 1 deals won',
        'Deals Won | $0.00 | 0 deals won',
    ],
    'outstanding' => [
        'Outstanding', Invoice::class, 'amount_due', [],
        'Outstanding | $1,200.50 | €300.00 | 3 unpaid invoices',
        'Outstanding | $700.25 | 1 unpaid invoices',
        'Outstanding | $0.00 | 0 unpaid invoices',
    ],
    'invoices paid' => [
        'Invoices Paid', Invoice::class, 'total', ['fully_paid_at' => '2026-06-12 10:00:00'],
        'Invoices Paid | $1,200.50 | €300.00 | 3 invoices',
        'Invoices Paid | $700.25 | 1 invoices',
        'Invoices Paid | $0.00 | 0 invoices',
    ],
    'quotes' => [
        'Quotes', Quote::class, 'total', [],
        'Quotes | 3 | $1,200.50 total | €300.00 total',
        'Quotes | 1 | $700.25 total',
        'Quotes | 0 | $0.00 total',
    ],
    'orders' => [
        'Orders', Order::class, 'total', [],
        'Orders | 3 | $1,200.50 total | €300.00 total',
        'Orders | 1 | $700.25 total',
        'Orders | 0 | $0.00 total',
    ],
]);

it('shows one total per currency instead of adding them up', function (string $title, string $model, string $column, array $attributes, string $mixed) {
    // 700.25 + 500.25 = 1,200.50 USD, and 300.00 EUR. Added up: 1,500.50.
    dashboardRow($model, [$column => 70025, 'currency' => 'USD'] + $attributes);
    dashboardRow($model, [$column => 50025, 'currency' => 'USD'] + $attributes);
    dashboardRow($model, [$column => 30000, 'currency' => 'EUR'] + $attributes);

    $html = Livewire::test(Dashboard::class)->html();

    expect(dashboardCard($html, $title))->toBe($mixed)
        ->and($html)->not->toContain('1,500.50');
})->with('money cards');

it('reads as before when there is one currency', function (string $title, string $model, string $column, array $attributes, string $mixed, string $single) {
    dashboardRow($model, [$column => 70025, 'currency' => 'USD'] + $attributes);

    expect(dashboardCard(Livewire::test(Dashboard::class)->html(), $title))->toBe($single);
})->with('money cards');

it('shows zero in the CRM currency when there is nothing to total', function (string $title, string $model, string $column, array $attributes, string $mixed, string $single, string $empty) {
    expect(dashboardCard(Livewire::test(Dashboard::class)->html(), $title))->toBe($empty);
})->with('money cards');

it('puts the CRM currency first and the rest in code order', function () {
    dashboardCrmCurrency('GBP');

    // Neither the order of the rows nor the size of the amounts matters.
    dashboardRow(Deal::class, ['amount' => 900000, 'currency' => 'USD']);
    dashboardRow(Deal::class, ['amount' => 100, 'currency' => 'GBP']);
    dashboardRow(Deal::class, ['amount' => 500000, 'currency' => 'EUR']);
    dashboardRow(Deal::class, ['amount' => 700, 'currency' => 'AUD']);

    expect((new Dashboard)->getOpenDealsTotalsProperty())
        ->toBe(['£1.00', 'A$7.00', '€5,000.00', '$9,000.00']);
});

it('shows a record in its own currency when the CRM currency is another', function () {
    dashboardRow(Deal::class, ['amount' => 25000, 'currency' => 'EUR']);

    expect((new Dashboard)->getOpenDealsTotalsProperty())->toBe(['€250.00']);
});

it('counts records with no currency in the CRM currency', function () {
    dashboardCrmCurrency('EUR');

    // The shipped column is NOT NULL, but a host's may not be.
    Schema::table('crm_deals', fn (Blueprint $table) => $table->string('currency', 3)->nullable()->default(null)->change());

    dashboardRow(Deal::class, ['amount' => 10000, 'currency' => 'EUR']);
    dashboardRow(Deal::class, ['amount' => 2000, 'currency' => null]);
    dashboardRow(Deal::class, ['amount' => 300, 'currency' => '']);
    dashboardRow(Deal::class, ['amount' => 4000, 'currency' => 'USD']);

    // 100 + 20 + 3 = 123 EUR.
    expect((new Dashboard)->getOpenDealsTotalsProperty())->toBe(['€123.00', '$40.00']);
});

it('leaves out a currency that sums to zero while another does not', function () {
    dashboardRow(Deal::class, ['amount' => 0, 'currency' => 'USD']);
    dashboardRow(Deal::class, ['amount' => null, 'currency' => 'GBP']);
    dashboardRow(Deal::class, ['amount' => 5000, 'currency' => 'EUR']);

    expect((new Dashboard)->getOpenDealsTotalsProperty())->toBe(['€50.00']);
});

it('uses the decimals of each currency', function () {
    // Stored x 100 in every currency: 22,000 yen, 220 dinar and 220 dollars.
    dashboardRow(Deal::class, ['amount' => 2200000, 'currency' => 'JPY']);
    dashboardRow(Deal::class, ['amount' => 22000, 'currency' => 'KWD']);
    dashboardRow(Deal::class, ['amount' => 22000, 'currency' => 'USD']);

    $totals = array_map(
        fn (string $total) => str_replace("\u{00A0}", ' ', $total),
        (new Dashboard)->getOpenDealsTotalsProperty()
    );

    expect($totals)->toBe(['$220.00', '¥22,000', 'KWD 220.000']);
});

it('treats a lower-case code as the same currency', function () {
    dashboardRow(Deal::class, ['amount' => 1000, 'currency' => 'EUR']);
    dashboardRow(Deal::class, ['amount' => 200, 'currency' => 'eur']);

    expect((new Dashboard)->getOpenDealsTotalsProperty())->toBe(['€12.00']);
});

it('still renders when a record has a currency code that does not exist', function () {
    dashboardRow(Deal::class, ['amount' => 1000, 'currency' => 'USD']);
    dashboardRow(Deal::class, ['amount' => 123450, 'currency' => 'XYZ']);

    expect(dashboardCard(Livewire::test(Dashboard::class)->assertOk()->html(), 'Pipeline value'))
        ->toBe('Pipeline value | $10.00 | XYZ 1,234.50 | 2 open deals');
});

it('totals only what each card counts', function () {
    $inPeriod = '2026-06-12 10:00:00';
    $lastMonth = '2026-05-12 10:00:00';

    // Closed and deleted deals are not pipeline; open and lost ones are not won.
    dashboardRow(Deal::class, ['amount' => 100, 'currency' => 'EUR']);
    dashboardRow(Deal::class, ['amount' => 2000, 'currency' => 'EUR', 'closed_status' => 'won', 'closed_at' => $inPeriod]);
    dashboardRow(Deal::class, ['amount' => 30000, 'currency' => 'EUR', 'closed_status' => 'won', 'closed_at' => $lastMonth]);
    dashboardRow(Deal::class, ['amount' => 400000, 'currency' => 'EUR', 'closed_status' => 'lost', 'closed_at' => $inPeriod]);
    dashboardRow(Deal::class, ['amount' => 5000000, 'currency' => 'EUR', 'deleted_at' => $inPeriod]);

    // An overpaid invoice does not reduce what others owe.
    dashboardRow(Invoice::class, ['total' => 9000, 'amount_due' => 600, 'currency' => 'EUR']);
    dashboardRow(Invoice::class, ['total' => 9000, 'amount_due' => -100, 'currency' => 'EUR']);
    dashboardRow(Invoice::class, ['total' => 7000, 'amount_due' => 0, 'currency' => 'EUR', 'fully_paid_at' => $inPeriod]);
    dashboardRow(Invoice::class, ['total' => 80000, 'amount_due' => 0, 'currency' => 'EUR', 'fully_paid_at' => $lastMonth]);

    foreach ([Quote::class, Order::class] as $model) {
        dashboardRow($model, ['total' => 1100, 'currency' => 'EUR']);
        dashboardRow($model, ['total' => 22000, 'currency' => 'EUR', 'created_at' => $lastMonth]);
    }

    $dashboard = new Dashboard;

    expect($dashboard->getOpenDealsTotalsProperty())->toBe(['€1.00'])
        ->and($dashboard->getWonDealsTotalsProperty())->toBe(['€20.00'])
        ->and($dashboard->getInvoicesOutstandingTotalsProperty())->toBe(['€6.00'])
        ->and($dashboard->getInvoicesPaidTotalsProperty())->toBe(['€70.00'])
        ->and($dashboard->getQuotesTotalsProperty())->toBe(['€11.00'])
        ->and($dashboard->getOrdersTotalsProperty())->toBe(['€11.00']);
});

it('totals only the current team', function () {
    config()->set('laravel-crm.teams', true);

    $this->actingAsUser(['crm_access' => 1, 'current_team_id' => 1]);

    foreach ([Deal::class => 'amount', Invoice::class => 'amount_due', Quote::class => 'total', Order::class => 'total'] as $model => $column) {
        dashboardRow($model, [$column => 1500, 'currency' => 'USD', 'team_id' => 1]);
        dashboardRow($model, [$column => 2500, 'currency' => 'EUR', 'team_id' => 1]);
        dashboardRow($model, [$column => 400000, 'currency' => 'USD', 'team_id' => 2]);
        dashboardRow($model, [$column => 600000, 'currency' => 'GBP', 'team_id' => 2]);
    }

    $dashboard = new Dashboard;

    expect($dashboard->getOpenDealsTotalsProperty())->toBe(['$15.00', '€25.00'])
        ->and($dashboard->getInvoicesOutstandingTotalsProperty())->toBe(['$15.00', '€25.00'])
        ->and($dashboard->getQuotesTotalsProperty())->toBe(['$15.00', '€25.00'])
        ->and($dashboard->getOrdersTotalsProperty())->toBe(['$15.00', '€25.00']);
});

it('runs the same number of queries however many currencies there are', function () {
    $queries = function (): int {
        DB::flushQueryLog();
        DB::enableQueryLog();
        Livewire::test(Dashboard::class);
        DB::disableQueryLog();

        return count(DB::getQueryLog());
    };

    $seed = function (string $currency) {
        dashboardRow(Deal::class, ['amount' => 1000, 'currency' => $currency]);
        dashboardRow(Deal::class, ['amount' => 1000, 'currency' => $currency, 'closed_status' => 'won', 'closed_at' => '2026-06-12 10:00:00']);
        dashboardRow(Invoice::class, ['amount_due' => 1000, 'currency' => $currency]);
        dashboardRow(Invoice::class, ['total' => 1000, 'currency' => $currency, 'fully_paid_at' => '2026-06-12 10:00:00']);
        dashboardRow(Quote::class, ['total' => 1000, 'currency' => $currency]);
        dashboardRow(Order::class, ['total' => 1000, 'currency' => $currency]);
    };

    $seed('USD');

    // The first render in a process also warms the settings cache.
    $queries();

    $one = $queries();

    foreach (['EUR', 'GBP', 'JPY', 'AUD'] as $currency) {
        $seed($currency);
    }

    expect($queries())->toBe($one);
});
