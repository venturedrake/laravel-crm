<?php

use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use VentureDrake\LaravelCrm\Livewire\Dashboard;
use VentureDrake\LaravelCrm\Models\Deal;
use VentureDrake\LaravelCrm\Models\Invoice;
use VentureDrake\LaravelCrm\Models\Lead;
use VentureDrake\LaravelCrm\Models\Model;
use VentureDrake\LaravelCrm\Models\Order;
use VentureDrake\LaravelCrm\Models\Pipeline;
use VentureDrake\LaravelCrm\Models\PipelineStage;
use VentureDrake\LaravelCrm\Models\Quote;
use VentureDrake\LaravelCrm\Models\Setting;

/*
 * Issue #176: the dashboard added up stored amounts (the amount x 100) whatever
 * their currency and showed the result in the CRM currency, so a yen quote of
 * 495 added $495.00 to the quotes total.
 */

/** The text of one card: its title, headline and the lines under it. */
function dashboardCard($dashboard, string $title): string
{
    $document = new DOMDocument;
    @$document->loadHTML('<?xml encoding="utf-8" ?>'.$dashboard->html());

    foreach ((new DOMXPath($document))->query('//div[contains(@class, "whitespace-nowrap")]') as $element) {
        if (trim($element->textContent) === $title) {
            return trim(preg_replace('/\s+/u', ' ', $element->parentNode->textContent));
        }
    }

    throw new RuntimeException("There is no $title card.");
}

function dashboardDatasets($dashboard, string $chart): array
{
    return collect($dashboard->get($chart)['data']['datasets'])->keyBy('label')->all();
}

/** Create a record dated now, or at $date, in the column its card filters on. */
function dashboardRecord(string $class, array $attributes, string $dateColumn = 'created_at', $date = null): Model
{
    $record = $class::create($attributes);
    DB::table($record->getTable())->where('id', $record->id)->update([$dateColumn => $date ?? now()]);

    return $record;
}

beforeEach(function () {
    config(['app.currency' => 'USD', 'money.defaultCurrency' => 'USD']);
    $this->travelTo('2026-05-15 10:30:00');

    Setting::updateOrCreate(['name' => 'currency'], ['value' => 'USD']);
    app('laravel-crm.settings')->forgetCache();

    $this->actingAsUser(['crm_access' => 1]);
});

it('keeps a yen and a dollar quote apart', function () {
    dashboardRecord(Quote::class, ['title' => 'Yen', 'currency' => 'JPY', 'total' => 495]);
    dashboardRecord(Quote::class, ['title' => 'Dollar', 'currency' => 'USD', 'total' => 123.14]);

    $dashboard = Livewire::test(Dashboard::class)->set('period', 'today')->assertDontSee('618.14');

    expect(dashboardCard($dashboard, 'Quotes'))->toBe('Quotes 2 $123.14 total ¥495 total');
});

it('keeps the balance of a dinar invoice out of the dollar balance', function () {
    dashboardRecord(Invoice::class, ['currency' => 'USD', 'total' => 100, 'amount_due' => 80.5]);

    expect(dashboardCard(Livewire::test(Dashboard::class), 'Outstanding'))->toBe('Outstanding $80.50 1 unpaid invoices');

    dashboardRecord(Invoice::class, ['currency' => 'KWD', 'total' => 37.95, 'amount_due' => 37.95]);

    $card = str_replace("\u{A0}", ' ', dashboardCard(Livewire::test(Dashboard::class), 'Outstanding'));

    expect($card)->toBe('Outstanding $80.50 KWD 37.950 2 unpaid invoices');
});

dataset('money cards', [
    'pipeline' => ['Pipeline value', Deal::class, 'amount', 'created_at', [], '$100.25 ¥5,000 3 open deals'],
    'won' => ['Deals Won', Deal::class, 'amount', 'closed_at', ['closed_status' => 'won'], '$100.25 ¥5,000 3 deals won'],
    'outstanding' => ['Outstanding', Invoice::class, 'amount_due', 'created_at', [], '$100.25 ¥5,000 3 unpaid invoices'],
    'paid' => ['Invoices Paid', Invoice::class, 'total', 'fully_paid_at', [], '$100.25 ¥5,000 3 invoices'],
    'quotes' => ['Quotes', Quote::class, 'total', 'created_at', [], '3 $100.25 total ¥5,000 total'],
    'orders' => ['Orders', Order::class, 'total', 'created_at', [], '3 $100.25 total ¥5,000 total'],
]);

