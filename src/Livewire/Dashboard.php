<?php

namespace VentureDrake\LaravelCrm\Livewire;

use Carbon\Carbon;
use Carbon\CarbonPeriod;
use Illuminate\Database\Eloquent\Builder;
use Livewire\Component;
use Money\Exception\UnknownCurrencyException;
use VentureDrake\LaravelCrm\Models\Activity;
use VentureDrake\LaravelCrm\Models\Deal;
use VentureDrake\LaravelCrm\Models\Delivery;
use VentureDrake\LaravelCrm\Models\Invoice;
use VentureDrake\LaravelCrm\Models\Lead;
use VentureDrake\LaravelCrm\Models\Order;
use VentureDrake\LaravelCrm\Models\Organization;
use VentureDrake\LaravelCrm\Models\Person;
use VentureDrake\LaravelCrm\Models\PipelineStage;
use VentureDrake\LaravelCrm\Models\PurchaseOrder;
use VentureDrake\LaravelCrm\Models\Quote;
use VentureDrake\LaravelCrm\Models\Task;
use VentureDrake\LaravelCrm\Support\CrmTimezone;

class Dashboard extends Component
{
    public string $period = 'this_month';

    // Chart data properties for MaryUI <x-mary-chart>
    public array $revenueChart = [];

    public array $pipelineChart = [];

    public array $leadsVsDealsChart = [];

    public array $dealStatusChart = [];

    public function updatedPeriod(): void
    {
        $this->loadChartData();
    }

    public function mount(): void
    {
        $this->loadChartData();
    }

    protected function loadChartData(): void
    {
        $this->revenueChart = $this->buildRevenueChart();
        $this->pipelineChart = $this->buildPipelineChart();
        $this->leadsVsDealsChart = $this->buildLeadsVsDealsChart();
        $this->dealStatusChart = $this->buildDealStatusChart();
    }

    protected function getDateRange(): array
    {
        return match ($this->period) {
            'today' => [today()->startOfDay(), today()->endOfDay()],
            'yesterday' => [today()->subDay()->startOfDay(), today()->subDay()->endOfDay()],
            'last_7_days' => [today()->subDays(6)->startOfDay(), now()],
            'this_month' => [today()->startOfMonth()->startOfDay(), now()],
            'last_month' => [today()->subMonth()->startOfMonth()->startOfDay(), today()->subMonth()->endOfMonth()->endOfDay()],
            'this_quarter' => [today()->startOfQuarter()->startOfDay(), now()],
            'last_quarter' => [today()->subQuarter()->startOfQuarter()->startOfDay(), today()->subQuarter()->endOfQuarter()->endOfDay()],
            'this_year' => [today()->startOfYear()->startOfDay(), now()],
            'last_year' => [today()->subYear()->startOfYear()->startOfDay(), today()->subYear()->endOfYear()->endOfDay()],
            'all_time' => [Carbon::parse('2000-01-01'), now()],
            default => [today()->startOfMonth()->startOfDay(), now()],
        };
    }

    public function getCurrency(): string
    {
        return app('laravel-crm.settings')->get('currency') ?? 'USD';
    }

    protected function formatMoney(int $amountInCents): string
    {
        return number_format($amountInCents / 100, 2);
    }

    /**
     * A stored total for display. The API accepts any three letters as a currency,
     * and one record with a code that does not exist must not take the page down.
     */
    public function formatTotal(int $total, string $currency): string
    {
        try {
            return (string) crm_money($total, $currency);
        } catch (UnknownCurrencyException) {
            return $currency.' '.$this->formatMoney($total);
        }
    }

    // --- Totals per currency ---

    // The CRM has no exchange rates, so amounts in different currencies are never
    // added together: every total is a list of [currency => stored amount (x 100)].

    protected function currencyCode(?string $currency = null): string
    {
        return strtoupper(trim((string) $currency))
            ?: (strtoupper(trim($this->getCurrency())) ?: 'USD');
    }

    /**
     * Order an array keyed by currency: the CRM currency first, then alphabetically.
     */
    protected function sortByCurrency(array $byCurrency): array
    {
        ksort($byCurrency);

        $crmCurrency = $this->currencyCode();

        return isset($byCurrency[$crmCurrency])
            ? [$crmCurrency => $byCurrency[$crmCurrency]] + $byCurrency
            : $byCurrency;
    }

