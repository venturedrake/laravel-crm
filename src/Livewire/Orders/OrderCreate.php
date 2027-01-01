<?php

namespace VentureDrake\LaravelCrm\Livewire\Orders;

use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Support\Facades\DB;
use Livewire\Component;
use VentureDrake\LaravelCrm\Livewire\Orders\Traits\HasOrderCommon;
use VentureDrake\LaravelCrm\Livewire\Traits\HasOrganizationSuggest;
use VentureDrake\LaravelCrm\Livewire\Traits\HasPersonSuggest;
use VentureDrake\LaravelCrm\Models\AddressType;
use VentureDrake\LaravelCrm\Models\Order;
use VentureDrake\LaravelCrm\Models\Organization;
use VentureDrake\LaravelCrm\Models\Person;
use VentureDrake\LaravelCrm\Models\Quote;
use VentureDrake\LaravelCrm\Models\Setting;

class OrderCreate extends Component
{
    use AuthorizesRequests, HasOrderCommon;
    use HasOrganizationSuggest;
    use HasPersonSuggest;

    public $lead_id;

    public $deal_id;

    public ?Quote $quote = null;

    public $quote_id;

    protected $listeners = [
        'model-products-updated' => 'updateProducts',
    ];

    public function mount()
    {
        $this->mountCommon();

        $this->currency = Setting::currency()->value ?? 'USD';
        $this->pipeline_stage_id = $this->pipeline->pipelineStages->first()->id ?? null;
        $this->user_owner_id = auth()->user()->id;

        $this->addresses['billing']['address_type_id'] = AddressType::where('name', 'Billing')->first()->id ?? null;
        $this->addresses['shipping']['address_type_id'] = AddressType::where('name', 'Shipping')->first()->id ?? null;
        $this->addresses['billing']['country'] = app('laravel-crm.settings')->get('country', 'United States');
        $this->addresses['shipping']['country'] = app('laravel-crm.settings')->get('country', 'United States');

        switch ($this->fromModelType) {
            case 'quote':
                if ($quote = Quote::find($this->fromModelId)) {
                    $this->lead_id = $quote->lead_id;
                    $this->deal_id = $quote->deal_id;
                    $this->fromModel = $quote;
                    $this->quote = $quote;
                    $this->quote_id = $quote->id;
                    $this->organization_id = $quote->organization ? $quote->organization->id : null;
                    $this->organization_name = $quote->organization ? $quote->organization->name : null;
                    $this->person_id = $quote->person ? $quote->person->id : null;
                    $this->person_name = $quote->person ? $quote->person->name : null;
                    $this->title = $quote->title;
                    $this->reference = $quote->reference;
                    $this->description = $quote->description;
                    $this->amount = $quote->amount / 100;
                    $this->currency = $quote->currency;

                    $this->prefillAddressesFrom($quote->organization);

                    // Hidden fields cannot be checked or edited, so they are not copied.
                    if ($this->orderForm()->shows('custom_fields')) {
                        $this->prefillCustomFieldsFrom($quote);
                    }
                }
                break;

            case 'person':
                if ($person = Person::find($this->fromModelId)) {
                    $this->fromModel = $person;
                    $this->person_id = $person->id;
                    $this->person_name = $person->name;
                }
                break;

            case 'organization':
                if ($organization = Organization::find($this->fromModelId)) {
                    $this->fromModel = $organization;
                    $this->organization_id = $organization->id;
                    $this->organization_name = $organization->name;
                }
                break;
        }

        if (request()->has('stage')) {
            $this->pipeline_stage_id = request()->stage;
        }
    }

    /**
     * Fill the billing and shipping slots from the organization's addresses
     * of the same type, preferring its primary one. Only the form is filled:
     * the id stays null, so saving gives the order its own address rows and
     * the organization's are never linked or changed.
     *
     * The `address` label is not copied. It is a formatted copy of the lines,
     * so it would go stale as soon as a line is edited here; left empty, the
     * order's address is shown from its own lines.
     */
    protected function prefillAddressesFrom(?Organization $organization): void
    {
        if (! $organization) {
            return;
        }

        foreach (['billing', 'shipping'] as $slot) {
            // Null when the address types have not been seeded.
            $typeId = $this->addresses[$slot]['address_type_id'] ?? null;

            if (! $typeId) {
                continue;
            }

            $address = $organization->addresses()
                ->where('address_type_id', $typeId)
                ->orderByDesc('primary')
                ->orderBy('id')
                ->first();

            if (! $address) {
                continue;
            }

            foreach (['contact', 'phone', 'line1', 'line2', 'line3', 'city', 'state', 'code'] as $field) {
                $this->addresses[$slot][$field] = $address->{$field};
            }

            $this->addresses[$slot]['country'] = $address->country ?: $this->addresses[$slot]['country'];
        }
    }

    public function save()
    {
        $this->authorize('create', Order::class);

        $this->validate();

        // Create a request object to pass to services
        $request = \VentureDrake\LaravelCrm\Http\Helpers\PublicProperties\asRequest($this);

        $form = $this->orderForm();

        // A hidden description still carries the quote's copy, as it would
        // have if the field were shown and left alone.
        if (! $form->shows('description')) {
            $request->merge(['description' => $this->quote?->description]);
        }

        $request->merge(['addresses' => $this->addressesToSave()]);

        // One transaction, so a failure part-way - in the service or in
        // the custom fields - leaves no contact, document or lines behind.
        DB::transaction(function () use ($request, $form) {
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

            $order = $this->orderService->create($request, $person ?? null, $organization ?? null, form: $form);

            if ($form->shows('custom_fields')) {
                $this->saveCustomFields($order);
            }
        });

        $this->success(
            ucfirst(trans('laravel-crm::lang.order_created')),
            redirectTo: route('laravel-crm.orders.index')
        );
    }

    public function render()
    {
        return view('laravel-crm::livewire.orders.order-create', $this->orderFormViewData());
    }
}