it('shows each currency on its own line of every money card', function (string $title, string $class, string $column, string $dateColumn, array $attributes, string $expected) {
    foreach ([['JPY', 5000], ['USD', 60.25], ['USD', 40]] as [$currency, $amount]) {
        dashboardRecord($class, $attributes + ['title' => 'Mixed', 'currency' => $currency, $column => $amount], $dateColumn);
    }

    expect(dashboardCard(Livewire::test(Dashboard::class), $title))->toBe($title.' '.$expected);
})->with('money cards');

it('shows one total when the CRM currency is the only one', function (string $title, string $class, string $column, string $dateColumn, array $attributes, string $expected) {
    foreach ([60.25, 40, 5000] as $amount) {
        dashboardRecord($class, $attributes + ['title' => 'Dollars', 'currency' => 'USD', $column => $amount], $dateColumn);
    }

    expect(dashboardCard(Livewire::test(Dashboard::class), $title))
        ->toBe($title.' '.str_replace(['$100.25 total ¥5,000', '$100.25 ¥5,000'], '$5,100.25', $expected));
})->with('money cards');

it('counts only the period, in every currency', function () {
    foreach (['JPY' => 495, 'USD' => 123.14] as $currency => $total) {
        dashboardRecord(Quote::class, ['title' => 'This month', 'currency' => $currency, 'total' => $total]);
        dashboardRecord(Quote::class, ['title' => 'Last month', 'currency' => $currency, 'total' => $total * 2], 'created_at', '2026-04-10 12:00:00');
    }
    dashboardRecord(Quote::class, ['title' => 'Last month', 'currency' => 'EUR', 'total' => 10], 'created_at', '2026-04-10 12:00:00');

    $dashboard = Livewire::test(Dashboard::class);
    expect(dashboardCard($dashboard, 'Quotes'))->toBe('Quotes 2 $123.14 total ¥495 total');

    $dashboard->set('period', 'last_month');
    expect(dashboardCard($dashboard, 'Quotes'))->toBe('Quotes 3 $246.28 total €10.00 total ¥990 total');

    $dashboard->set('period', 'last_year');
    expect(dashboardCard($dashboard, 'Quotes'))->toBe('Quotes 0 $0.00 total');
});

it('shows zero in the CRM currency when there is nothing to add up', function () {
    dashboardRecord(Quote::class, ['title' => 'Free', 'currency' => 'JPY', 'total' => 0]);

    $dashboard = Livewire::test(Dashboard::class);

    expect(dashboardCard($dashboard, 'Quotes'))->toBe('Quotes 1 $0.00 total')
        ->and(dashboardCard($dashboard, 'Outstanding'))->toBe('Outstanding $0.00 0 unpaid invoices');
});

it('shows no zero in the CRM currency when all the records are in another', function () {
    dashboardRecord(Quote::class, ['title' => 'Yen', 'currency' => 'JPY', 'total' => 495]);

    $dashboard = Livewire::test(Dashboard::class);

    expect(dashboardCard($dashboard, 'Quotes'))->toBe('Quotes 1 ¥495 total')
        ->and($dashboard->instance()->quotesValue)->toBe(0);
});

it('lists the CRM currency first and the others by code', function () {
    Setting::where('name', 'currency')->update(['value' => 'NZD']);
    app('laravel-crm.settings')->forgetCache();

    foreach (['USD', 'NZD', 'JPY', 'AUD'] as $currency) {
        dashboardRecord(Order::class, ['currency' => $currency, 'total' => 1]);
    }

    expect(array_keys(Livewire::test(Dashboard::class)->instance()->ordersTotals))->toBe(['NZD', 'AUD', 'JPY', 'USD']);
});

it('reads a blank currency as the CRM currency, and a code in any case', function () {
    foreach (['USD' => 1, 'usd' => 2, '' => 4, 'jpy' => 8] as $currency => $total) {
        $order = dashboardRecord(Order::class, ['currency' => 'USD', 'total' => $total]);
        DB::table($order->getTable())->where('id', $order->id)->update(['currency' => $currency]);
    }

    expect(Livewire::test(Dashboard::class)->instance()->ordersTotals)->toBe(['USD' => 700, 'JPY' => 800]);
});

// The API takes any three letters, and formatting an unknown code throws.
it('still opens when a record has a currency that does not exist', function () {
    dashboardRecord(Quote::class, ['title' => 'Unknown', 'currency' => 'XXQ', 'total' => 1234.5]);

    expect(dashboardCard(Livewire::test(Dashboard::class)->assertOk(), 'Quotes'))->toBe('Quotes 1 XXQ 1,234.50 total');
});