    /**
     * Sum a money column per currency. Currencies that come to nothing are left
     * out, and with none left the total is zero in the CRM currency.
     *
     * @return array<string, int>
     */
    protected function totalsByCurrency(Builder $query, string $column): array
    {
        $rows = $query->toBase()
            ->select('currency')
            ->selectRaw(sprintf('SUM(%s) as currency_total', $query->getQuery()->getGrammar()->wrap($column)))
            ->groupBy('currency')
            ->get();

        $totals = [];

        foreach ($rows as $row) {
            $currency = $this->currencyCode($row->currency);
            $totals[$currency] = ($totals[$currency] ?? 0) + (int) $row->currency_total;
        }

        return $this->sortByCurrency(array_filter($totals)) ?: [$this->currencyCode() => 0];
    }

    /**
     * The CRM currency's part of a total. The *Value properties return this: the
     * dashboard no longer uses them, but a published copy of its old view does.
     */
    protected function crmCurrencyTotal(array $totals): int
    {
        return $totals[$this->currencyCode()] ?? 0;
    }

    // --- Stat computations ---

    public function getOpenLeadsCountProperty(): int
    {
        [$start, $end] = $this->getDateRange();

        return Lead::whereNull('converted_at')
            ->whereBetween('created_at', [$start, $end])
            ->count();
    }

    public function getOpenLeadsValueProperty(): int
    {
        [$start, $end] = $this->getDateRange();

        return $this->crmCurrencyTotal($this->totalsByCurrency(
            Lead::whereNull('converted_at')->whereBetween('created_at', [$start, $end]),
            'amount'
        ));
    }

    public function getConvertedLeadsCountProperty(): int
    {
        [$start, $end] = $this->getDateRange();

        return Lead::whereNotNull('converted_at')
            ->whereBetween('converted_at', [$start, $end])
            ->count();
    }

    public function getTotalLeadsCountProperty(): int
    {
        [$start, $end] = $this->getDateRange();

        return Lead::whereBetween('created_at', [$start, $end])->count();
    }

    public function getConversionRateProperty(): string
    {
        $total = $this->totalLeadsCount;
        if ($total === 0) {
            return '0';
        }

        return number_format(($this->convertedLeadsCount / $total) * 100, 1);
    }

    public function getOpenDealsCountProperty(): int
    {
        return Deal::whereNull('closed_status')->count();
    }

    public function getOpenDealsTotalsProperty(): array
    {
        return $this->totalsByCurrency(
            Deal::whereNull('closed_status'),
            'amount'
        );
    }

    public function getOpenDealsValueProperty(): int
    {
        return $this->crmCurrencyTotal($this->openDealsTotals);
    }

    public function getWonDealsCountProperty(): int
    {
        [$start, $end] = $this->getDateRange();

        return Deal::where('closed_status', 'won')
            ->whereBetween('closed_at', [$start, $end])
            ->count();
    }

    public function getWonDealsTotalsProperty(): array
    {
        [$start, $end] = $this->getDateRange();

        return $this->totalsByCurrency(
            Deal::where('closed_status', 'won')->whereBetween('closed_at', [$start, $end]),
            'amount'
        );
    }

    public function getWonDealsValueProperty(): int
    {
        return $this->crmCurrencyTotal($this->wonDealsTotals);
    }

    public function getLostDealsCountProperty(): int
    {
        [$start, $end] = $this->getDateRange();

        return Deal::where('closed_status', 'lost')
            ->whereBetween('closed_at', [$start, $end])
            ->count();
    }

    public function getQuotesCountProperty(): int
    {
        [$start, $end] = $this->getDateRange();

        return Quote::whereBetween('created_at', [$start, $end])->count();
    }

    public function getQuotesTotalsProperty(): array
    {
        [$start, $end] = $this->getDateRange();

        return $this->totalsByCurrency(
            Quote::whereBetween('created_at', [$start, $end]),
            'total'
        );
    }

    public function getQuotesValueProperty(): int
    {
        return $this->crmCurrencyTotal($this->quotesTotals);
    }

    public function getOrdersCountProperty(): int
    {
        [$start, $end] = $this->getDateRange();

        return Order::whereBetween('created_at', [$start, $end])->count();
    }

    public function getOrdersTotalsProperty(): array
    {
        [$start, $end] = $this->getDateRange();

        return $this->totalsByCurrency(
            Order::whereBetween('created_at', [$start, $end]),
            'total'
        );
    }

    public function getOrdersValueProperty(): int
    {
        return $this->crmCurrencyTotal($this->ordersTotals);
    }

    public function getInvoicesOutstandingCountProperty(): int
    {
        return Invoice::whereNull('fully_paid_at')->count();
    }

