<?php

namespace VentureDrake\LaravelCrm\Livewire\PurchaseOrders;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;
use Livewire\Component;
use Livewire\WithPagination;
use Mary\Traits\Toast;
use VentureDrake\LaravelCrm\Livewire\Traits\HasUserOwnerFilter;
use VentureDrake\LaravelCrm\Livewire\Traits\SearchesRecords;
use VentureDrake\LaravelCrm\Livewire\Traits\SortsTable;
use VentureDrake\LaravelCrm\Models\Label;
use VentureDrake\LaravelCrm\Models\Pipeline;
use VentureDrake\LaravelCrm\Models\PurchaseOrder;
use VentureDrake\LaravelCrm\Traits\ClearsProperties;
use VentureDrake\LaravelCrm\Traits\ResetsPaginationWhenPropsChanges;

class PurchaseOrderIndex extends Component
{
    use AuthorizesRequests, ClearsProperties, HasUserOwnerFilter, ResetsPaginationWhenPropsChanges, SearchesRecords, Toast, WithPagination;

    /**
     * The Sent badge on these rows goes stale the moment the layout's
     * get-link modal ticks "mark as sent", or a Send drawer mails the
     * document -- those writes run in a different Livewire root, so
     * nothing re-renders this table.
     */
    protected $listeners = [
        'crm-get-link-sent' => '$refresh',
        'crm-document-sent' => '$refresh',
    ];

    use SortsTable;

    public $layout = 'index';

    #[Url]
    public string $search = '';

    #[Url]
    public ?array $user_id = [];

    #[Url]
    public ?array $label_id = [];

    #[Url]
    public array $sortBy = ['column' => 'created_at', 'direction' => 'desc'];

    public bool $showFilters = false;

    public ?Pipeline $pipeline = null;

    public function mount()
    {
        $this->pipeline = Pipeline::where('model', get_class(new PurchaseOrder))->first();
    }

    public function filterCount(): int
    {
        return (count($this->user_id) > 0 ? 1 : 0) + ($this->label_id ? 1 : 0);
    }

    public function labels(): Collection
    {
        return Label::select('id', 'name')->get();
    }

    public function headers()
    {
        $headers = [
            ['key' => 'created_at', 'label' => ucfirst(__('laravel-crm::lang.created')), 'format' => fn ($row, $field) => $field->diffForHumans()],
            ['key' => 'purchase_order_id', 'label' => ucfirst(__('laravel-crm::lang.number'))],
            ['key' => 'reference', 'label' => ucfirst(__('laravel-crm::lang.reference'))],
        ];

        if (auth()->user()->can('view crm orders')) {
            $headers = array_merge($headers, [
                ['key' => 'order', 'label' => ucfirst(__('laravel-crm::lang.order')), 'disableLink' => true, 'sortable' => false],
            ]);
        }

        $headers = array_merge($headers, [
            ['key' => 'person.name', 'label' => ucfirst(__('laravel-crm::lang.contact')), 'sortable' => false],
            ['key' => 'organization.name', 'label' => ucfirst(__('laravel-crm::lang.organization')), 'sortable' => false],
            /* ['key' => 'pipeline_stage', 'label' => ucfirst(__('laravel-crm::lang.stage'))], */
            ['key' => 'issue_date', 'label' => ucwords(__('laravel-crm::lang.issue_date')), 'format' => fn ($row, $field) => ($field) ? $field->format(app('laravel-crm.settings')->get('date_format', 'Y-m-d')) : null],
            ['key' => 'delivery_date', 'label' => ucwords(__('laravel-crm::lang.delivery_date')), 'format' => fn ($row, $field) => ($field) ? $field->format(app('laravel-crm.settings')->get('date_format', 'Y-m-d')) : null],
            ['key' => 'delivery_type', 'label' => ucfirst(__('laravel-crm::lang.delivery_type')), 'format' => fn ($row, $field) => ($field) ? ucfirst($field) : null],
            ['key' => 'total', 'label' => ucfirst(__('laravel-crm::lang.amount')), 'format' => fn ($row, $field) => crm_money($field, $row->currency)],
            ['key' => 'sent', 'label' => ucfirst(__('laravel-crm::lang.sent'))],
        ]
        );

        return $headers;
    }

    public function purchaseOrders(): LengthAwarePaginator
    {
        return PurchaseOrder::select(
            config('laravel-crm.db_table_prefix').'purchase_orders.*',
            config('laravel-crm.db_table_prefix').'people.first_name',
            config('laravel-crm.db_table_prefix').'people.last_name',
            config('laravel-crm.db_table_prefix').'organizations.name'
        )
            ->leftJoin(config('laravel-crm.db_table_prefix').'people', config('laravel-crm.db_table_prefix').'purchase_orders.person_id', '=', config('laravel-crm.db_table_prefix').'people.id')
            ->leftJoin(config('laravel-crm.db_table_prefix').'organizations', config('laravel-crm.db_table_prefix').'purchase_orders.organization_id', '=', config('laravel-crm.db_table_prefix').'organizations.id')
            // The joins above only select columns onto the PurchaseOrder
            // itself; the preview button's `$purchaseOrder->title` reads the
            // relations, which would otherwise lazy-load once per row.
            //
            // order backs the order-number cell, xeroPurchaseOrder the Xero
            // action buttons, and person.primaryEmail and person.emails the
            // per-row <livewire:crm-purchase-order-send>, which pre-fills the
            // To field, or offers the addresses when none is the primary one.
            ->with(['organization', 'person.primaryEmail', 'person.emails', 'order', 'xeroPurchaseOrder'])
            ->when($this->search, fn (Builder $q) => $this->searchRecords($q, $this->search, ['reference']))
            ->when($this->user_id, fn (Builder $q) => $q->whereIn(config('laravel-crm.db_table_prefix').'purchase_orders.user_owner_id', $this->user_id))
            ->when($this->label_id, fn (Builder $q) => $q->whereHas('labels', fn (Builder $q) => $q->whereIn(config('laravel-crm.db_table_prefix').'labels.id', $this->label_id)))
            ->orderBy(...$this->tableSort())
            ->paginate(25);
    }

    public function delete($id)
    {
        if ($purchaseOrder = PurchaseOrder::find($id)) {
            $this->authorize('delete', $purchaseOrder);

            $purchaseOrder->delete();

            $this->success(ucfirst(trans('laravel-crm::lang.purchase_order_deleted')));
        }
    }

    public function render()
    {
        return view('laravel-crm::livewire.purchase-orders.purchase-order-index', [
            'users' => $this->users,
            'labels' => $this->labels(),
            'filterCount' => $this->filterCount(),
            'headers' => $this->headers(),
            'purchaseOrders' => $this->purchaseOrders(),
        ]);
    }
}
