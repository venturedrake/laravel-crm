<?php

namespace VentureDrake\LaravelCrm\Livewire\Deliveries;

use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Livewire\Component;
use VentureDrake\LaravelCrm\Livewire\Deliveries\Traits\HasDeliveryCommon;
use VentureDrake\LaravelCrm\Models\AddressType;
use VentureDrake\LaravelCrm\Models\Delivery;
use VentureDrake\LaravelCrm\Models\Order;
use VentureDrake\LaravelCrm\Support\AddressContent;
use VentureDrake\LaravelCrm\Support\DeliveryOptions;

class DeliveryCreate extends Component
{
    use AuthorizesRequests, HasDeliveryCommon;

    public ?Order $order = null;

    public $order_id;

    protected $listeners = [
        'model-products-updated' => 'updateProducts',
    ];

    public function mount()
    {
        $this->mountCommon();

        $this->pipeline_stage_id = $this->pipeline->pipelineStages->first()->id ?? null;
        $this->user_owner_id = auth()->user()->id;

        $shippingAddressTypeId = AddressType::where('name', 'Shipping')->first()->id ?? null;

        $this->addresses['shipping']['address_type_id'] = $shippingAddressTypeId;
        $this->addresses['shipping']['country'] = app('laravel-crm.settings')->get('country', 'United States');

        switch ($this->fromModelType) {
            case 'order':
                if ($order = Order::find($this->fromModelId)) {
                    $this->fromModel = $order;
                    $this->order = $order;
                    $this->order_id = $order->id;

                    $this->prefillShippingAddress($order, $shippingAddressTypeId);
                }
                break;
        }

        if (request()->has('stage')) {
            $this->pipeline_stage_id = request()->stage;
        }
    }

    /**
     * Start the shipping slot from the order's shipping address (#150). The
     * delivery gets its own copy on save: the id is left null so the order's
     * address is never touched. The stored `address` label and `name` are not
     * copied - the form has no inputs for them, so they would be saved stale.
     */
    protected function prefillShippingAddress(Order $order, $shippingAddressTypeId): void
    {
        if (! $shippingAddressTypeId) {
            return;
        }

        $address = $order->addresses->firstWhere('address_type_id', $shippingAddressTypeId);

        // A row that is only a country (saved before #115) is not an address.
        if (! $address || AddressContent::isBlank($address)) {
            return;
        }

        foreach (['contact', 'phone', 'line1', 'line2', 'line3', 'city', 'state', 'code'] as $field) {
            $this->addresses['shipping'][$field] = $address->{$field};
        }

        if (trim((string) $address->country) !== '') {
            $this->addresses['shipping']['country'] = $address->country;
        }

        $this->addresses['shipping']['id'] = null;
        $this->addresses['shipping']['address_type_id'] = $shippingAddressTypeId;
        $this->addresses['shipping']['primary'] = 1;
    }

    public function save()
    {
        $this->authorize('create', Delivery::class);

        // $this->validate();
        $this->validateLineItemQuantities();

        // Create a request object to pass to services
        $request = \VentureDrake\LaravelCrm\Http\Helpers\PublicProperties\asRequest($this);

        $this->deliveryService->create($request, withDeliveredOn: DeliveryOptions::showsDeliveredOn());

        $this->success(
            ucfirst(trans('laravel-crm::lang.delivery_created')),
            redirectTo: route('laravel-crm.deliveries.index')
        );
    }

    public function render()
    {
        return view('laravel-crm::livewire.deliveries.delivery-create');
    }
}