// A host with a published copy of the old view still reads these.
it('keeps the single values, for the CRM currency only', function () {
    foreach (['JPY' => 495, 'USD' => 123.14] as $currency => $amount) {
        dashboardRecord(Lead::class, ['title' => 'Lead', 'currency' => $currency, 'amount' => $amount]);
        dashboardRecord(Deal::class, ['title' => 'Open', 'currency' => $currency, 'amount' => $amount]);
        dashboardRecord(Deal::class, ['title' => 'Won', 'currency' => $currency, 'amount' => $amount, 'closed_status' => 'won'], 'closed_at');
        dashboardRecord(Quote::class, ['title' => 'Quote', 'currency' => $currency, 'total' => $amount]);
        dashboardRecord(Order::class, ['currency' => $currency, 'total' => $amount]);
        dashboardRecord(Invoice::class, ['currency' => $currency, 'total' => $amount, 'amount_due' => $amount]);
        dashboardRecord(Invoice::class, ['currency' => $currency, 'total' => $amount], 'fully_paid_at');
    }

    $dashboard = Livewire::test(Dashboard::class)->instance();

    foreach (['openLeads', 'openDeals', 'wonDeals', 'quotes', 'orders', 'invoicesOutstanding', 'invoicesPaid'] as $total) {
        expect($dashboard->{$total.'Value'})->toBe(12314, $total);
    }
});

it('draws a revenue line per currency', function () {
    dashboardRecord(Invoice::class, ['currency' => 'USD', 'total' => 100.5], 'fully_paid_at', '2026-05-02 09:00:00');
    dashboardRecord(Invoice::class, ['currency' => 'JPY', 'total' => 3000], 'fully_paid_at', '2026-05-02 09:00:00');
    dashboardRecord(Order::class, ['currency' => 'JPY', 'total' => 495], 'created_at', '2026-05-03 09:00:00');
    dashboardRecord(Order::class, ['currency' => 'JPY', 'total' => 5], 'created_at', '2026-05-03 11:00:00');
    dashboardRecord(Order::class, ['currency' => 'KWD', 'total' => 37.95], 'created_at', '2026-05-03 11:00:00');

    $datasets = dashboardDatasets(Livewire::test(Dashboard::class), 'revenueChart');

    expect(array_keys($datasets))->toBe(['Invoices (paid) (USD)', 'Invoices (paid) (JPY)', 'Orders (JPY)', 'Orders (KWD)'])
        ->and($datasets['Invoices (paid) (USD)']['data'])->toHaveCount(15)
        ->and($datasets['Invoices (paid) (USD)']['data'][1])->toEqual(100.5)
        ->and($datasets['Invoices (paid) (JPY)']['data'][1])->toEqual(3000)
        ->and($datasets['Orders (JPY)']['data'][2])->toEqual(500)
        ->and(array_sum($datasets['Orders (JPY)']['data']))->toEqual(500)
        ->and($datasets['Orders (KWD)']['data'][2])->toEqual(37.95)
        // Colour is what was sold, the dash pattern its currency.
        ->and($datasets['Invoices (paid) (USD)'])->not->toHaveKey('borderDash')
        ->and($datasets['Invoices (paid) (JPY)']['borderDash'])->toBe($datasets['Orders (JPY)']['borderDash'])
        ->and($datasets['Orders (KWD)']['borderDash'])->not->toBe($datasets['Orders (JPY)']['borderDash'])
        ->and($datasets['Orders (KWD)']['borderColor'])->toBe($datasets['Orders (JPY)']['borderColor'])
        ->and($datasets['Invoices (paid) (JPY)']['borderColor'])->not->toBe($datasets['Orders (JPY)']['borderColor']);
});

it('groups revenue by hour, week and month', function (string $period, int $bucket) {
    dashboardRecord(Order::class, ['currency' => 'USD', 'total' => 10], 'created_at', '2026-05-15 09:20:00');
    dashboardRecord(Order::class, ['currency' => 'JPY', 'total' => 495], 'created_at', '2026-05-15 09:40:00');

    $datasets = dashboardDatasets(Livewire::test(Dashboard::class)->set('period', $period), 'revenueChart');

    expect($datasets['Orders (USD)']['data'][$bucket])->toEqual(10)
        ->and($datasets['Orders (JPY)']['data'][$bucket])->toEqual(495);
})->with([
    'hour' => ['today', 9],
    'week' => ['this_quarter', 6],
    'month' => ['this_year', 4],
]);