    public function getInvoicesOutstandingTotalsProperty(): array
    {
        return $this->totalsByCurrency(
            Invoice::whereNull('fully_paid_at')->where('amount_due', '>', 0),
            'amount_due'
        );
    }

    public function getInvoicesOutstandingValueProperty(): int
    {
        return $this->crmCurrencyTotal($this->invoicesOutstandingTotals);
    }

    public function getInvoicesPaidCountProperty(): int
    {
        [$start, $end] = $this->getDateRange();

        return Invoice::whereNotNull('fully_paid_at')
            ->whereBetween('fully_paid_at', [$start, $end])
            ->count();
    }

    public function getInvoicesPaidTotalsProperty(): array
    {
        [$start, $end] = $this->getDateRange();

        return $this->totalsByCurrency(
            Invoice::whereNotNull('fully_paid_at')->whereBetween('fully_paid_at', [$start, $end]),
            'total'
        );
    }

    public function getInvoicesPaidValueProperty(): int
    {
        return $this->crmCurrencyTotal($this->invoicesPaidTotals);
    }

    public function getNewPeopleCountProperty(): int
    {
        [$start, $end] = $this->getDateRange();

        return Person::whereBetween('created_at', [$start, $end])->count();
    }

    public function getNewOrganizationsCountProperty(): int
    {
        [$start, $end] = $this->getDateRange();

        return Organization::whereBetween('created_at', [$start, $end])->count();
    }

    public function getDeliveriesCountProperty(): int
    {
        [$start, $end] = $this->getDateRange();

        return Delivery::whereBetween('created_at', [$start, $end])->count();
    }

    public function getPurchaseOrdersCountProperty(): int
    {
        [$start, $end] = $this->getDateRange();

        return PurchaseOrder::whereBetween('created_at', [$start, $end])->count();
    }

    // --- Upcoming Tasks ---

    // due_at holds CRM wall-clock time, so "now" has to be on the same clock.
    public function getUpcomingTasksProperty()
    {
        return Task::whereNull('completed_at')
            ->where('due_at', '>=', CrmTimezone::wallClock(now()))
            ->orderBy('due_at')
            ->limit(5)
            ->get();
    }

    public function getOverdueTasksCountProperty(): int
    {
        return Task::whereNull('completed_at')
            ->where('due_at', '<', CrmTimezone::wallClock(now()))
            ->count();
    }

    // --- Recent Activity ---

    public function getRecentActivitiesProperty()
    {
        return Activity::latest()
            ->limit(8)
            ->get();
    }

    // --- Chart builders ---

    protected function getGranularity(): string
    {
        [$start, $end] = $this->getDateRange();
        $days = $start->diffInDays($end);

        if ($days <= 1) {
            return 'hour';
        } elseif ($days <= 31) {
            return 'day';
        } elseif ($days <= 120) {
            return 'week';
        }

        return 'month';
    }

    protected function getDateLabels(): array
    {
        [$start, $end] = $this->getDateRange();
        $granularity = $this->getGranularity();

        $labels = [];

        if ($granularity === 'hour') {
            $current = $start->copy();
            while ($current <= $end) {
                $labels[] = $current->format('H:i');
                $current = $current->addHour();
            }
        } elseif ($granularity === 'day') {
            $period = CarbonPeriod::create($start->copy()->startOfDay(), $end->copy()->startOfDay());
            foreach ($period as $date) {
                $labels[] = $date->format('M d');
            }
        } elseif ($granularity === 'week') {
            $current = $start->copy()->startOfWeek();
            while ($current <= $end) {
                $labels[] = 'W'.$current->weekOfYear.' '.$current->format('M d');
                $current = $current->addWeek();
            }
        } else {
            $current = $start->copy()->startOfMonth();
            while ($current <= $end) {
                $labels[] = $current->format('M Y');
                $current = $current->addMonth();
            }
        }

        return $labels;
    }

    /**
     * The chart label, as built by getDateLabels(), that a date falls under.
     */
    protected function dateLabel($date, string $granularity): string
    {
        $date = Carbon::parse($date);

        return match ($granularity) {
            'hour' => $date->format('H').':00',
            'day' => $date->format('M d'),
            'week' => 'W'.$date->weekOfYear.' '.$date->copy()->startOfWeek()->format('M d'),
            default => $date->format('M Y'),
        };
    }

    // Records are grouped in PHP, as date formatting differs between databases.

