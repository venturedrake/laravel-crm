<?php

namespace VentureDrake\LaravelCrm\Livewire\PurchaseOrders;

use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Support\Facades\DB;
use Livewire\Component;
use VentureDrake\LaravelCrm\Exceptions\XeroPushFailed;
use VentureDrake\LaravelCrm\Livewire\PurchaseOrders\Traits\HasPurchaseOrderCommon;
use VentureDrake\LaravelCrm\Livewire\Traits\HasOrganizationSuggest;
use VentureDrake\LaravelCrm\Livewire\Traits\HasPersonSuggest;
use VentureDrake\LaravelCrm\Models\Order;
use VentureDrake\LaravelCrm\Models\Organization;
use VentureDrake\LaravelCrm\Models\Person;
use VentureDrake\LaravelCrm\Models\PurchaseOrder;
use VentureDrake\LaravelCrm\Models\Quote;
use VentureDrake\LaravelCrm\Models\Setting;

class PurchaseOrderCreate extends Component
{
    use AuthorizesRequests, HasOrganizationSuggest;
    use HasPersonSuggest;
    use HasPurchaseOrderCommon;

    public $fromModelType;

    public $fromModelId;

    public $fromModel;

    public $lead_id;

    public $deal_id;

    public ?Quote $quote = null;

    public $quote_id;

    public ?Order $order = null;

    public $order_id;

    protected $listeners = [
        'model-products-updated' => 'updateProducts',
    ];

    public function mount()
    {
        $this->mountCommon();

        $this->currency = Setting::currency()->value ?? 'USD';
        $this->pipeline_stage_id = $this->pipeline->pipelineStages->first()->id ?? null;
        $this->user_owner_id = auth()->user()->id;
        $this->terms = app('laravel-crm.settings')->get('purchase_order_terms');
        $this->delivery_instructions = app('laravel-crm.settings')->get('purchase_order_delivery_instructions');

        switch ($this->fromModelType) {
            case 'order':
                if ($order = Order::find($this->fromModelId)) {
                    $this->lead_id = $order->lead_id;
                    $this->deal_id = $order->deal_id;
                    $this->quote_id = $order->quote_id;
                    $this->fromModel = $order;
                    $this->order = $order;
                    $this->order_id = $order->id;
                    $this->currency = $order->currency;
                }
                break;
        }

        if (request()->has('stage')) {
            $this->pipeline_stage_id = request()->stage;
        }
    }

    public function save()
    {
        // A Xero refusal from the last attempt is stale once it is retried.
        $this->resetErrorBag('xero');

        $this->authorize('create', PurchaseOrder::class);

        $this->validate();

        // Create a request object to pass to services
        $request = \VentureDrake\LaravelCrm\Http\Helpers\PublicProperties\asRequest($this);

        // One transaction, so a failure part-way - in the service or in
        // the custom fields - leaves no contact, document or lines behind.
        // Xero refusing the document rolls all of it back. The reason goes
        // next to Save, and returning normally keeps what was entered -
        // lines included - for the user to fix and save again.
        try {
            DB::transaction(function () use ($request) {
                if ($this->person_name && ! $this->person_id) {
                    $person = $this->personService->createFromRelated($request);
                } elseif ($this->person_id) {
                    $person = Person::find($this->person_id);
                }

                if ($this->organization_name && ! $this->organization_id) {
                    $organization = $this->organizationService->createFromRelated($request);
                } elseif ($this->organization_id) {
                    $organization = Organization::find($this->organization_id);
                }

                $this->personService->linkToOrganization($person ?? null, $organization ?? null);

                $purchaseOrder = $this->purchaseOrderService->create($request, $person ?? null, $organization ?? null);

                $this->saveCustomFields($purchaseOrder);
            });
        } catch (XeroPushFailed $e) {
            $this->addError('xero', $e->getMessage());

            return;
        }

        // Saved, but not in Xero (`laravel-crm.xero.require_push` is off).
        if ($warning = $this->purchaseOrderService->xeroPushWarning()) {
            $this->warning(
                ucfirst(trans('laravel-crm::lang.purchase_order_created')),
                $warning,
                timeout: 10000,
                redirectTo: route('laravel-crm.purchase-orders.index')
            );

            return;
        }

        $this->success(
            ucfirst(trans('laravel-crm::lang.purchase_order_created')),
            redirectTo: route('laravel-crm.purchase-orders.index')
        );
    }

    public function render()
    {
        return view('laravel-crm::livewire.purchase-orders.purchase-order-create');
    }
}