/** Three stages, with open deals of [stage => [currency, amount]] pairs. */
function dashboardPipeline(array $deals): void
{
    $pipeline = Pipeline::create(['name' => 'Deals', 'model' => Deal::class]);

    foreach (['Qualify', 'Propose', 'Close'] as $order => $name) {
        $stage = PipelineStage::create(['name' => $name, 'pipeline_id' => $pipeline->id, 'order' => $order]);

        foreach ($deals[$name] ?? [] as [$currency, $amount]) {
            Deal::create(['title' => $name, 'pipeline_stage_id' => $stage->id, 'currency' => $currency, 'amount' => $amount]);
        }
    }
}

it('draws a pipeline bar per currency', function () {
    dashboardPipeline(['Qualify' => [['JPY', 495], ['USD', 100]], 'Close' => [['USD', 20.5], ['USD', 3]]]);

    $dashboard = Livewire::test(Dashboard::class);
    $datasets = dashboardDatasets($dashboard, 'pipelineChart');

    expect($dashboard->get('pipelineChart')['data']['labels'])->toBe(['Qualify', 'Propose', 'Close'])
        ->and(array_keys($datasets))->toBe(['Deals value (USD)', 'Deals value (JPY)'])
        ->and($datasets['Deals value (USD)']['data'])->toEqual([100, 0, 23.5])
        ->and($datasets['Deals value (JPY)']['data'])->toEqual([495, 0, 0])
        ->and($datasets['Deals value (USD)']['backgroundColor'])->toBeString()->not->toBe($datasets['Deals value (JPY)']['backgroundColor'])
        ->and($dashboard->get('pipelineChart')['options']['plugins']['legend'])->toBe(['position' => 'bottom']);
});

it('leaves the charts as they were with only the CRM currency', function () {
    dashboardRecord(Invoice::class, ['currency' => 'USD', 'total' => 100.5], 'fully_paid_at');
    dashboardRecord(Order::class, ['currency' => 'USD', 'total' => 20]);
    dashboardPipeline(['Qualify' => [['USD', 100], ['USD', 5]], 'Propose' => [['USD', 7]]]);

    $dashboard = Livewire::test(Dashboard::class);
    [$invoices, $orders] = $dashboard->get('revenueChart')['data']['datasets'];

    expect($dashboard->get('revenueChart')['data']['datasets'])->toHaveCount(2)
        ->and(collect($invoices)->except('data')->all())->toBe([
            'label' => 'Invoices (paid)', 'borderColor' => '#05b3a9', 'backgroundColor' => 'rgba(5, 179, 169, 0.1)', 'fill' => true, 'tension' => 0.3,
        ])
        ->and(collect($orders)->except('data')->all())->toBe([
            'label' => 'Orders', 'borderColor' => '#6505B3', 'backgroundColor' => 'rgba(101, 5, 179, 0.1)', 'fill' => true, 'tension' => 0.3,
        ])
        ->and($invoices['data'][14])->toEqual(100.5)
        ->and($orders['data'][14])->toEqual(20)
        ->and($dashboard->get('pipelineChart')['data']['datasets'])->toEqual([[
            'label' => 'Deals value', 'data' => [105, 7, 0], 'backgroundColor' => ['#05b3a9', '#6505B3', '#B34105'], 'borderRadius' => 4,
        ]])
        ->and($dashboard->get('pipelineChart')['options']['plugins']['legend'])->toBe(['display' => false]);
});

it('draws flat charts without a currency when there are no records', function () {
    dashboardPipeline([]);
    $dashboard = Livewire::test(Dashboard::class);

    expect(array_keys(dashboardDatasets($dashboard, 'revenueChart')))->toBe(['Invoices (paid)', 'Orders'])
        ->and(dashboardDatasets($dashboard, 'pipelineChart')['Deals value']['data'])->toEqual([0, 0, 0]);
});

it('shows no currency of another team', function () {
    config()->set('laravel-crm.teams', true);

    try {
        dashboardRecord(Quote::class, ['title' => 'Ours', 'currency' => 'USD', 'total' => 10, 'team_id' => 1]);
        dashboardRecord(Quote::class, ['title' => 'Theirs', 'currency' => 'JPY', 'total' => 495, 'team_id' => 2]);
        dashboardRecord(Order::class, ['currency' => 'JPY', 'total' => 495, 'team_id' => 2]);
        $this->actingAsUser(['crm_access' => 1, 'current_team_id' => 1]);

        $dashboard = Livewire::test(Dashboard::class);

        expect($dashboard->instance()->quotesTotals)->toBe(['USD' => 1000])
            ->and($dashboard->instance()->ordersTotals)->toBe(['USD' => 0])
            ->and(array_keys(dashboardDatasets($dashboard, 'revenueChart')))->toBe(['Invoices (paid)', 'Orders']);
    } finally {
        config()->set('laravel-crm.teams', false);
    }
});