    protected function groupByGranularity($query, string $dateColumn = 'created_at'): array
    {
        $granularity = $this->getGranularity();
        $grouped = array_fill_keys($this->getDateLabels(), 0);

        $dates = $query->whereBetween($dateColumn, $this->getDateRange())
            ->toBase()
            ->pluck($dateColumn);

        foreach ($dates as $date) {
            $label = $this->dateLabel($date, $granularity);

            if (isset($grouped[$label])) {
                $grouped[$label]++;
            }
        }

        return array_values($grouped);
    }

    /**
     * Sum a money column per chart label, as one series per currency. The same
     * currencies are left out as in totalsByCurrency().
     *
     * @return array<string, array<int, int>>
     */
    protected function sumByGranularity(Builder $query, string $dateColumn, string $sumColumn): array
    {
        $granularity = $this->getGranularity();
        $empty = array_fill_keys($this->getDateLabels(), 0);

        $records = $query->whereBetween($dateColumn, $this->getDateRange())
            ->toBase()
            ->get([$dateColumn, $sumColumn, 'currency']);

        $series = [];

        foreach ($records as $record) {
            $label = $this->dateLabel($record->$dateColumn, $granularity);

            if (isset($empty[$label])) {
                $currency = $this->currencyCode($record->currency);
                $series[$currency] ??= $empty;
                $series[$currency][$label] += (int) $record->$sumColumn;
            }
        }

        return array_map('array_values', $this->withoutEmptySeries($series, $empty));
    }

    /**
     * Sort chart series by currency and drop those with nothing to draw, leaving
     * a flat one in the CRM currency when that is all of them.
     */
    protected function withoutEmptySeries(array $series, array $empty): array
    {
        return $this->sortByCurrency(array_filter($series, fn (array $values) => array_filter($values) !== []))
            ?: [$this->currencyCode() => $empty];
    }

    /**
     * Whether a chart has to name its currencies: only if one is not the CRM's.
     */
    protected function hasOtherCurrency(array $currencies): bool
    {
        return array_diff($currencies, [$this->currencyCode()]) !== [];
    }

    // Stored amounts are x 100 in every currency.
    protected function chartAmounts(array $stored): array
    {
        return array_map(fn ($amount) => round($amount / 100, 2), array_values($stored));
    }

    protected function buildRevenueChart(): array
    {
        $labels = $this->getDateLabels();

        $invoices = $this->sumByGranularity(Invoice::whereNotNull('fully_paid_at'), 'fully_paid_at', 'total');
        $orders = $this->sumByGranularity(Order::query(), 'created_at', 'total');

        $currencies = array_keys($this->sortByCurrency($invoices + $orders));
        $showCurrency = $this->hasOtherCurrency($currencies);

        // Colour tells invoices from orders, so a dash pattern tells the currencies
        // apart. It is the same one for both, and the first currency's is solid.
        $dashes = [[], [6, 4], [2, 3], [12, 4, 2, 4], [12, 6]];

        $datasets = [];

        foreach ([
            [ucfirst(__('laravel-crm::lang.invoices')).' ('.__('laravel-crm::lang.paid').')', $invoices, '#05b3a9', 'rgba(5, 179, 169, 0.1)'],
            [ucfirst(__('laravel-crm::lang.orders')), $orders, '#6505B3', 'rgba(101, 5, 179, 0.1)'],
        ] as [$label, $series, $color, $background]) {
            foreach ($series as $currency => $values) {
                $dash = $dashes[array_search($currency, $currencies, true) % count($dashes)];

                $datasets[] = [
                    'label' => $label.($showCurrency ? ' ('.$currency.')' : ''),
                    'data' => $this->chartAmounts($values),
                    'borderColor' => $color,
                    'backgroundColor' => $background,
                    'fill' => true,
                    'tension' => 0.3,
                ] + ($dash ? ['borderDash' => $dash] : []);
            }
        }

        return [
            'type' => 'line',
            'data' => [
                'labels' => $labels,
                'datasets' => $datasets,
            ],
            'options' => [
                'responsive' => true,
                'maintainAspectRatio' => false,
                'plugins' => [
                    'legend' => ['position' => 'bottom'],
                ],
                'scales' => [
                    'y' => [
                        'beginAtZero' => true,
                        'ticks' => [
                            'callback' => '__CURRENCY_PREFIX__',
                        ],
                    ],
                ],
            ],
        ];
    }

    protected function buildPipelineChart(): array
    {
        $stages = PipelineStage::orderBy('order', 'asc')->get();
        $labels = $stages->pluck('name')->all();
        $colors = [
            '#05b3a9', '#6505B3', '#B34105', '#2563eb', '#d946ef',
            '#f59e0b', '#10b981', '#6366f1', '#ef4444', '#8b5cf6',
        ];

        $query = Deal::whereNull('closed_status')->whereIn('pipeline_stage_id', $stages->pluck('id'));

        $rows = $query->toBase()
            ->select('pipeline_stage_id', 'currency')
            ->selectRaw(sprintf('SUM(%s) as stage_total', $query->getQuery()->getGrammar()->wrap('amount')))
            ->groupBy('pipeline_stage_id', 'currency')
            ->get();

        $empty = array_fill_keys($stages->pluck('id')->all(), 0);
        $series = [];

        foreach ($rows as $row) {
            $currency = $this->currencyCode($row->currency);
            $series[$currency] ??= $empty;
            $series[$currency][$row->pipeline_stage_id] += (int) $row->stage_total;
        }

        $series = $this->withoutEmptySeries($series, $empty);
        $currencies = array_keys($series);
        $showCurrency = $this->hasOtherCurrency($currencies);
        $label = ucfirst(__('laravel-crm::lang.deals')).' '.__('laravel-crm::lang.value');

        $datasets = [];

        // A colour per stage, unless the currencies have to be told apart: then
        // each has a colour, and the legend says which.
        foreach ($currencies as $i => $currency) {
            $datasets[] = [
                'label' => $label.($showCurrency ? ' ('.$currency.')' : ''),
                'data' => $this->chartAmounts($series[$currency]),
                'backgroundColor' => $showCurrency
                    ? $colors[$i % count($colors)]
                    : array_slice($colors, 0, count($labels)),
                'borderRadius' => 4,
            ];
        }

        return [
            'type' => 'bar',
            'data' => [
                'labels' => $labels,
                'datasets' => $datasets,
            ],
            'options' => [
                'responsive' => true,
                'maintainAspectRatio' => false,
                'plugins' => [
                    'legend' => $showCurrency ? ['position' => 'bottom'] : ['display' => false],
                ],
                'scales' => [
                    'y' => ['beginAtZero' => true],
                ],
            ],
        ];
    }

    protected function buildLeadsVsDealsChart(): array
    {
        $labels = $this->getDateLabels();

        $leadsData = $this->groupByGranularity(Lead::query());
        $dealsData = $this->groupByGranularity(Deal::query());

        return [
            'type' => 'bar',
            'data' => [
                'labels' => $labels,
                'datasets' => [
                    [
                        'label' => ucfirst(__('laravel-crm::lang.leads')),
                        'data' => $leadsData,
                        'backgroundColor' => 'rgba(5, 179, 169, 0.7)',
                        'borderRadius' => 4,
                    ],
                    [
                        'label' => ucfirst(__('laravel-crm::lang.deals')),
                        'data' => $dealsData,
                        'backgroundColor' => 'rgba(101, 5, 179, 0.7)',
                        'borderRadius' => 4,
                    ],
                ],
            ],
            'options' => [
                'responsive' => true,
                'maintainAspectRatio' => false,
                'plugins' => [
                    'legend' => ['position' => 'bottom'],
                ],
                'scales' => [
                    'y' => [
                        'beginAtZero' => true,
                        'ticks' => ['stepSize' => 1],
                    ],
                ],
            ],
        ];
    }

    protected function buildDealStatusChart(): array
    {
        [$start, $end] = $this->getDateRange();

        $open = Deal::whereNull('closed_status')->count();
        $won = Deal::where('closed_status', 'won')->whereBetween('closed_at', [$start, $end])->count();
        $lost = Deal::where('closed_status', 'lost')->whereBetween('closed_at', [$start, $end])->count();

        return [
            'type' => 'doughnut',
            'data' => [
                'labels' => [
                    ucfirst(__('laravel-crm::lang.open')),
                    ucfirst(__('laravel-crm::lang.won')),
                    ucfirst(__('laravel-crm::lang.lost')),
                ],
                'datasets' => [
                    [
                        'data' => [$open, $won, $lost],
                        'backgroundColor' => ['#2563eb', '#10b981', '#ef4444'],
                        'hoverOffset' => 4,
                    ],
                ],
            ],
            'options' => [
                'responsive' => true,
                'maintainAspectRatio' => false,
                'plugins' => [
                    'legend' => ['position' => 'bottom'],
                ],
            ],
        ];
    }

    public function render()
    {
        return view('laravel-crm::livewire.dashboard');
    }
}
